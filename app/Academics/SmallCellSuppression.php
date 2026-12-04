<?php

namespace App\Academics;

/** Divulgação de uma tabela de contagens aditivas, com hierarquias de linhas e colunas. */
final class SmallCellSuppression
{
    public const LIMITE_PUBLICACAO = 5;

    private const MAX_TENTATIVAS = 20000;

    public function countLabel(int $count): int|string
    {
        return $count > 0 && $count < self::LIMITE_PUBLICACAO ? 'menos de '.self::LIMITE_PUBLICACAO : $count;
    }

    /** Null: não foi possível comprovar uma divulgação segura neste nível de detalhe. */
    public function protect(array $rows, array $rowGroups, array $columnGroups): ?array
    {
        $values = $equations = $atoms = [];
        $rowParents = $this->parents($rowGroups);
        $columnParents = $this->parents($columnGroups);
        ksort($rows);
        foreach ($rows as $row => $counts) {
            ksort($counts);
            foreach ($counts as $column => $value) {
                $cell = $this->key($row, $column);
                $values[$cell] = $value;
                if (isset($rowGroups[$row])) {
                    $equations[] = [$cell, array_map(fn ($child) => $this->key($child, $column), $rowGroups[$row])];
                }
                if (isset($columnGroups[$column])) {
                    $equations[] = [$cell, array_map(fn ($child) => $this->key($row, $child), $columnGroups[$column])];
                }
                if ($value > 0 && ! isset($rowGroups[$row]) && ! isset($columnGroups[$column])) {
                    $members = [];
                    foreach ($this->ancestors($row, $rowParents) as $r) {
                        foreach ($this->ancestors($column, $columnParents) as $c) {
                            $members[] = $this->key($r, $c);
                        }
                    }
                    $atoms[$cell] = ['row' => $row, 'column' => $column, 'members' => $members, 'value' => $value];
                }
            }
        }
        // Falhar fechado se as partições não reconciliam (não fabricar um total).
        $sums = array_fill_keys(array_keys($values), 0);
        foreach ($atoms as $atom) {
            foreach ($atom['members'] as $cell) {
                if (! array_key_exists($cell, $sums)) {
                    return null;
                }
                $sums[$cell] += $atom['value'];
            }
        }
        if ($sums !== $values) {
            return null;
        }

        $hidden = [];
        foreach ($values as $cell => $value) {
            if ($value > 0 && $value < self::LIMITE_PUBLICACAO) {
                $hidden[$cell] = true;
            }
        }
        $this->complete($values, $equations, $hidden);
        $unsafe = $this->unproved($values, $atoms, $hidden);
        if ($unsafe !== []) {
            // Proteção adicional: retirar somas exatas incidentes nas células
            // não protegidas, inclusive totais que fixem uma faixa inteira.
            foreach ($atoms as $atom) {
                if (array_filter($atom['members'], fn ($cell) => isset($unsafe[$cell])) !== []) {
                    foreach ($atom['members'] as $cell) {
                        $hidden[$cell] = true;
                    }
                }
            }
            $this->complete($values, $equations, $hidden);
            if ($this->unproved($values, $atoms, $hidden) !== []) {
                return null;
            }
        }

        foreach ($rows as $row => &$counts) {
            foreach ($counts as $column => &$value) {
                if (isset($hidden[$this->key($row, $column)])) {
                    $value = $value < self::LIMITE_PUBLICACAO ? $this->countLabel($value) : 'Suprimido';
                }
            }
            unset($value);
        }
        unset($counts);

        return $rows;
    }

    private function key(string $row, string $column): string
    {
        return $row.'|'.$column;
    }

    private function parents(array $groups): array
    {
        $parents = [];
        foreach ($groups as $parent => $children) {
            foreach ($children as $child) {
                $parents[$child] = $parent;
            }
        }

        return $parents;
    }

    private function ancestors(string $key, array $parents): array
    {
        $path = [$key];
        while (isset($parents[$key])) {
            $key = $parents[$key];
            $path[] = $key;
        }

        return $path;
    }

