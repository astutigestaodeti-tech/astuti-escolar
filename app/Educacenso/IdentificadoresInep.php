<?php

namespace App\Educacenso;

use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use Illuminate\Support\Collection;

/** Leitura dos identificadores confirmados no retorno, sem gravar ou inferir identidades. */
final class IdentificadoresInep
{
    private const PESSOAS = [InepIdentifier::STUDENT, InepIdentifier::STAFF_MEMBER];

    private array $porEntidade = [];

    private array $porCodigo = [];

    /** @param iterable<InepIdentifier> $registros */
    public function __construct(iterable $registros)
    {
        foreach ($registros as $registro) {
            $tipo = $registro->kind;
            if (! in_array($tipo, [...self::PESSOAS, InepIdentifier::SCHOOL_CLASS], true)) {
                continue;
            }
            $entidade = $tipo.'|'.$registro->entity_id;
            $codigo = $registro->inep_code;
            // Duplicidade é conferida dentro do mesmo tipo de cadastro (o banco
            // já impede por inep_identifiers_code_unique; aqui é defesa). O ID
            // Inep é da pessoa física: o mesmo código num aluno e num servidor
            // pode ser legítimo (professor que estuda na EJA) e vira aviso.
            $this->porEntidade[$entidade]['id:'.$codigo] = $codigo;
            $this->porCodigo[$tipo.'|'.$codigo][$entidade] = true;
        }
    }

    /**
     * Uma consulta em lote no tenant: candidatos do universo e todos os
     * titulares dos mesmos códigos, inclusive fora das escolas selecionadas.
     * O ano da importação é proveniência, não vigência do identificador.
     */
    public static function carregar(Collection $matriculas, Collection $servidores, Collection $turmas): self
    {
        $candidatos = InepIdentifier::query()->where(function ($q) use ($matriculas, $servidores, $turmas): void {
            $q->where(fn ($s) => $s->where('kind', InepIdentifier::STUDENT)->whereIn('entity_id', $matriculas->pluck('student_id')->unique()))
                ->orWhere(fn ($s) => $s->where('kind', InepIdentifier::STAFF_MEMBER)->whereIn('entity_id', $servidores->pluck('id')))
                ->orWhere(fn ($s) => $s->where('kind', InepIdentifier::SCHOOL_CLASS)->whereIn('entity_id', $turmas->pluck('id')));
        });

        $registros = InepIdentifier::query()
            ->whereIn('kind', [...self::PESSOAS, InepIdentifier::SCHOOL_CLASS])
            ->whereIn('inep_code', $candidatos->select('inep_code'))
            ->get(['kind', 'entity_id', 'inep_code']);

        return new self($registros);
    }

    /**
     * Os registros já pertencem ao universo da escola. O identificador é
     * resolvido por espécie e UUID, nunca por CPF, nome, escola atual do
     * aluno ou ano de importação. O código próprio confirma o vínculo.
     */
    public function pessoa(string $tipo, string $uuid, School $escola, Leiaute $leiaute,
        Registro30Aluno|Registro30Servidor|Registro40|Registro50|Registro60 ...$registros): void
    {
        [$codigo, $problema] = $this->resolver($tipo, $uuid, $leiaute);
        foreach ($registros as $registro) {
            $r = $registro->valores[1];
            $registro->valores[4] = null;
            if ($problema !== null) {
                $registro->pendencias[] = $this->pendencia($r, $problema);

                continue;
            }
            if ($codigo === null) {
                continue;
            }
            if ($registro->valores[2] !== $escola->inep_code || $registro->valores[3] !== CodigoCenso::dePessoa($uuid)) {
                $registro->pendencias[] = $this->pendencia($r, 'escopo');

                continue;
            }
            $campo = $leiaute->campo($r, 4);
            if ($campo->somenteExportacao()) {
                continue;
            }
            if (ValidadorDeCampo::conferir($campo, $codigo) !== []) {
                $registro->pendencias[] = $this->pendencia($r, 'formato');

                continue;
            }
            $registro->valores[4] = $codigo;
            if ($r === '30' && $this->compartilhadoEntreTipos($tipo, $codigo)) {
                $registro->pendencias[] = new Pendencia('30', 4,
                    'A mesma identificação Inep está num cadastro de aluno e num de servidor. Confirme se é a mesma pessoa.',
                    Pendencia::AVISO, 'identificacao_inep_aluno_e_servidor');
            }
            if ($r === '30' && ($registro->valores[5] ?? null) !== null && $registro->valores[5] !== '') {
                $registro->pendencias[] = new Pendencia('30', 5,
                    'A correspondência entre CPF e identificação Inep só pode ser verificada na base do Inep.',
                    Pendencia::AVISO, '30.5.5');
            }
        }
    }

