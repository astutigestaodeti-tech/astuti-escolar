<?php

namespace App\Fundeb;

use App\Academics\CensusAgeGradeUniverse;
use App\Audit\AuditTrail;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use LogicException;

/** Única fronteira web: autorização, projeção, auditoria e fontes públicas. */
final class LeituraProtegidaFundeb
{
    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly FontesOficiais $fontes,
        private readonly UniversoFundeb $universo,
        private readonly MatriculasPonderadas $ponderadas,
        private readonly ProtecaoDeDivulgacao $protecao,
        private readonly AuditTrail $auditoria,
    ) {}

    public function para(Request $request, int $exercicio, bool $imprimir = false): array
    {
        $municipio = $this->contexto->current();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);
        Gate::forUser($usuario)->authorize('viewNetworkPanel', [School::class, $municipio]);

        $catalogo = $this->fontes->carregar($exercicio);
        $ano = SchoolYear::query()->where('year', $exercicio)->first();
        $referencia = CensusAgeGradeUniverse::dataReferenciaCenso($exercicio)->toDateString();
        $resultado = [
            'rotulo' => MatriculasPonderadas::ROTULO,
            'exercicio' => $exercicio,
            'referencia' => $referencia,
            'atributos_na_emissao' => today()->toDateString(),
            'revisao' => $catalogo['revisao'] ?? null,
            'fontes' => [],
            'minimos' => [],
            'estado' => 'desconhecido',
            'motivo' => 'ano_nao_cadastrado',
            'fatores_publicados' => ($catalogo['fatores'] ?? []) !== [],
            'rede' => null,
            'escolas' => [],
            'projetada_para_divulgacao' => true,
        ];
        foreach ($catalogo['fontes'] ?? [] as $fonte) {
            $resultado['fontes'][] = [
                'ato' => $fonte['ato'], 'publicado_em' => $fonte['publicado_em'], 'url' => $fonte['url'],
            ];
        }
        // Seleção positiva de apenas dois valores oficiais de âmbito nacional.
        // Nunca ler receita estadual ou multiplicar os mínimos pelo universo.
        foreach (['vaaf_min', 'vaat_min'] as $campo) {
            $valor = $catalogo['financeiro'][$campo] ?? null;
            $resultado['minimos'][$campo] = ($valor['estado'] ?? null) === 'oficial'
                ? $this->reais($valor['centavos']) : null;
        }

        if ($ano !== null) {
            $interno = $this->universo->para($ano);
            $ponderado = $this->ponderadas->para($interno);
            $projetado = $this->protecao->paraFundeb($ponderado, $interno);
            $chaves = array_keys($ponderado['escolas']);
            if (count($chaves) !== count($projetado['escolas'])) {
                throw new LogicException('Escopo da projeção Fundeb divergente.');
            }
            $unidades = array_combine($chaves, $projetado['escolas']);
            $nomes = School::query()->whereIn('id', $chaves)->orderBy('name')->orderBy('id')->pluck('name', 'id');
            if ($nomes->count() !== count($chaves)) {
                throw new LogicException('Escopo da projeção Fundeb divergente.');
            }
            foreach ($nomes as $id => $nome) {
                $resultado['escolas'][] = ['nome_escola' => $nome, ...$unidades[$id]];
            }
            $resultado['rede'] = $projetado['rede'];
            $resultado['estado'] = $ponderado['estado'];
            $resultado['motivo'] = $ponderado['rede']['motivo'];
            $resultado['referencia'] = $ponderado['referencia'];
            $resultado['atributos_na_emissao'] = $ponderado['atributos_na_emissao'];
            // Não misturar as fontes mostradas e as usadas na simulação.
            if ($resultado['revisao'] !== $ponderado['revisao_fontes']) {
                throw new LogicException('Revisão das fontes Fundeb divergente.');
            }
        }
        if (! $resultado['fatores_publicados']) {
            $resultado['motivo'] = 'fatores_nao_publicados';
        }

        // Revalidar antes de auditar, fora da transação somente leitura.
        $usuario = $request->user()?->fresh();
        abort_unless($usuario !== null && $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);
        Gate::forUser($usuario)->authorize('viewNetworkPanel', [School::class, $municipio]);
        $this->auditoria->record('tenant', 'fundeb.ponderadas.viewed', 'fundeb_ponderadas', null, null, [
            'escopo' => 'rede',
            'ano' => $exercicio,
            'referencia' => $resultado['referencia'],
            'estado' => $resultado['estado'],
            'formato' => $imprimir ? 'impressao' : 'painel',
            'revisao' => $resultado['revisao'],
        ], userId: $usuario->id);

        return $resultado;
    }

    private function reais(int $centavos): string
    {
        $inteiro = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', (string) intdiv($centavos, 100));

        return 'R$ '.$inteiro.','.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT);
    }
}
