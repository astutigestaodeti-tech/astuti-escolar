<?php

namespace App\Students;

use Illuminate\Database\Connection;

/**
 * Allowlist explícita de identidade, não uma atualização genérica de FKs.
 * Tabelas desconhecidas bloqueiam a operação. Nunca selecionar conteúdo
 * pedagógico, clínico, de documentos ou de outros registros históricos.
 */
final class StudentMergeInventory
{
    public const MUTABLE = [
        'student_enrollments' => ['id', 'school_id', 'school_year_id', 'school_class_id', 'status', 'deleted_at', 'started_at', 'ended_at'],
        'student_guardians' => ['id', 'guardian_id', 'is_primary_contact'],
        'student_pickup_authorizations' => ['id'],
        'student_pickup_restrictions' => ['id'],
        'attendance_marks' => ['id', 'attendance_session_id', 'absence_justification_revision_id'],
        'student_health_profiles' => ['student_id'],
        'student_health_alerts' => ['id'],
        'waitlist_requests' => ['id'],
        'student_special_education' => ['student_id'],
        'active_search_cases' => ['id'],
        'multiprofessional_requests' => ['id'],
        'student_census' => ['student_id'],
        'presence_registrations' => ['id', 'school_id', 'school_year_id', 'period'],
    ];

    public const HISTORICAL = [
        'student_exits' => ['id'],
        'issued_documents' => ['id', 'active_search_case_id'],
        'student_prior_school_years' => ['id', 'school_year', 'deleted_at'],
        'absence_justifications' => ['id'],
        'archive_documents' => ['id'],
        'archive_document_versions' => ['id'],
        'archive_originals' => ['id'],
        'student_eja_completion_versions' => ['id'],
        'pi_match_suggestions' => ['id'],
        'student_social_benefits' => ['student_id'],
    ];

    /** Nomes em português simples para cada tipo de registro mostrado na prévia. */
    public const LABELS = [
        'student_enrollments' => 'Matrículas',
        'student_guardians' => 'Vínculos com responsáveis',
        'student_pickup_authorizations' => 'Autorizações de retirada',
        'student_pickup_restrictions' => 'Restrições de retirada',
        'attendance_marks' => 'Registros de frequência',
        'student_health_profiles' => 'Ficha de saúde',
        'student_health_alerts' => 'Alertas de saúde',
        'waitlist_requests' => 'Pedidos na lista de espera',
        'student_special_education' => 'Ficha de educação especial',
        'active_search_cases' => 'Casos de busca ativa',
        'multiprofessional_requests' => 'Encaminhamentos multiprofissionais',
        'student_census' => 'Ficha do Censo',
        'presence_registrations' => 'Cadastros de presença',
        'student_exits' => 'Saídas e transferências',
        'issued_documents' => 'Documentos emitidos',
        'student_prior_school_years' => 'Histórico de anos anteriores',
        'absence_justifications' => 'Justificativas de falta',
        'archive_documents' => 'Documentos do arquivo',
        'archive_document_versions' => 'Versões de documentos do arquivo',
        'archive_originals' => 'Originais do arquivo',
        'student_eja_completion_versions' => 'Decisões de conclusão da EJA',
        'pi_match_suggestions' => 'Sugestões históricas da primeira infância',
        'student_social_benefits' => 'Cadastro social protegido',
    ];

    public static function label(string $table): string
    {
        return self::LABELS[$table] ?? $table;
    }

    /** A PK dos três perfis singulares é a própria referência do aluno. */
    public static function key(string $table): string
    {
        return self::MUTABLE[$table][0] ?? self::HISTORICAL[$table][0];
    }

    public function schemaMatches(Connection $db): bool
    {
        $expected = array_keys(self::MUTABLE + self::HISTORICAL);
        sort($expected);
        $actual = $db->table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('column_name', 'student_id')
            ->pluck('table_name')->all();
        sort($actual);

        return $actual === $expected;
    }