    private function complete(array $values, array $equations, array &$hidden): void
    {
        do {
            $changed = false;
            foreach ($equations as [$total, $parts]) {
                $missing = (int) isset($hidden[$total]);
                $smallest = null;
                foreach ($parts as $part) {
                    if (isset($hidden[$part])) {
                        $missing++;
                    } elseif ($values[$part] > 0 && ($smallest === null || $values[$part] < $values[$smallest]
                        || ($values[$part] === $values[$smallest] && strcmp($part, $smallest) < 0))) {
                        $smallest = $part;
                    }
                }
                if ($missing === 1) {
                    // Priorizar a menor parcela positiva visível; zero nunca
                    // se oculta. Sem outra parcela, ocultar o próprio total.
                    $candidate = $smallest ?? $total;
                    if ($values[$candidate] > 0 && ! isset($hidden[$candidate])) {
                        $hidden[$candidate] = true;
                        $changed = true;
                    }
                }
            }
        } while ($changed);
    }

    /**
     * Testemunha: outra tabela de inteiros, com os mesmos valores exatos e as
     * mesmas faixas publicadas, mas com valor diferente na célula oculta.
     * Não é preciso achar todas as tabelas possíveis; sem testemunha, fechar.
     */
    private function unproved(array $values, array $atoms, array $hidden): array
    {
        $unsafe = $hidden;
        if ($unsafe === []) {
            return [];
        }
        $signatures = $matrix = [];
        foreach ($atoms as $id => $atom) {
            $this->witness([$id => 1], $atoms, $values, $hidden, $unsafe);
            $this->witness([$id => -1], $atoms, $values, $hidden, $unsafe);
            $exact = array_values(array_filter($atom['members'], fn ($cell) => ! isset($hidden[$cell])));
            sort($exact);
            $signatures[implode(';', $exact)][] = $id;
            $matrix[$atom['row']][$atom['column']] = $id;
        }
        if ($unsafe === []) {
            return [];
        }
        $attempts = 0;
        foreach ($signatures as $ids) {
            $n = count($ids);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $attempts++;
                    if ($attempts > self::MAX_TENTATIVAS) {
                        return $unsafe;
                    }
                    $this->witness([$ids[$i] => 1, $ids[$j] => -1], $atoms, $values, $hidden, $unsafe);
                    $this->witness([$ids[$i] => -1, $ids[$j] => 1], $atoms, $values, $hidden, $unsafe);
                    if ($unsafe === []) {
                        return [];
                    }
                }
            }
        }
        // Ciclos 2x2 preservam simultaneamente totais de linha e coluna.
        $lines = array_values($matrix);
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $attempts++;
                if ($attempts > self::MAX_TENTATIVAS) {
                    return $unsafe;
                }
                $common = array_keys(array_intersect_key($lines[$i], $lines[$j]));
                $m = count($common);
                for ($a = 0; $a < $m; $a++) {
                    for ($b = $a + 1; $b < $m; $b++) {
                        $attempts++;
                        if ($attempts > self::MAX_TENTATIVAS) {
                            return $unsafe;
                        }
                        $changes = [$lines[$i][$common[$a]] => 1, $lines[$i][$common[$b]] => -1,
                            $lines[$j][$common[$a]] => -1, $lines[$j][$common[$b]] => 1];
                        $this->witness($changes, $atoms, $values, $hidden, $unsafe);
                        $this->witness(array_map(fn ($delta) => -$delta, $changes), $atoms, $values, $hidden, $unsafe);
                        if ($unsafe === []) {
                            return [];
                        }
                    }
                }
            }
        }

        return $unsafe;
    }

    private function witness(array $changes, array $atoms, array $values, array $hidden, array &$unsafe): void
    {
        $delta = [];
        foreach ($changes as $id => $change) {
            foreach ($atoms[$id]['members'] as $cell) {
                $delta[$cell] = ($delta[$cell] ?? 0) + $change;
            }
        }
        foreach ($delta as $cell => $change) {
            if ($change === 0) {
                continue;
            }
            if (! isset($hidden[$cell])) {
                return;
            }
            $value = $values[$cell];
            $alternative = $value + $change;
            if ($value < self::LIMITE_PUBLICACAO ? ($alternative < 1 || $alternative >= self::LIMITE_PUBLICACAO) : $alternative < self::LIMITE_PUBLICACAO) {
                return;
            }
        }
        foreach ($delta as $cell => $change) {
            if ($change !== 0) {
                unset($unsafe[$cell]);
            }
        }
    }
}
