<?php

namespace App\EducacaoEspecial;

/** Mesma validação lexical do S06; não substitui revisão humana. */
final class TextoPedagogico
{
    public static function motivo(mixed $value, int $max = 500): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) < 3 || mb_strlen($value) > $max
            || preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{Cc}|\p{Zl}|\p{Zp}/u', $value) !== 0) {
            return 'texto_pedagogico_invalido';
        }
        if (preg_match('/\b(?:cid|icd|diagn[oó]stic[oa]s?|laudos?|medica[mç][\p{L}]*|medicamentos?|rem[eé]dios?|prescri[çc][aã]o|receitu[aá]rios?|cl[ií]nic[oa]s?|patologias?|doen[çc]as?|autismo|autista|tea|tdah|transtornos?|terapias?|psiqui[aá]tric[oa]s?)\b|\b[0-9]+(?:[.,][0-9]+)?\s*(?:mg|mcg|ml|µg)\b/iu', $value) !== 0
            || preg_match('/\b[A-Z][0-9]{2}(?:[.,][0-9A-Z]{1,4})?\b/u', $value) !== 0) {
            return 'conteudo_clinico_nao_permitido';
        }

        return null;
    }
}