    public function turma(School $escola, SchoolClass $turma, ?SchoolClassCensus $censo, Registro20 $registro, Leiaute $leiaute): void
    {
        [$codigo, $problema] = $this->resolver(InepIdentifier::SCHOOL_CLASS, $turma->id, $leiaute);
        $registro->valores[4] = null;
        if ($problema !== null) {
            $registro->pendencias[] = $this->pendencia('20', $problema);

            return;
        }
        if ($codigo === null) {
            return;
        }
        if ($turma->school_id !== $escola->id || $censo?->school_class_id !== $turma->id
            || $censo?->census_code === null || $registro->valores[3] !== $censo->census_code) {
            $registro->pendencias[] = $this->pendencia('20', 'escopo');

            return;
        }
        // Na Matrícula Inicial V6, 20/4, 50/6 e 60/6 são somente
        // exportação. O código devolvido é preservado no cadastro, não no
        // arquivo de importação (o mesmo vale para a matrícula em 60/7).
        if (! $leiaute->campo('20', 4)->somenteExportacao()) {
            if (ValidadorDeCampo::conferir($leiaute->campo('20', 4), $codigo) !== []) {
                $registro->pendencias[] = $this->pendencia('20', 'formato');
            } else {
                $registro->valores[4] = $codigo;
            }
        }
    }

    /** @return array{?string, ?string} Código aceito ou motivo estático da recusa. */
    private function resolver(string $tipo, string $uuid, Leiaute $leiaute): array
    {
        $codigos = array_values($this->porEntidade[$tipo.'|'.$uuid] ?? []);
        if ($codigos === []) {
            return [null, null];
        }
        if (count($codigos) !== 1) {
            return [null, 'multiplo'];
        }
        $codigo = $codigos[0];
        $pessoa = in_array($tipo, self::PESSOAS, true);
        // Para turma, o formato do cadastro de retorno é 1 a 20 dígitos,
        // não o tamanho zero do campo reservado à exportação no V6.
        if ($pessoa ? ($codigo === '' || ValidadorDeCampo::conferir($leiaute->campo('30', 4), $codigo) !== [])
            : preg_match('/\A[0-9]{1,20}\z/D', $codigo) !== 1) {
            return [null, 'formato'];
        }
        if (count($this->porCodigo[$tipo.'|'.$codigo]) !== 1) {
            return [null, 'duplicado'];
        }

        return [$codigo, null];
    }

    /** O mesmo código também está num cadastro do outro tipo de pessoa. */
    private function compartilhadoEntreTipos(string $tipo, string $codigo): bool
    {
        $outro = $tipo === InepIdentifier::STUDENT ? InepIdentifier::STAFF_MEMBER : InepIdentifier::STUDENT;

        return isset($this->porCodigo[$outro.'|'.$codigo]);
    }

    private function pendencia(string $registro, string $motivo): Pendencia
    {
        $mensagem = match ($motivo) {
            'multiplo' => 'O cadastro tem mais de uma identificação Inep registrada. Confira o retorno antes de gerar o arquivo.',
            'duplicado' => 'A identificação Inep está vinculada a mais de um cadastro. Confira o retorno antes de gerar o arquivo.',
            'formato' => 'A identificação Inep registrada tem formato inválido.',
            'escopo' => 'Não foi possível comprovar a correspondência do identificador com o cadastro e o escopo do registro.',
        };

        return new Pendencia($registro, 4, $mensagem, regra: 'identificacao_inep_'.$motivo);
    }
}
