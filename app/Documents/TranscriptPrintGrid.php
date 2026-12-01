<?php

namespace App\Documents;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Projeção exclusivamente visual: nunca consulta cadastros nem recalcula resultados. */
final class TranscriptPrintGrid
{
    public static function build(array $years): array
    {
        $rows = [];
        $notes = [];
        foreach ($years as $index => $year) {
            $segments = $year['segments'] ?? [];
            $terminal = $segments === [] ? null : end($segments);
            $components = $terminal['components'] ?? [];
            $used = [];
            foreach ($components as $component) {
                $key = self::key($component['name']);
                $used[$key] = true;
                self::cell($rows, $index, $component['name'], $component['grade'] ?? null, $component['hours'] ?? null);
            }
            foreach ($year['grades'] ?? [] as $name => $grade) {
                if (! isset($used[self::key($name)])) {
                    self::cell($rows, $index, $name, $grade, null);
                }
            }

            foreach ($year['component_frequency'] ?? [] as $item) {
                $key = self::key($item['name']);
                $rows[$key] ??= ['name' => $item['name'], 'cells' => []];
                $rows[$key]['cells'][$index] ??= ['grade' => null, 'hours' => null];
                $rows[$key]['cells'][$index]['component_frequency'] = $item;
            }

            if ($terminal['descriptive'] ?? false) {
                self::cell($rows, $index, 'Avaliação', 'Avaliação descritiva', null);
            }
            // Não confundir notas de origem com o resultado anual terminal.
            // Preservar as fontes de cada segmento em notas, sem somar matrizes.
            foreach ($segments as $segmentIndex => $segment) {
                foreach ($segment['external_assessments'] ?? [] as $external) {
                    $notes[] = [
                        'year' => $year['year'],
                        'text' => $external['component'].' - '.$external['source_school'].': '
                            .$external['grade'].' (escala original '.$external['scale'].'). Equivalência: '
                            .(($external['equivalence_decided'] ?? false) ? ($external['equivalence'] ?? 'Sem conversão') : 'Pendente')
                            .'. Documento: '.$external['source_document'].'.',
                    ];
                }
                if (count($segments) > 1 && $segmentIndex < count($segments) - 1) {
                    $values = [];
                    foreach ($segment['components'] ?? [] as $component) {
                        $values[] = $component['name'].': '.self::value($component['grade'] ?? null);
                    }
                    if ($values !== [] || ($segment['descriptive'] ?? false)) {
                        $notes[] = [
                            'year' => $year['year'],
                            'text' => 'Segmento de origem '.$segment['school'].': '.implode('; ', $values)
                                .(($segment['descriptive'] ?? false) ? ' Avaliação descritiva.' : '.'),
                        ];
                    }
                }
            }
            if (filled($year['original_scale'] ?? null)) {
                $notes[] = ['year' => $year['year'], 'text' => 'Escala original: '.$year['original_scale'].'.'];
            }
            if (isset($terminal['policy']['maximum'])) {
                $notes[] = ['year' => $year['year'], 'text' => 'Escala da rede: 0 a '.$terminal['policy']['maximum'].'.'];
            }
        }

        return ['rows' => array_values($rows), 'notes' => $notes];
    }

    private static function key(string $name): string
    {
        return Str::lower(Str::ascii(Str::squish($name)));
    }

    private static function cell(array &$rows, int $index, string $name, mixed $grade, mixed $hours): void
    {
        $key = self::key($name);
        $cell = ['grade' => $grade, 'hours' => $hours];
        $rows[$key] ??= ['name' => $name, 'cells' => []];
        // Dois nomes normalizados iguais no mesmo ano não autorizam apagar
        // uma nota diferente. A segunda ocorrência tem sua própria linha.
        if (isset($rows[$key]['cells'][$index])) {
            if ($rows[$key]['cells'][$index] === $cell) {
                return;
            }
            $suffix = 2;
            while (isset($rows[$key.':'.$suffix]['cells'][$index])) {
                $suffix++;
            }
            $key .= ':'.$suffix;
            $rows[$key] ??= ['name' => $name, 'cells' => []];
        }
        $rows[$key]['cells'][$index] = $cell;
    }

    public static function value(mixed $value): string
    {
        return $value === null || $value === '' ? '-' : (string) $value;
    }

    public static function hours(mixed $value): string
    {
        return $value === null || $value === '' ? '-' : number_format((float) $value, 2, ',', '.').' h';
    }

    public static function period(array $segment): string
    {
        $start = isset($segment['started_at']) ? Carbon::parse($segment['started_at'])->format('d/m/Y') : null;
        $end = isset($segment['ended_at']) ? Carbon::parse($segment['ended_at'])->format('d/m/Y') : null;

        return match (true) {
            $start !== null && $end !== null => $start.' a '.$end,
            $start !== null => 'desde '.$start,
            $end !== null => 'até '.$end,
            default => '-',
        };
    }

    public static function stage(string $stage): string
    {
        return preg_replace('/ do Ensino Fundamental$/u', '', $stage) ?? $stage;
    }
}
