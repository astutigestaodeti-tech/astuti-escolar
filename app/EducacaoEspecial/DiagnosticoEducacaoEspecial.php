<?php

namespace App\EducacaoEspecial;

use App\Academics\EnrollmentAllocationHistory;
use App\Educacenso\RecursosDeProva;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentSpecialEducation;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Agregado interno de fontes, não classificação clínica ou direito a atendimento. */
final class DiagnosticoEducacaoEspecial
{
    private const ANO_V6 = 2026;

    /** @param list<string> $escolas Escopo previamente autorizado pelo chamador. */
    public function para(array $escolas, SchoolYear $ano, string $corte): array
    {
        $ano->getConnectionName();
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $corte);
        if ($data === false || $data->format('Y-m-d') !== $corte) {
            throw new InvalidArgumentException('Corte inválido.');
        }
        foreach ($escolas as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new InvalidArgumentException('Escola inválida.');
            }
        }
        $escolas = array_values(array_unique($escolas));
        sort($escolas);
        $db = DB::connection('tenant');
        if ($db->transactionLevel() !== 0) {
            throw new LogicException('O diagnóstico exige transação própria somente leitura.');
        }

        return $db->transaction(function () use ($db, $escolas, $ano, $corte): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->coletar($escolas, SchoolYear::query()->findOrFail($ano->id), $corte);
        });
    }

    private function coletar(array $escolas, SchoolYear $ano, string $corte): array
    {
        $existentes = School::query()->whereIn('id', $escolas)->pluck('id')->all();
        if (array_diff($escolas, $existentes) !== []) {
            throw new InvalidArgumentException('Escola indisponível no município.');
        }
        $disponivel = $ano->status !== 'planned' && $ano->start_date !== null && $ano->end_date !== null
            && $corte >= $ano->start_date->toDateString() && $corte <= $ano->end_date->toDateString()
            && $corte <= today()->toDateString();
        $r = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'ano_letivo' => $ano->year, 'corte' => $corte,
            'atributos_na_emissao' => today()->toDateString(),
            'estado_vigencia_cadastro' => 'desconhecido',
            'unidade' => 'vinculos', 'ano_leiaute' => self::ANO_V6,
            'estado_mapeamento' => 'provisorio_S03',
            'rotulo' => 'Cadastro declarado na emissão versus alocação AEE no corte; diagnóstico provisório, não prova de execução ou direito a repasse.',
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        if (! $disponivel || $escolas === []) {
            return $r;
        }

        $unidades = array_fill_keys($escolas, $this->vazio());
        $elegiveis = $curriculares = $aee = [];
        foreach ($this->vinculos($escolas, $ano, $corte) as $v) {
            $u = &$unidades[$v->escola];
            $tipo = (int) $v->class_type;
            $motivo = match (true) {
                ! $this->janelaComprovada($v), $v->turma_comprovada === null => 'alocacao_ou_janela_nao_comprovada',
                $tipo === 4 => 'atividade_complementar',
                ! in_array($tipo, [5, 6, 9], true) => 'tipo_nao_comprovado',
                $tipo !== 5 && (int) $v->conflito === 1 => 'conflito_de_vinculos_curriculares',
                default => null,
            };
            if ($motivo !== null) {
                if ($motivo === 'atividade_complementar') {
                    $u['universo']['fora_escopo']++;
                } else {
                    $u['universo']['indeterminados']++;
                    $this->pendencia($u['universo'], $motivo);
                }
                unset($u);

                continue;
            }
            $u['universo']['elegiveis']++;
            $elegiveis[$v->vinculo] = $v;
            if ($tipo === 5) {
                $u['universo']['aee']++;
                $aee[$v->pessoa][] = $v->escola;
            } else {
                $u['universo']['curriculares']++;
                $curriculares[$v->pessoa] = true;
            }
            unset($u);
        }

        // Somente os quatro arrays estruturados e metadados do cadastro de
        // pessoas elegíveis. Não carregar Student, observações ou snapshots.
        $cadastros = DB::connection('tenant')->table('student_special_education')
            ->whereIn('student_id', array_values(array_unique(array_map(fn ($v) => $v->pessoa, $elegiveis))))
            ->select('student_id', 'conditions', 'learning_disorders', 'exam_resources', 'aee_activities',
                'aee_status', 'aee_school_id', 'aee_started_on', 'created_at', 'updated_at')
            ->selectRaw('CAST(support_professional AS integer) AS apoio')
            ->get()->keyBy('student_id');

        foreach ($elegiveis as $v) {
            $u = &$unidades[$v->escola];
            $cadastro = $cadastros->get($v->pessoa);
            $ofertas = $aee[$v->pessoa] ?? [];
            $tipoAee = (int) $v->class_type === 5;
            [$estado, $publico, $situacao, $atividades, $escolaDeclarada] = $this->cadastro(
                $u, $cadastro, $corte, $escolas, $ofertas, $tipoAee, (int) $v->classe_especial_na_emissao === 1
            );
            $u['cadastro'][$estado]++;
            if ($tipoAee) {
                $u['oferta']['vinculos_tipo_5_comprovados']++;
                if ($publico !== true) {
                    $u['oferta']['sem_publico_declarado']++;
                    $this->pendencia($u['oferta'], 'aee_sem_publico_declarado');
                } else {
                    $u['oferta']['com_publico_declarado']++;
                }
                if (! isset($curriculares[$v->pessoa])) {
                    $this->pendencia($u['oferta'], 'aee_sem_curricular_comprovado_no_escopo');
                }
                if (count($ofertas) > 1) {
                    $this->pendencia($u['oferta'], 'aee_multiplo_no_escopo');
                }
                if ($atividades !== true) {
                    $this->pendencia($u['mapeamento'], 'registro_60_10_20_atividade_nao_comprovada');
                }
                if ($situacao !== 'participa') {
                    $this->pendencia($u['oferta'], 'aee_sem_participacao_declarada');
                }
                if ($escolaDeclarada !== null && $escolaDeclarada !== $v->escola) {
                    $this->pendencia($u['oferta'], 'escola_ofertante_diverge_da_declarada');
                }
            } else {
                // Comparação por vínculo curricular; a oferta pode estar
                // em outra escola autorizada. Não repetir o vínculo tipo 5.
                $c = &$u['comparacao_curricular'];
                $comOferta = $ofertas !== [];
                if ($publico === true) {
                    $c[$comOferta ? 'publico_declarado_com_oferta_comprovada' : 'publico_declarado_sem_oferta_comprovada']++;
                    if (! $comOferta) {
                        $this->pendencia($c, 'oferta_aee_nao_comprovada_no_escopo');
                    }
                } else {
                    $c[$comOferta ? 'oferta_comprovada_sem_publico_declarado' : 'publico_e_oferta_indeterminados']++;
                    if ($comOferta) {
                        $this->pendencia($c, 'aee_sem_publico_declarado');
                    }
                }
                if ($situacao === 'participa') {
                    $c[$comOferta ? 'participacao_declarada_com_oferta_comprovada' : 'participacao_declarada_sem_oferta_comprovada']++;
                    if (! $comOferta) {
                        $this->pendencia($c, 'participacao_sem_alocacao_tipo_5_no_escopo');
                    }
                } elseif ($comOferta) {
                    $c['oferta_comprovada_sem_participacao_declarada']++;
                    $this->pendencia($c, 'situacao_aee_nao_confere_com_oferta');
                }
                unset($c);
            }
            unset($u);
        }

        $rede = $this->vazio();
        foreach ($unidades as $id => $u) {
            $r['escolas'][$id] = $this->finalizar($u);
            foreach ($u as $grupo => $contagens) {
                foreach ($contagens as $chave => $n) {
                    if ($chave === 'pendencias') {
                        foreach ($n as $motivo => $quantidade) {
                            $rede[$grupo][$chave][$motivo] = ($rede[$grupo][$chave][$motivo] ?? 0) + $quantidade;
                        }
                    } else {
                        $rede[$grupo][$chave] += $n;
                    }
                }
            }
        }
        $r['rede'] = $this->finalizar($rede);

        return $r;
    }

    private function vinculos(array $escolas, SchoolYear $ano, string $corte): Collection
    {
        $db = DB::connection('tenant');
        $alocacoes = EnrollmentAllocationHistory::atDate($corte)
            ->where('school_year_id', $ano->id)->whereIn('school_id', $escolas)
            ->select('enrollment_id', 'school_id', 'school_year_id', 'school_class_id',
                'inep_stage_code', 'class_inep_stage_code', 'class_type');

        // A mesma fronteira semiaberta do #407. Candidatos incertos não
        // são descartados silenciosamente; não ler turma atual do vínculo.
        return $db->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->leftJoinSub($alocacoes, 'a', function (JoinClause $join): void {
                $join->on('a.enrollment_id', '=', 'e.id')->on('a.school_id', '=', 'e.school_id')
                    ->on('a.school_year_id', '=', 'e.school_year_id');
            })
            ->leftJoin('school_classes as t', function (JoinClause $join): void {
                $join->on('t.id', '=', 'a.school_class_id')->on('t.school_id', '=', 'e.school_id')
                    ->on('t.school_year_id', '=', 'e.school_year_id')->whereNull('t.deleted_at');
            })
            ->leftJoin('school_class_census as cc', 'cc.school_class_id', '=', 't.id')
            ->where('e.school_year_id', $ano->id)->whereIn('e.school_id', $escolas)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->where(function (Builder $q) use ($corte): void {
                $q->whereNull('e.started_at')->orWhere(function (Builder $janela) use ($corte): void {
                    $janela->where('e.started_at', '<=', $corte)
                        ->where(fn (Builder $fim) => $fim->whereNull('e.ended_at')
                            ->orWhere('e.ended_at', '>', $corte)->orWhereColumn('e.ended_at', '<', 'e.started_at'));
                });
            })
            ->select('e.id as vinculo', 'e.school_id as escola', 'e.student_id as pessoa', 'e.started_at', 'e.ended_at', 'e.status',
                't.id as turma_comprovada', 'a.inep_stage_code', 'a.class_inep_stage_code', 'a.class_type')
            ->selectRaw('CAST(cc.special_class AS integer) AS classe_especial_na_emissao')
            // Fora do escopo só o booleano de concorrência; nunca carregar
            // matrícula, escola ou atributos externos. Tipo adicional
            // comprovado não representa uma segunda matrícula curricular.
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM student_enrollments other
                    JOIN schools os ON os.id = other.school_id AND os.deleted_at IS NULL
                    WHERE other.student_id = e.student_id
                      AND other.school_year_id = e.school_year_id
                      AND other.id <> e.id AND other.deleted_at IS NULL
                      AND (other.started_at IS NULL OR (other.started_at <= ?
                        AND (other.ended_at IS NULL OR other.ended_at > ? OR other.ended_at < other.started_at)))
                      AND NOT EXISTS (
                        SELECT 1 FROM enrollment_class_allocations oa
                        JOIN school_classes ot ON ot.id = oa.school_class_id
                          AND ot.school_id = other.school_id AND ot.school_year_id = other.school_year_id
                          AND ot.deleted_at IS NULL
                        WHERE oa.enrollment_id = other.id AND oa.school_id = other.school_id
                          AND oa.school_year_id = other.school_year_id AND oa.class_type IN (4, 5)
                          AND oa.valid_from <= ? AND (oa.valid_until IS NULL OR oa.valid_until > ?)
                          AND other.started_at IS NOT NULL
                          AND (other.ended_at IS NULL AND other.status = 'active'
                            OR other.ended_at > other.started_at)
                      )
                ) AS integer) AS conflito
                SQL, [$corte, $corte, $corte, $corte])
            ->get();
    }

    private function janelaComprovada(object $l): bool
    {
        return $l->started_at !== null && ($l->ended_at === null
            ? $l->status === 'active' : $l->ended_at > $l->started_at);
    }

    /** Não devolver categorias, texto ou identificadores; somente classificação transitória. */
    private function cadastro(array &$u, ?object $d, string $corte, array $escolas, array $ofertas, bool $tipoAee, bool $classeEspecial): array
    {
        if ($d === null) {
            $this->pendencia($u['cadastro'], 'cadastro_ausente');
            $this->pendencia($u['mapeamento'], 'registro_30_17_29_desconhecidos');
            if ($tipoAee || $classeEspecial) {
                $this->pendencia($u['mapeamento'], 'registro_30_17_2_publico_nao_declarado');
            }

            return ['sem_informacao', null, null, null, null];
        }

        $condicoes = $this->lista($d->conditions, StudentSpecialEducation::CONDITIONS);
        $transtornos = $this->lista($d->learning_disorders, StudentSpecialEducation::LEARNING_DISORDERS);
        $recursos = $this->lista($d->exam_resources, StudentSpecialEducation::EXAM_RESOURCES);
        $atividades = $this->lista($d->aee_activities, StudentSpecialEducation::AEE_ACTIVITIES);
        $inconsistente = in_array(null, [$condicoes, $transtornos, $recursos, $atividades], true);
        if ($inconsistente) {
            $this->pendencia($u['cadastro'], 'lista_estruturada_invalida_ou_duplicada');
            $this->pendencia($u['mapeamento'], 'categoria_sem_mapeamento_estruturado_v6');
        }
        // Vazio nunca é uma negativa explícita. Os domínios têm
        // cobertura independente, mesmo com alguma declaração preenchida.
        if ($condicoes === [] || $condicoes === null) {
            $this->pendencia($u['mapeamento'], 'registro_30_17_desconhecido');
        }
        if ($transtornos === [] || $transtornos === null) {
            $this->pendencia($u['mapeamento'], 'registro_30_29_desconhecido');
        }
        $publico = $condicoes !== null && $condicoes !== [] ? true : null;
        if (($tipoAee || $classeEspecial) && $publico !== true) {
            $this->pendencia($u['mapeamento'], 'registro_30_17_2_publico_nao_declarado');
        }
        if ($recursos === [] && ($publico === true || ($transtornos !== null && $transtornos !== []))) {
            $this->pendencia($u['mapeamento'], 'registro_30_49_negativa_nao_comprovada');
        }
        if ($recursos !== null && $recursos !== [] && $condicoes !== null && $transtornos !== null) {
            if (RecursosDeProva::naoPermitidos($condicoes, $transtornos, $recursos, self::ANO_V6) !== []) {
                $this->pendencia($u['mapeamento'], 'registro_30_recurso_incompativel_v6_provisorio');
            }
        }

        $situacao = $d->aee_status;
        if ($situacao !== null && ! array_key_exists($situacao, StudentSpecialEducation::AEE_STATUSES)) {
            $this->pendencia($u['cadastro'], 'situacao_aee_invalida');
            $situacao = null;
            $inconsistente = true;
        }
        if ($situacao === null) {
            $this->pendencia($u['cadastro'], 'situacao_aee_desconhecida');
        }
        if ($d->apoio === null) {
            $this->pendencia($u['cadastro'], 'apoio_desconhecido');
        }
        if ($situacao === 'participa') {
            if ($d->aee_school_id === null) {
                $this->pendencia($u['cadastro'], 'participacao_sem_escola_declarada');
                $inconsistente = true;
            } elseif (! in_array($d->aee_school_id, $escolas, true)) {
                $this->pendencia($u['fontes_temporais'], 'escola_declarada_fora_do_escopo');
            } elseif ($ofertas !== [] && ! in_array($d->aee_school_id, $ofertas, true)) {
                $this->pendencia($u['fontes_temporais'], 'escola_declarada_sem_oferta_correspondente');
            }
            if ($d->aee_started_on === null) {
                $this->pendencia($u['fontes_temporais'], 'inicio_aee_desconhecido');
            } elseif ($d->aee_started_on > $corte) {
                $this->pendencia($u['fontes_temporais'], 'inicio_aee_posterior_ao_corte');
            }
        } elseif ($d->aee_school_id !== null || $d->aee_started_on !== null || ($atividades !== null && $atividades !== [])) {
            $this->pendencia($u['cadastro'], 'dados_aee_sem_situacao_participa');
            $inconsistente = true;
        }

        $this->pendencia($u['fontes_temporais'], 'cadastro_sem_vigencia_historica');
        $criacao = $this->dia($d->created_at);
        $alteracao = $this->dia($d->updated_at);
        if ($criacao === null || $alteracao === null || $alteracao < $criacao) {
            $this->pendencia($u['fontes_temporais'], 'registro_temporal_nao_comprovado');
        } elseif ($criacao > $corte || $alteracao > $corte) {
            $this->pendencia($u['fontes_temporais'], 'cadastro_registrado_ou_alterado_apos_corte');
        }
        if ($tipoAee && $atividades !== null && $atividades !== []) {
            $this->pendencia($u['fontes_temporais'], 'atividade_global_sem_vigencia_por_oferta');
        }
        if ($classeEspecial) {
            $this->pendencia($u['fontes_temporais'], 'classe_especial_atributo_na_emissao');
        }
        $temInformacao = $publico === true || ($transtornos !== null && $transtornos !== [])
            || ($recursos !== null && $recursos !== []) || ($atividades !== null && $atividades !== [])
            || $situacao !== null || $d->apoio !== null;
        $estado = $inconsistente ? 'inconsistentes' : ($temInformacao ? 'declarados' : 'sem_informacao');
        if ($estado === 'sem_informacao') {
            $this->pendencia($u['cadastro'], 'registro_vazio_sem_negativa_confirmada');
        }

        return [$estado, $publico, $situacao, $atividades === null ? null : $atividades !== [], $d->aee_school_id];
    }

    /** Somente listas de chaves conhecidas, sem transformar lixo em categoria. */
    private function lista(?string $json, array $permitidas): ?array
    {
        $valores = $json === null ? null : json_decode($json, true);
        if (! is_array($valores) || ! array_is_list($valores)) {
            return null;
        }
        foreach ($valores as $valor) {
            if (! is_string($valor) || ! array_key_exists($valor, $permitidas)) {
                return null;
            }
        }

        return count(array_unique($valores)) === count($valores) ? $valores : null;
    }

    private function dia(?string $timestamp): ?string
    {
        return $timestamp === null ? null : Carbon::parse($timestamp)->setTimezone(config('app.timezone'))->toDateString();
    }

    private function vazio(): array
    {
        return [
            'universo' => ['elegiveis' => 0, 'curriculares' => 0, 'aee' => 0, 'indeterminados' => 0, 'fora_escopo' => 0, 'pendencias' => []],
            'cadastro' => ['declarados' => 0, 'sem_informacao' => 0, 'inconsistentes' => 0, 'pendencias' => []],
            'comparacao_curricular' => [
                'publico_declarado_com_oferta_comprovada' => 0, 'publico_declarado_sem_oferta_comprovada' => 0,
                'oferta_comprovada_sem_publico_declarado' => 0, 'publico_e_oferta_indeterminados' => 0,
                'participacao_declarada_com_oferta_comprovada' => 0, 'participacao_declarada_sem_oferta_comprovada' => 0,
                'oferta_comprovada_sem_participacao_declarada' => 0, 'pendencias' => [],
            ],
            'oferta' => ['vinculos_tipo_5_comprovados' => 0, 'com_publico_declarado' => 0, 'sem_publico_declarado' => 0, 'pendencias' => []],
            'fontes_temporais' => ['pendencias' => []],
            'mapeamento' => ['pendencias' => []],
        ];
    }

    private function pendencia(array &$grupo, string $motivo): void
    {
        $grupo['pendencias'][$motivo] = ($grupo['pendencias'][$motivo] ?? 0) + 1;
    }

    private function finalizar(array $u): array
    {
        $n = $u['universo']['elegiveis'];
        $u['cadastro']['cobertura_pct'] = $n > 0 ? round(100 * $u['cadastro']['declarados'] / $n, 1) : null;
        // Nenhuma declaração conhecida não demonstra ausência de público.
        $c = &$u['comparacao_curricular'];
        if ($c['publico_declarado_com_oferta_comprovada'] + $c['publico_declarado_sem_oferta_comprovada'] === 0) {
            $c['publico_declarado_com_oferta_comprovada'] = null;
            $c['publico_declarado_sem_oferta_comprovada'] = null;
        }
        if ($c['participacao_declarada_com_oferta_comprovada'] + $c['participacao_declarada_sem_oferta_comprovada'] === 0) {
            $c['participacao_declarada_com_oferta_comprovada'] = null;
            $c['participacao_declarada_sem_oferta_comprovada'] = null;
        }
        unset($c);

        return $u;
    }
}