    /** @return array<string, list<array>> */
    public function read(Connection $db, array $ids, bool $lock): array
    {
        $state = [];
        foreach (self::MUTABLE + self::HISTORICAL as $table => $columns) {
            $key = self::key($table);
            $query = $db->table($table)->whereIn('student_id', $ids)
                ->select(array_values(array_unique(['student_id', ...$columns])))
                ->selectRaw('xmin::text AS row_version, ctid::text AS row_location')
                ->orderBy('student_id')->orderBy($key);
            if ($lock && isset(self::MUTABLE[$table])) {
                $query->lockForUpdate();
            }
            $state[$table] = $query->get()->map(fn ($row): array => (array) $row)->all();
        }
        $query = $db->table('inep_identifiers')->where('kind', 'student')
            ->whereIn('entity_id', $ids)->select('id', 'entity_id')
            ->selectRaw('xmin::text AS row_version, ctid::text AS row_location')->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $state['inep_identifiers'] = $query->get()->map(fn ($row): array => (array) $row)->all();

        // Dependências indiretas das matrículas: tokens, sem conteúdo.
        $entries = array_column($state['student_enrollments'], 'id');
        $state['enrollment_dependencies'] = [];
        if ($entries !== []) {
            $references = $db->select(<<<'SQL'
                SELECT DISTINCT n.nspname AS schema_name, t.relname AS table_name, a.attname AS column_name
                FROM pg_constraint c
                JOIN pg_class t ON t.oid = c.conrelid
                JOIN pg_namespace n ON n.oid = t.relnamespace
                JOIN LATERAL unnest(c.conkey, c.confkey) AS k(source, target) ON true
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = k.source
                JOIN pg_attribute b ON b.attrelid = c.confrelid AND b.attnum = k.target
                WHERE c.contype = 'f' AND c.confrelid = 'public.student_enrollments'::regclass
                    AND n.nspname = 'public' AND b.attname = 'id'
                ORDER BY 1, 2, 3
                SQL);
            foreach ($references as $reference) {
                $name = $reference->table_name.'.'.$reference->column_name;
                $state['enrollment_dependencies'][$name] = $db->table($reference->table_name)
                    ->whereIn($reference->column_name, $entries)
                    ->selectRaw('xmin::text AS row_version, ctid::text AS row_location')
                    ->orderByRaw('ctid')->get()->map(fn ($row): array => (array) $row)->all();
            }
        }

        return $state;
    }

    /** @return list<string> */
    public function blockers(array $state, string $kept, string $merged): array
    {
        $blocks = [];
        // BOLSA02: nunca transferir, comparar ou escolher automaticamente
        // identificadores sociais entre cadastros de estudantes.
        if ($this->for(
            $state['student_social_benefits'],
            $merged,
        ) !== []) {
            $blocks[] = 'O cadastro de origem possui informações sociais protegidas. Solicite conferência administrativa antes da unificação.';
        }
        foreach ([
            'attendance_marks' => ['attendance_session_id'],
            'presence_registrations' => ['school_id', 'school_year_id', 'period'],
        ] as $table => $columns) {
            if ($this->collides($state[$table], $kept, $merged, $columns)) {
                $blocks[] = 'Conflito de unicidade: '.$table.'.';
            }
        }

        $left = $this->for($state['student_enrollments'], $kept);
        $right = $this->for($state['student_enrollments'], $merged);
        foreach (array_merge($left, $right) as $entry) {
            if ($entry['status'] === 'deceased') {
                $blocks[] = 'Existe vínculo com registro de óbito. Conferir antes da unificação.';
            }
        }
        foreach ($left as $a) {
            foreach ($right as $b) {
                if ($a['deleted_at'] !== null || $b['deleted_at'] !== null) {
                    continue;
                }
                if ($a['school_year_id'] !== $b['school_year_id']) {
                    continue;
                }
                if ($a['status'] === 'active' && $b['status'] === 'active') {
                    $blocks[] = 'Matrículas ativas no mesmo ano letivo. Conferir turmas e vínculos.';
                } elseif (($a['ended_at'] === null || $b['started_at'] === null || $a['ended_at'] >= $b['started_at'])
                    && ($b['ended_at'] === null || $a['started_at'] === null || $b['ended_at'] >= $a['started_at'])) {
                    $blocks[] = 'Matrículas sobrepostas no mesmo ano letivo.';
                }
            }
        }

        // O acervo tem FK composta com student_id; justificativas e anos
        // anteriores têm identidade protegida. Nunca contornar essas regras.
        if ($right !== [] && $this->for($state['archive_documents'], $merged) !== []) {
            $blocks[] = 'A matrícula de origem é referenciada pelo acervo imutável.';
        }

        if ($this->for($state['student_eja_completion_versions'], $merged) !== []) {
            $blocks[] = 'O cadastro duplicado possui decisões de conclusão da EJA. A unificação fica bloqueada para preservar a identidade e o histórico acadêmico dessas decisões. Solicite revisão à gestão responsável.';
        }
        if ($this->for($state['absence_justifications'], $merged) !== []) {
            $blocks[] = 'Existem justificativas imutáveis no cadastro de origem.';
        }
        foreach ($this->for($state['attendance_marks'], $merged) as $mark) {
            if ($mark['absence_justification_revision_id'] !== null) {
                $blocks[] = 'Há marca de frequência vinculada a uma justificativa imutável.';
            }
        }
        // As revisões anuais mantêm a identidade protegida por trigger.
        // Se ambas as fichas têm o mesmo ano, não inferir equivalência.
        $prior = array_values(array_filter($state['student_prior_school_years'], fn (array $r): bool => $r['deleted_at'] === null));
        if ($this->collides($prior, $kept, $merged, ['school_year'])) {
            $blocks[] = 'Os dois cadastros têm histórico anterior no mesmo ano.';
        }
        foreach ($this->for($state['issued_documents'], $merged) as $document) {
            if ($document['active_search_case_id'] !== null) {
                $blocks[] = 'Há documento imutável associado a caso de busca ativa.';
            }
        }
        foreach ($state['inep_identifiers'] as $identifier) {
            if ($identifier['entity_id'] === $merged) {
                $blocks[] = 'O cadastro de origem tem identificador Inep. Conferir com a gestão do Censo.';
            }
        }

        return array_values(array_unique($blocks));
    }

