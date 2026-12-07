<?php

namespace App\Archive;

use InvalidArgumentException;

final readonly class ResultadoValidacaoOriginal
{
    public const MOTIVOS = ['vazio', 'grande_demais', 'formato_nao_permitido', 'assinatura_incoerente', 'pdf_cifrado', 'conteudo_ativo', 'paginas_demais', 'imagem_grande_demais', 'arquivo_truncado', 'ilegivel'];

    public bool $aceito;

    public function __construct(
        public ?string $motivo,
        public ?string $mime,
        public ?int $tamanhoBytes,
        public ?string $sha256,
    ) {
        if ($motivo !== null && ! in_array($motivo, self::MOTIVOS, true)) {
            throw new InvalidArgumentException('Motivo de validação desconhecido.');
        }
        $this->aceito = $motivo === null;
    }
}
