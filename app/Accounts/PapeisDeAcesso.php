<?php

namespace App\Accounts;

/**
 * E15: papéis fixos que a gestão municipal atribui pela tela. Perfis
 * configuráveis ficam para depois da versão 1.0. Papéis com regras próprias
 * (nutrição PNAE, cozinha, equipe multiprofissional) seguem pelos comandos
 * da equipe técnica e aparecem na lista só para consulta.
 */
final class PapeisDeAcesso
{
    /** Papéis atribuíveis pela tela: rótulo, alcance e orientação curta. */
    public const ATRIBUIVEIS = [
        'municipal_manager' => ['Gestão municipal', 'rede', 'Secretaria de Educação: toda a rede, usuários e configurações.'],
        'school_director' => ['Direção escolar', 'escola', 'Gestão das escolas escolhidas: alunos, turmas, notas e documentos.'],
        'school_secretary' => ['Secretaria escolar', 'escola', 'Matrículas, documentos e cadastros das escolas escolhidas.'],
        'school_coordinator' => ['Coordenação pedagógica', 'escola', 'Acompanhamento pedagógico das escolas escolhidas.'],
        'teacher' => ['Professor(a)', 'escola', 'Só as turmas em que o servidor com o mesmo e-mail está atribuído.'],
        'cadunico_manager' => ['Gestão do Cadastro Único', 'rede', 'Assistência Social: encaminhamentos da primeira infância.'],
    ];

    /** Papéis que só a equipe técnica concede, mostrados para consulta. */
    public const SOMENTE_CONSULTA = [
        'pnae_nutritionist' => 'Nutrição PNAE',
        'school_kitchen' => 'Cozinha escolar',
        'psicologo' => 'Psicologia',
        'assistente_social' => 'Serviço Social',
        'pedagogo_equipe' => 'Pedagogia da equipe',
    ];

    public static function rotulo(string $papel): string
    {
        return self::ATRIBUIVEIS[$papel][0] ?? self::SOMENTE_CONSULTA[$papel] ?? $papel;
    }

    public static function porEscola(string $papel): bool
    {
        return (self::ATRIBUIVEIS[$papel][1] ?? null) === 'escola';
    }
}
