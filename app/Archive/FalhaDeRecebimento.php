<?php

namespace App\Archive;

use RuntimeException;

/** Não inclui exceção anterior, nome, caminho ou valores técnicos. */
final class FalhaDeRecebimento extends RuntimeException
{
    public const MENSAGENS = [
        'vazio' => 'O arquivo está vazio.',
        'grande_demais' => 'O arquivo ultrapassa o limite de envio.',
        'formato_nao_permitido' => 'Envie um PDF, JPEG ou PNG.',
        'assinatura_incoerente' => 'O conteúdo do arquivo não corresponde a um formato aceito.',
        'pdf_cifrado' => 'PDF protegido por criptografia não é aceito.',
        'conteudo_ativo' => 'O PDF contém recursos ativos não permitidos.',
        'paginas_demais' => 'O PDF ultrapassa 50 páginas.',
        'imagem_grande_demais' => 'A imagem ultrapassa 40 megapixels.',
        'arquivo_truncado' => 'O arquivo está incompleto. Selecione novamente.',
        'ilegivel' => 'Não foi possível validar o arquivo.',
        'um_arquivo' => 'Selecione exatamente um arquivo.',
        'origem_invalida' => 'Selecione a origem do documento.',
        'armazenamento' => 'Não foi possível concluir o armazenamento privado. Procure a gestão responsável.',
        'integridade' => 'Não foi possível confirmar a integridade do arquivo recebido.',
        'registro' => 'Não foi possível confirmar o registro. Procure a gestão responsável.',
    ];

    public function __construct(public readonly string $codigo)
    {
        parent::__construct(self::MENSAGENS[$codigo] ?? self::MENSAGENS['registro']);
    }
}
