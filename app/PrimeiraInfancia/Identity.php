<?php

namespace App\PrimeiraInfancia;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class Identity
{
    public static function name(string $name): string
    {
        $name = Str::lower(Str::ascii($name, 'pt'));
        $words = preg_split('/[^a-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_diff($words, ['de', 'da', 'do', 'dos', 'das']));
    }

    public static function validNis(string $nis): bool
    {
        if (preg_match('/\A[0-9]{11}\z/', $nis) !== 1 || count(array_unique(str_split($nis))) === 1) {
            return false;
        }

        $sum = 0;
        foreach ([3, 2, 9, 8, 7, 6, 5, 4, 3, 2] as $i => $weight) {
            $sum += (int) $nis[$i] * $weight;
        }
        $digit = 11 - $sum % 11;

        return (int) $nis[10] === ($digit >= 10 ? 0 : $digit);
    }

    public static function nisHmac(string $municipalityId, string $nis): string
    {
        if (! self::validNis($nis)) {
            throw new InvalidArgumentException('NIS inválido.');
        }

        return self::fingerprint($municipalityId, 'nis:v1', $nis);
    }

    public static function fingerprint(string $municipalityId, string $domain, string $value): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }
        if (! is_string($key) || strlen($key) < 32) {
            throw new InvalidArgumentException('Chave de proteção não configurada.');
        }

        return hash_hmac('sha256', $value, hash_hmac('sha256', 'astuti|'.$municipalityId.'|'.$domain, $key, true));
    }

    /** Jaro-Winkler sobre nomes já normalizados em ASCII. */
    public static function similarity(string $left, string $right): float
    {
        if ($left === '' || $right === '') {
            return 0.0;
        }
        if ($left === $right) {
            return 1.0;
        }

        $a = strlen($left);
        $b = strlen($right);
        $distance = max(0, intdiv(max($a, $b), 2) - 1);
        $used = array_fill(0, $b, false);
        $first = $second = [];
        for ($i = 0; $i < $a; $i++) {
            for ($j = max(0, $i - $distance); $j <= min($b - 1, $i + $distance); $j++) {
                if (! $used[$j] && $left[$i] === $right[$j]) {
                    $used[$j] = true;
                    $first[] = $left[$i];
                    break;
                }
            }
        }
        foreach ($used as $j => $match) {
            if ($match) {
                $second[] = $right[$j];
            }
        }
        $m = count($first);
        if ($m === 0) {
            return 0.0;
        }
        $transposed = 0;
        foreach ($first as $i => $letter) {
            $transposed += (int) ($letter !== $second[$i]);
        }
        $jaro = ($m / $a + $m / $b + ($m - $transposed / 2) / $m) / 3;
        $prefix = 0;
        while ($prefix < min(4, $a, $b) && $left[$prefix] === $right[$prefix]) {
            $prefix++;
        }

        return $jaro > 0.7 ? $jaro + 0.1 * $prefix * (1 - $jaro) : $jaro;
    }
}
