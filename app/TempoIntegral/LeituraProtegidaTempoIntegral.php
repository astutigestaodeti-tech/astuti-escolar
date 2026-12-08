<?php

namespace App\TempoIntegral;

use App\Audit\AuditTrail;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/** Fronteira web: somente agregados projetados e diagnóstico cadastral de turmas. */
final class LeituraProtegidaTempoIntegral
{
    private const ORIENTACOES = [
        'dia_com_aulas_sem_horario' => 'Cadastre o horário de permanência no Censo para o dia com aulas na grade.',
        'grade_excede_horario' => 'Confira a grade e o horário do Censo: as aulas ultrapassam a duração cadastrada.',
        'jornada_legada_invalida' => 'Solicite à gestão a conferência da jornada diária informada.',
        'indicacoes_legadas_divergentes' => 'Confira o turno e solicite à gestão a revisão da jornada diária informada.',
        'indicacao_legada_diverge_dos_horarios' => 'Confira o turno, a jornada diária informada e os horários do Censo: as indicações não coincidem.',
        'horario_com_mediacao_nao_presencial' => 'Confira a mediação e os horários presenciais cadastrados no Censo.',
        'mediacao_presencial_nao_comprovada' => 'Confira a mediação da turma no cadastro do Censo.',
        'alternancia_sem_regra_de_jornada' => 'Confira a organização em alternância; não atribua jornada automaticamente.',
        'sem_horario_de_permanencia' => 'Informe os dias e horários de permanência comprovados no cadastro do Censo.',
        'horario_invalido' => 'Revise o formato de início e fim do horário no Censo.',
        'fim_nao_posterior_ao_inicio' => 'Corrija início e fim do horário: o término deve ser posterior ao início no mesmo dia.',
        'intervalos_sobrepostos' => 'Revise os intervalos coincidentes, sem contar o mesmo minuto duas vezes.',
        'grade_invalida' => 'Confira a duração e a distribuição de aulas na grade vigente.',
    ];

    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly UniversoTempoIntegral $universo,
        private readonly JornadaDaTurma $jornada,
        private readonly ProtecaoDeDivulgacao $protecao,
        private readonly AuditTrail $auditoria,
    ) {}

    public function para(Request $request, SchoolYear $ano, string $corte, ?string $escola, bool $imprimir = false): array
    {
        $nomes = $this->autorizar($request, $escola);
        $ids = array_keys($nomes);
        $interno = $this->universo->para($ids, $ano, $corte);
        $projecao = $this->protecao->paraTempoIntegral($interno);
        $chaves = array_keys($interno['escolas']);
        if (count($chaves) !== count($projecao['escolas']) || array_diff($chaves, $ids) !== []) {
            throw new LogicException('Escopo da projeção de jornada divergente.');
        }
        $unidades = array_combine($chaves, $projecao['escolas']);
        $projecao['escolas'] = [];
        foreach ($nomes as $id => $nome) {
            if (isset($unidades[$id])) {
                $projecao['escolas'][] = ['nome_escola' => $nome, ...$unidades[$id]];
            }
        }
        if ($escola !== null) {
            unset($projecao['rede']);
        }
        // Lista operacional separada: o gatilho é apenas a configuração
        // da turma, jamais o tamanho ou uma pendência nominal do universo.
        // Não usar cadastro atual para indicar correção histórica.
        $projecao['operacional'] = [];
        $projecao['operacional_disponivel'] = $projecao['disponivel'] && $corte === today()->toDateString();
        if ($projecao['operacional_disponivel']) {
            $projecao['operacional'] = $this->diagnostico($ids, $nomes, $ano, $corte);
        }
        $projecao['ano'] = $interno['ano_letivo'];
        $projecao['corte'] = $corte;
        $projecao['escopo'] = $escola === null ? 'rede' : 'escola';

        // Revalidar o escopo e o segundo fator antes de auditar e devolver.
        abort_unless($this->autorizar($request, $escola) === $nomes, 403);
        $this->auditoria->record('tenant', 'integral.jornada.viewed', 'integral_jornada', $escola, null, [
            'escopo' => $projecao['escopo'], 'ano' => $projecao['ano'],
            'referencia' => $corte, 'formato' => $imprimir ? 'impressao' : 'painel',
        ], userId: $request->user()->id);

        return $projecao;
    }

    private function autorizar(Request $request, ?string $escola): array
    {
        $municipio = $this->contexto->current();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);
        $gate = Gate::forUser($usuario);
        if ($escola === null) {
            $gate->authorize('viewNetworkPanel', [School::class, $municipio]);

            return School::query()->where('status', 'active')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
        }
        $unidade = School::query()->where('status', 'active')->findOrFail($escola);
        $gate->authorize('manageStudents', [$unidade, $municipio]);

        return [$unidade->id => $unidade->name];
    }

    private function diagnostico(array $ids, array $nomes, SchoolYear $ano, string $corte): array
    {
        $turmas = SchoolClass::query()->whereIn('school_id', $ids)->where('school_year_id', $ano->id)
            ->where('status', 'active')->orderBy('name')->orderBy('id')->get(['id', 'school_id', 'name']);
        $jornadas = $this->jornada->para($ano, $turmas->pluck('id')->all(), $corte);
        $lista = [];
        foreach ($turmas as $turma) {
            $leitura = $jornadas[$turma->id] ?? null;
            if ($leitura === null || $leitura['escola'] !== $turma->school_id) {
                throw new LogicException('Escopo do diagnóstico de turma divergente.');
            }
            $orientacoes = [];
            foreach ([...$leitura['divergencias'], ...$leitura['pendencias']] as $item) {
                $texto = self::ORIENTACOES[$item['codigo']] ?? 'Confira os dados de jornada da turma.';
                $dia = SchoolClassCensus::DAYS[$item['dia'] ?? ''] ?? null;
                $orientacoes[] = $dia === null ? $texto : $dia.': '.$texto;
            }
            if ($orientacoes !== []) {
                $lista[] = [
                    'escola' => $nomes[$turma->school_id], 'turma' => $turma->name,
                    'orientacoes' => array_values(array_unique($orientacoes)),
                ];
            }
        }

        return $lista;
    }
}
