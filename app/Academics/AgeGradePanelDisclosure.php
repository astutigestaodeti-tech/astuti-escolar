<?php

namespace App\Academics;

/** Projeta apenas valores divulgáveis para a view, sem alterar os agregados de cálculo. */
final class AgeGradePanelDisclosure
{
    public function __construct(private readonly SmallCellSuppression $suppression) {}

    public function forView(array $data, bool $network): array
    {
        $data['total'] = $data['eligible'] + $data['unclassified'];
        $data['census_universe']['show_counts'] = true;
        $data['census_universe']['show_reasons'] = true;
        if ($network) {
            $data = $this->networkUniverse($data, true);
            $data['census_universe'] = $this->networkUniverse($data['census_universe'], false);
        } else {
            $data['show_counts'] = $data['show_reasons'] = true;
            foreach ($data['schools'] as &$unit) {
                $unit['show_counts'] = $unit['show_reasons'] = true;
                foreach ($unit['classes'] as &$row) {
                    $row['show_counts'] = true;
                }
                unset($row);
            }
            unset($unit);
            foreach ($data['census_universe']['schools'] as &$row) {
                $row['show_counts'] = $row['show_reasons'] = true;
            }
            unset($row);
        }
        $data['rate_label'] = $this->rate($data);
        $data['census_universe']['rate_label'] = $this->rate($data['census_universe']);

        return $data;
    }

    private function networkUniverse(array $data, bool $operational): array
    {
        $rows = ['network' => $this->counts($data)];
        $groups = [];
        foreach ($data['schools'] as $unit) {
            $schoolKey = 'school:'.$unit['school']->id;
            $rows[$schoolKey] = $this->counts($unit);
            $groups['network'][] = $schoolKey;
            if ($operational) {
                foreach ($unit['classes'] as $row) {
                    $classKey = 'class:'.$row['class']->id;
                    $rows[$classKey] = $this->counts($row);
                    $groups[$schoolKey][] = $classKey;
                }
            }
        }
        $reasonColumns = array_map(fn ($key) => 'reason:'.$key, array_keys($data['reasons']));
        $columns = ['total' => ['eligible', 'unclassified'], 'eligible' => ['distorted', 'adequate'], 'unclassified' => $reasonColumns];
        $published = $this->suppression->protect($rows, $groups, $columns);
        // Coarsen the publication, not the calculation, if the visible ranges
        // themselves would fix a hidden count or the proof is too expensive.
        if ($published === null && $operational) {
            $rows = array_filter($rows, fn ($key) => ! str_starts_with($key, 'class:'), ARRAY_FILTER_USE_KEY);
            $groups = isset($groups['network']) ? ['network' => $groups['network']] : [];
            $published = $this->suppression->protect($rows, $groups, $columns);
        }
        if ($published === null) {
            $rows = ['network' => $rows['network']];
            $published = $this->suppression->protect($rows, [], $columns);
        }
        if ($published === null) {
            $rows['network'] = array_diff_key($rows['network'], array_flip($reasonColumns));
            unset($columns['unclassified']);
            $published = $this->suppression->protect($rows, [], $columns);
        }
        // Último recurso: somente o total, sem expor quantas células são não zero.
        $published ??= ['network' => ['total' => $this->suppression->countLabel($data['total'])]];
        $data = $this->apply($data, $published['network']);
        foreach ($data['schools'] as &$unit) {
            $unit = $this->apply($unit, $published['school:'.$unit['school']->id] ?? []);
            if ($operational) {
                foreach ($unit['classes'] as &$row) {
                    $row = $this->apply($row, $published['class:'.$row['class']->id] ?? []);
                    $row['names'] = [];
                    $row['suggested'] = false;
                }
                unset($row);
            }
        }
        unset($unit);

        return $data;
    }

    private function counts(array $row): array
    {
        $counts = ['total' => $row['eligible'] + $row['unclassified'], 'eligible' => $row['eligible'],
            'distorted' => $row['distorted'], 'adequate' => $row['eligible'] - $row['distorted'], 'unclassified' => $row['unclassified']];
        foreach ($row['reasons'] as $key => $count) {
            $counts['reason:'.$key] = $count;
        }

        return $counts;
    }

    private function apply(array $row, array $published): array
    {
        $row['show_counts'] = array_key_exists('eligible', $published);
        $row['show_reasons'] = $row['show_counts'] && array_key_exists('reason:'.array_key_first($row['reasons']), $published);
        foreach (['total', 'eligible', 'distorted', 'unclassified'] as $key) {
            $row[$key] = $published[$key] ?? null;
        }
        foreach ($row['reasons'] as $key => $count) {
            $row['reasons'][$key] = $published['reason:'.$key] ?? null;
        }

        return $row;
    }

    private function rate(array $row): string
    {
        if (! is_int($row['eligible']) || ! is_int($row['distorted'])) {
            return 'Percentual suprimido';
        }

        return $row['eligible'] > 0 ? number_format(100 * $row['distorted'] / $row['eligible'], 1, ',', '.').'%' : 'Sem base';
    }
}