    /**
     * Decide o que fica usando apenas chaves e a marca de contato principal.
     * Não lê nem compara o conteúdo dos perfis.
     *
     * @return array{retained: array<string, list<string>>, warnings: list<string>}
     */
    public function retention(array $state, string $kept, string $merged): array
    {
        $retained = [];
        $warnings = [];
        foreach ([
            'student_health_profiles' => 'A ficha de saúde',
            'student_special_education' => 'A ficha de educação especial',
            'student_census' => 'A ficha do Censo',
        ] as $table => $label) {
            if ($this->for($state[$table], $kept) !== [] && $this->for($state[$table], $merged) !== []) {
                $retained[$table] = [$merged];
                $warnings[] = $label.' do cadastro duplicado fica guardada no cadastro de origem. Confira e atualize a ficha do cadastro mantido depois da unificação.';
            }
        }

        $keepers = $this->for($state['student_guardians'], $kept);
        $guardianIds = array_column($keepers, 'guardian_id');
        $hasPrimary = array_any($keepers, fn (array $row): bool => (bool) $row['is_primary_contact']);
        $sameGuardian = false;
        $twoPrimary = false;
        foreach ($this->for($state['student_guardians'], $merged) as $row) {
            $same = in_array($row['guardian_id'], $guardianIds, true);
            $primary = $hasPrimary && (bool) $row['is_primary_contact'];
            if ($same || $primary) {
                $retained['student_guardians'][] = $row['id'];
                $sameGuardian = $sameGuardian || $same;
                $twoPrimary = $twoPrimary || $primary;
            }
        }
        if ($sameGuardian) {
            $warnings[] = 'O vínculo com o mesmo responsável fica guardado no cadastro de origem. Confira os responsáveis do cadastro mantido depois da unificação.';
        }
        if ($twoPrimary) {
            $warnings[] = 'O contato principal do cadastro duplicado fica guardado no cadastro de origem. Confira o contato principal do cadastro mantido depois da unificação.';
        }

        return ['retained' => $retained, 'warnings' => $warnings];
    }

    public function for(array $rows, string $student): array
    {
        return array_values(array_filter($rows, fn (array $r): bool => $r['student_id'] === $student));
    }

    private function collides(array $rows, string $kept, string $merged, array $columns): bool
    {
        $keys = [];
        foreach ($this->for($rows, $kept) as $row) {
            $keys[json_encode(array_intersect_key($row, array_flip($columns)), JSON_THROW_ON_ERROR)] = true;
        }
        foreach ($this->for($rows, $merged) as $row) {
            if (isset($keys[json_encode(array_intersect_key($row, array_flip($columns)), JSON_THROW_ON_ERROR)])) {
                return true;
            }
        }

        return false;
    }
}
