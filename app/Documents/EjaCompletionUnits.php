<?php

namespace App\Documents;

use Illuminate\Validation\ValidationException;

final class EjaCompletionUnits
{
    public const NATIONAL_MINIMUM_MINUTES = 96000;

    public const AREAS = [
        'linguagens',
        'matematica',
        'ciencias_natureza',
        'ciencias_humanas',
    ];

    public const SOURCE_TYPES = [
        'rede',
        'estudos_anteriores',
        'aproveitamento_formal',
    ];

    private const MAX_UNITS = 1000;

    /**
     * A configuração curricular é estabelecida pela rede.
     * Nenhuma unidade ou carga curricular é criada pelo formulário do aluno.
     *
     * @return array<string, array>
     */
    public static function requirements(array $units, int $requiredMinutes): array
    {
        if ($requiredMinutes < self::NATIONAL_MINIMUM_MINUTES
            || ! array_is_list($units)
            || $units === []
            || count($units) > self::MAX_UNITS) {
            self::reject('Configuração curricular da EJA inválida.');
        }

        $normalized = [];
        $areas = [];
        $total = 0;

        foreach ($units as $unit) {
            if (! is_array($unit)
                || ! self::exactKeys($unit, [
                    'unit_id',
                    'component_id',
                    'area',
                    'module',
                    'minutes',
                ])
                || ! self::uuid($unit['unit_id'])
                || ! self::uuid($unit['component_id'])
                || ! in_array($unit['area'], self::AREAS, true)
                || ! is_int($unit['module'])
                || $unit['module'] < 1
                || $unit['module'] > 100
                || ! is_int($unit['minutes'])
                || $unit['minutes'] < 1
                || $unit['minutes'] > 1000000) {
                self::reject('Unidade curricular da política inválida.');
            }

            if (isset($normalized[$unit['unit_id']])) {
                self::reject('A política contém unidade curricular duplicada.');
            }

            $normalized[$unit['unit_id']] = [
                'unit_id' => $unit['unit_id'],
                'component_id' => $unit['component_id'],
                'area' => $unit['area'],
                'module' => $unit['module'],
                'minutes' => $unit['minutes'],
            ];

            $areas[$unit['area']] = true;
            $total += $unit['minutes'];
        }

        if ($total < $requiredMinutes
            || array_diff(self::AREAS, array_keys($areas)) !== []) {
            self::reject(
                'A configuração não contempla a carga ou as áreas curriculares exigidas.'
            );
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Entrada do serviço: identificadores, nunca nomes, carga horária,
     * hashes fornecidos pelo operador ou conteúdo documental livre.
     */
    public static function selections(array $selections): array
    {
        if (! array_is_list($selections)
            || count($selections) > self::MAX_UNITS) {
            self::reject('Seleção de unidades curriculares inválida.');
        }

        $normalized = [];

        foreach ($selections as $selection) {
            if (! is_array($selection)
                || ! self::exactKeys($selection, [
                    'unit_id',
                    'source_type',
                    'source_id',
                ])
                || ! self::uuid($selection['unit_id'])
                || ! self::uuid($selection['source_id'])
                || ! in_array(
                    $selection['source_type'],
                    self::SOURCE_TYPES,
                    true
                )) {
                self::reject('Referência curricular inválida.');
            }

            if (isset($normalized[$selection['unit_id']])) {
                self::reject('Unidade curricular duplicada.');
            }

            $normalized[$selection['unit_id']] = [
                'unit_id' => $selection['unit_id'],
                'source_type' => $selection['source_type'],
                'source_id' => $selection['source_id'],
            ];
        }

        ksort($normalized, SORT_STRING);

        return array_values($normalized);
    }

    /**
     * O resolvedor interno verifica a fonte e calcula sua impressão digital.
     * O chamador externo nunca fornece capacidade ou hash de evidência.
     *
     * @return array{units: array, total: int, complete: bool}
     */
    public static function compile(
        array $requirements,
        array $selections,
        callable $resolve,
    ): array {
        $units = [];
        $budgets = [];
        $used = [];
        $total = 0;

        foreach (self::selections($selections) as $selection) {
            $requirement = $requirements[$selection['unit_id']] ?? null;

            if ($requirement === null) {
                self::reject('Unidade não prevista na configuração curricular.');
            }

            $evidence = $resolve($requirement, $selection);

            if (! is_array($evidence)
                || ! self::exactKeys($evidence, [
                    'source_sha256',
                    'source_revision',
                    'matrix_id',
                    'budget_key',
                    'capacity_minutes',
                    'exclusive_key',
                ])
                || ! is_string($evidence['source_sha256'])
                || preg_match(
                    '/\A[0-9a-f]{64}\z/D',
                    $evidence['source_sha256']
                ) !== 1
                || ! is_int($evidence['source_revision'])
                || $evidence['source_revision'] < 1
                || ($evidence['matrix_id'] !== null
                    && ! self::uuid($evidence['matrix_id']))
                || ! is_string($evidence['budget_key'])
                || $evidence['budget_key'] === ''
                || ! is_int($evidence['capacity_minutes'])
                || $evidence['capacity_minutes'] < 1
                || ($evidence['exclusive_key'] !== null
                    && ! is_string($evidence['exclusive_key']))) {
                self::reject('Fonte curricular inválida.');
            }

            $exclusive = $evidence['exclusive_key'];

            if ($exclusive !== null && isset($used[$exclusive])) {
                self::reject('A mesma evidência curricular foi utilizada mais de uma vez.');
            }

            if ($exclusive !== null) {
                $used[$exclusive] = true;
            }

            $key = $evidence['budget_key'];

            if (isset($budgets[$key])
                && $budgets[$key]['capacity'] !== $evidence['capacity_minutes']) {
                self::reject('Capacidade divergente para a mesma fonte curricular.');
            }

            $budgets[$key] ??= [
                'used' => 0,
                'capacity' => $evidence['capacity_minutes'],
            ];

            $budgets[$key]['used'] += $requirement['minutes'];

            if ($budgets[$key]['used'] > $budgets[$key]['capacity']) {
                self::reject('Carga reconhecida excede a carga comprovada pela fonte.');
            }

            // Somente estas chaves chegam ao JSON persistido.
            $units[] = [
                'unit_id' => $requirement['unit_id'],
                'component_id' => $requirement['component_id'],
                'area' => $requirement['area'],
                'module' => $requirement['module'],
                'minutes' => $requirement['minutes'],
                'source_type' => $selection['source_type'],
                'source_id' => $selection['source_id'],
                'source_revision' => $evidence['source_revision'],
                'matrix_id' => $evidence['matrix_id'],
                'source_sha256' => $evidence['source_sha256'],
            ];

            $total += $requirement['minutes'];
        }

        return [
            'units' => $units,
            'total' => $total,
            'complete' => count($units) === count($requirements),
        ];
    }

    public static function uuid(mixed $value): bool
    {
        return is_string($value)
            && preg_match(
                '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/D',
                $value
            ) === 1;
    }

    private static function exactKeys(array $value, array $keys): bool
    {
        $actual = array_keys($value);

        sort($actual, SORT_STRING);
        sort($keys, SORT_STRING);

        return $actual === $keys;
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'recognized_units' => $message,
        ]);
    }
}
