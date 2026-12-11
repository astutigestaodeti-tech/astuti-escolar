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
    ];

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
        foreach (['student_health_profiles', 'student_special_education', 'student_census'] as $table) {
            if ($this->for($state[$table], $kept) !== [] && $this->for($state[$table], $merged) !== []) {
                $blocks[] = 'Conflito de unicidade: '.$table.'.';
            }
        }
        foreach ([
            'student_guardians' => ['guardian_id'],
            'attendance_marks' => ['attendance_session_id'],
            'presence_registrations' => ['school_id', 'school_year_id', 'period'],
        ] as $table => $columns) {
            if ($this->collides($state[$table], $kept, $merged, $columns)) {
                $blocks[] = 'Conflito de unicidade: '.$table.'.';
            }
        }
        $primary = array_values(array_filter($state['student_guardians'], fn (array $r): bool => (bool) $r['is_primary_contact']));
        if ($this->for($primary, $kept) !== [] && $this->for($primary, $merged) !== []) {
            $blocks[] = 'Os dois cadastros têm contato principal.';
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
