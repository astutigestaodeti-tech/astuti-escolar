<?php

namespace App\Import\IEducar;

/** Leitura estrutural, sem persistência, sem resolução de identidade e sem acesso externo. */
class IEducarCsvReader
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_ROWS = 10000;

    public const MAX_COLUMNS = 64;

    public const MAX_CELL_BYTES = 4096;

    /**
     * @return array{kind: string, encoding: string, delimiter: string, sha256: string, columns: list<string>, rows: list<array{line: int, fields: array<string, string>}>}
     */
    public function read(string $path, string $kind): array
    {
        $allowed = IEducarCsvContract::fields($kind);
        if (! is_file($path) || str_contains($path, '://')) {
            throw new IEducarCsvException('Não foi possível ler o arquivo CSV local.');
        }

        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($raw === false) {
            throw new IEducarCsvException('Não foi possível ler o arquivo CSV local.');
        }
        if (strlen($raw) > self::MAX_BYTES) {
            throw new IEducarCsvException('O arquivo CSV excede o limite de tamanho.');
        }

        $sha = hash('sha256', $raw);
        [$content, $encoding] = $this->decode($raw);
        $lines = preg_split('/\r\n|\n|\r/', $content, self::MAX_ROWS + 3);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (count($lines) > self::MAX_ROWS + 1) {
            throw new IEducarCsvException('O arquivo CSV excede o limite de linhas.');
        }
        if ($lines === [] || trim($lines[0]) === '') {
            throw new IEducarCsvException('O cabeçalho obrigatório está ausente.');
        }

        [$delimiter, $header] = $this->header($lines[0]);
        $columns = $this->columns($header, $allowed, IEducarCsvContract::required($kind));
        $rows = [];
        foreach ($lines as $index => $line) {
            if ($index === 0 || trim($line) === '') {
                continue;
            }

            $number = $index + 1;
            $cells = $this->parse($line, $delimiter, $number);
            if (count($cells) !== count($columns)) {
                throw new IEducarCsvException('Quantidade de colunas divergente na linha '.$number.'.');
            }
            $rows[] = ['line' => $number, 'fields' => array_combine($columns, $cells)];
        }
        if ($rows === []) {
            throw new IEducarCsvException('O arquivo CSV não contém registros.');
        }

        return [
            'kind' => $kind,
            'encoding' => $encoding,
            'delimiter' => $delimiter,
            'sha256' => $sha,
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /** @return array{string, string} */
    private function decode(string $raw): array
    {
        $bom = str_starts_with($raw, "\xEF\xBB\xBF");
        $content = $bom ? substr($raw, 3) : $raw;
        $encoding = 'UTF-8';

        if (preg_match('//u', $content) !== 1) {
            if ($bom || preg_match('/[\x81\x8D\x8F\x90\x9D]/', $content) === 1) {
                throw new IEducarCsvException('Codificação inválida. Use UTF-8 ou Windows-1252.');
            }
            $converted = iconv('Windows-1252', 'UTF-8', $content);
            if ($converted === false) {
                throw new IEducarCsvException('Codificação inválida. Use UTF-8 ou Windows-1252.');
            }
            $content = $converted;
            $encoding = 'Windows-1252';
        }

        if (preg_match('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}\x{FEFF}]/u', $content) === 1) {
            throw new IEducarCsvException('O arquivo contém caracteres de controle ou marca de codificação indevida.');
        }

        return [$content, $encoding];
    }

    /** @return array{string, list<string>} */
    private function header(string $line): array
    {
        $candidates = [];
        foreach ([',', ';'] as $delimiter) {
            try {
                $cells = $this->parse($line, $delimiter, 1);
                if (count($cells) > 1) {
                    $candidates[$delimiter] = $cells;
                }
            } catch (IEducarCsvException) {
                // O outro separador pode interpretar corretamente as aspas.
            }
        }
        if (count($candidates) !== 1) {
            throw new IEducarCsvException('Cabeçalho inválido ou separador ausente/ambíguo.');
        }

        $delimiter = array_key_first($candidates);

        return [$delimiter, $candidates[$delimiter]];
    }

    /** @return list<string> */
    private function columns(array $header, array $allowed, array $required): array
    {
        $aliases = [];
        foreach ($allowed as $key => $label) {
            $aliases[$key] = $key;
            $aliases[$label] = $key;
        }

        $columns = [];
        foreach ($header as $cell) {
            $key = $aliases[trim($cell)] ?? null;
            if ($key === null) {
                // Nunca repetir um cabeçalho ou valor recebido na exceção.
                throw new IEducarCsvException('Cabeçalho contém coluna proibida ou não autorizada.');
            }
            if (in_array($key, $columns, true)) {
                throw new IEducarCsvException('Cabeçalho contém coluna duplicada.');
            }
            $columns[] = $key;
        }
        if (array_diff($required, $columns) !== []) {
            throw new IEducarCsvException('Cabeçalho não contém todas as colunas obrigatórias.');
        }

        return $columns;
    }

    /** @return list<string> */
    private function parse(string $line, string $delimiter, int $number): array
    {
        $cells = [];
        $length = strlen($line);
        $offset = 0;

        do {
            $value = '';
            if ($offset < $length && $line[$offset] === '"') {
                $offset++;
                $closed = false;
                while ($offset < $length) {
                    $char = $line[$offset++];
                    if ($char !== '"') {
                        $value .= $char;

                        continue;
                    }
                    if ($offset < $length && $line[$offset] === '"') {
                        $value .= '"';
                        $offset++;

                        continue;
                    }
                    $closed = true;
                    break;
                }
                if (! $closed || ($offset < $length && $line[$offset] !== $delimiter)) {
                    throw new IEducarCsvException('Aspas inválidas na linha '.$number.'.');
                }
            } else {
                $end = strpos($line, $delimiter, $offset);
                $end = $end === false ? $length : $end;
                $value = substr($line, $offset, $end - $offset);
                if (str_contains($value, '"')) {
                    throw new IEducarCsvException('Aspas inválidas na linha '.$number.'.');
                }
                $offset = $end;
            }

            if (strlen($value) > self::MAX_CELL_BYTES) {
                throw new IEducarCsvException('Campo acima do limite na linha '.$number.'.');
            }
            $cells[] = $value;
            if (count($cells) > self::MAX_COLUMNS) {
                throw new IEducarCsvException('Colunas em excesso na linha '.$number.'.');
            }
            if ($offset === $length) {
                break;
            }
            $offset++;
        } while ($offset <= $length);

        return $cells;
    }
}
