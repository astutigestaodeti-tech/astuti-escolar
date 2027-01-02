<?php

namespace App\Developer;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;

/**
 * Registro das atualizações feitas pelo script atualizar-desenvolvimento.sh
 * (auditoria de 02/01/2027, AU-036 a AU-038). O script grava uma linha JSON
 * por execução; aqui só entram campos conhecidos e códigos de uma lista fixa,
 * nunca texto livre vindo do servidor.
 */
final class UpdateLog
{
    public const FILE = 'app/atualizacoes.jsonl';

    private const MAX_BYTES = 262144;

    private const MAX_LINES = 500;

    /** Motivos de falha, um para cada etapa do script. */
    public const REASONS = [
        'ambiente' => 'A pasta não está configurada como desenvolvimento (APP_ENV diferente de local).',
        'alteracoes_locais' => 'Há arquivos do projeto alterados à mão na VPS, ou a pasta não está na main.',
        'download' => 'Não foi possível baixar a versão do GitHub, ou a main local divergiu.',
        'dependencias' => 'Falhou a instalação das dependências PHP ou a compilação da interface.',
        'migrations' => 'Falhou a atualização da estrutura dos bancos (migrations).',
        'permissoes' => 'Falhou a aplicação das permissões do site ou a recarga do PHP.',
        'site' => 'A tela de login não respondeu depois da atualização.',
        'desconhecido' => 'A atualização parou antes de registrar a etapa.',
    ];

    /** @return list<array{time: string, result: string, label: string, reason: ?string, previous: ?string, version: ?string}> */
    public function read(?string $path = null): array
    {
        $path ??= storage_path(self::FILE);
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path)) {
            return [];
        }
        $raw = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($raw)) {
            return [];
        }
        if (strlen($raw) > self::MAX_BYTES) {
            // Fica só com as linhas inteiras mais recentes.
            $raw = substr($raw, (int) strpos($raw, "\n", strlen($raw) - self::MAX_BYTES) + 1);
        }

        $entries = [];
        foreach (array_slice(array_filter(explode("\n", $raw)), -self::MAX_LINES) as $line) {
            $entry = $this->decode($line);
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return array_reverse($entries);
    }

    private function decode(string $line): ?array
    {
        try {
            $data = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $epoch = $data['epoch'] ?? null;
        $result = $data['resultado'] ?? null;
        if (! is_int($epoch) || $epoch <= 0 || $epoch > time() + 60 || ! in_array($result, ['ok', 'falha'], true)) {
            return null;
        }
        $code = $data['codigo'] ?? null;
        $reason = $result === 'falha' ? (self::REASONS[is_string($code) && isset(self::REASONS[$code]) ? $code : 'desconhecido']) : null;

        return [
            'time' => (new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i'),
            'result' => $result,
            'label' => $result === 'ok' ? 'Atualização concluída' : 'Atualização com falha',
            'reason' => $reason,
            'previous' => $this->sha($data['antes'] ?? null),
            'version' => $this->sha($data['versao'] ?? null),
        ];
    }

    private function sha(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{40}\z/D', $value) === 1 ? $value : null;
    }
}
