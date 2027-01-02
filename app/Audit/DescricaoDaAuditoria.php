<?php

namespace App\Audit;

use Illuminate\Support\Str;

/**
 * E16: diz em palavras o que cada registro da auditoria significa. O código
 * da ação continua guardado como está; aqui só se traduz para a tela e a
 * exportação. Ação sem tradução aparece com o módulo e o código.
 */
final class DescricaoDaAuditoria
{
    /** Frases próprias, quando o código pede mais que módulo e verbo. */
    private const FRASES = [
        'auth.login' => 'Entrou no sistema',
        'auth.logout' => 'Saiu do sistema',
        'auth.login_dev_password_only' => 'Entrou só com a senha (acesso técnico de desenvolvimento)',
        'auth.two_factor_started' => 'Começou a ativar o segundo fator',
        'auth.two_factor_enabled' => 'Ativou o segundo fator',
        'auth.two_factor_disabled' => 'Desativou o segundo fator',
        'auth.two_factor_verified' => 'Confirmou o código do segundo fator',
        'auth.two_factor_failed' => 'Errou o código do segundo fator',
        'auth.two_factor_locked' => 'Segundo fator bloqueado por tentativas erradas',
        'auth.two_factor_recovery_codes_regenerated' => 'Gerou novos códigos de recuperação',
        'accounts.viewed' => 'Abriu Usuários e permissões',
        'accounts.user.created' => 'Criou uma conta',
        'accounts.user.renamed' => 'Trocou o nome de uma conta',
        'accounts.membership.changed' => 'Mudou papel ou escolas de uma conta',
        'accounts.access_link.created' => 'Gerou link de acesso de uma conta',
        'accounts.access_link.used' => 'Criou a senha pelo link de acesso',
        'audit.viewed' => 'Consultou a auditoria',
        'audit.exported' => 'Exportou a auditoria',
        'created' => 'Criou um registro',
        'updated' => 'Alterou um registro',
        'deleted' => 'Apagou um registro',
        'student.viewed' => 'Abriu a ficha do aluno',
        'network.panel.viewed' => 'Abriu o painel da rede',
        'academic.period.closed' => 'Fechou um bimestre',
        'academic.year.closed' => 'Fechou o ano letivo da turma',
        'academic.year.reopened' => 'Reabriu o ano letivo da turma',
        'academic.report_card.published' => 'Publicou boletim',
        'academic.report_card.batch_printed' => 'Imprimiu boletins em lote',
        'waitlist.enrolled' => 'Matriculou pedido da lista de espera',
        'student_exit.recorded' => 'Registrou saída de aluno',
        'student_exit.cancelled' => 'Cancelou saída de aluno',
        'municipality.provision.completed' => 'Preparou o banco da Prefeitura',
    ];

    private const MODULOS = [
        'auth' => 'Acesso', 'accounts' => 'Usuários e permissões', 'audit' => 'Auditoria', 'academic' => 'Avaliação',
        'active_search' => 'Busca ativa', 'archive' => 'Acervo digital', 'attendance_mark' => 'Frequência',
        'attendance_session' => 'Chamada', 'attendance_operation' => 'Chamada', 'attendance_alert' => 'Alerta de faltas',
        'absence_justification' => 'Justificativa de falta', 'census' => 'Censo', 'educacenso_export' => 'Educacenso',
        'educacenso_return' => 'Educacenso', 'class_teacher_assignment_census' => 'Censo do professor', 'enrollment' => 'Matrícula',
        'equity' => 'Equidade e VAAR', 'fundeb' => 'Fundeb', 'health_alert' => 'Saúde', 'institution' => 'Dados da Prefeitura',
        'integral' => 'Tempo integral', 'lesson_confirmation' => 'Aula dada', 'literacy' => 'Alfabetização', 'meals' => 'Alimentação escolar',
        'school_meals' => 'Alimentação escolar', 'multiprofessional' => 'Equipe multiprofissional', 'municipality' => 'Prefeitura',
        'network' => 'Painel da rede', 'pedagogical' => 'Pedagógico', 'photo' => 'Foto do aluno', 'pickup_restriction' => 'Restrição de retirada',
        'presenca' => 'Programa Presença', 'presence_registration' => 'Programa Presença', 'primeira-infancia' => 'Primeira infância',
        'reports' => 'Relatórios', 'school_transcript' => 'Histórico escolar', 'school_year' => 'Ano letivo', 'secretariat' => 'Relatório mensal',
        'special_education' => 'Educação especial', 'staff_manager_census' => 'Censo do gestor', 'student' => 'Aluno', 'student_exit' => 'Saída de aluno',
        'student_import' => 'Importação de alunos', 'tce' => 'TCE', 'teacher_device' => 'Aparelho do professor', 'transport' => 'Transporte',
        'transport_census' => 'Transporte', 'transport_import' => 'Transporte', 'waitlist' => 'Lista de espera', 'demo' => 'Demonstração',
        'developer' => 'Console técnico',
    ];

    private const VERBOS = [
        'viewed' => 'consultou', 'created' => 'criou', 'updated' => 'alterou', 'saved' => 'salvou', 'removed' => 'retirou',
        'deleted' => 'apagou', 'archived' => 'arquivou', 'closed' => 'fechou', 'reopened' => 'reabriu', 'published' => 'publicou',
        'printed' => 'imprimiu', 'batch_printed' => 'imprimiu em lote', 'generated' => 'gerou', 'imported' => 'importou',
        'completed' => 'concluiu', 'failed' => 'falhou', 'changed' => 'mudou', 'revoked' => 'revogou', 'issued' => 'emitiu',
        'recorded' => 'registrou', 'received' => 'recebeu', 'confirmed' => 'confirmou', 'cancelled' => 'cancelou', 'marked' => 'marcou',
        'unmarked' => 'desmarcou', 'remarked' => 'remarcou', 'enabled' => 'ativou', 'linked' => 'vinculou', 'opened' => 'abriu',
        'referred' => 'encaminhou', 'corrected' => 'corrigiu', 'copied' => 'copiou', 'versioned' => 'criou nova versão',
        'frozen' => 'congelou', 'authored' => 'escreveu', 'reviewed' => 'revisou', 'renamed' => 'renomeou', 'used' => 'usou',
        'detected' => 'detectou', 'verified' => 'conferiu', 'cleared' => 'limpou', 'batch' => 'processou em lote',
        'justification_changed' => 'mudou a justificativa', 'attempt_recorded' => 'registrou tentativa',
    ];

    private const OBJETOS = [
        'status' => 'situação', 'case' => 'caso', 'staff' => 'quadro de servidores', 'menu' => 'cardápio', 'list' => 'lista',
        'publication' => 'publicação', 'reports' => 'relatórios', 'identity_search' => 'busca de cadastro', 'settings' => 'configuração',
        'period' => 'bimestre', 'component' => 'componente', 'curriculum_matrix' => 'matriz curricular', 'descriptive' => 'parecer',
        'external_assessment' => 'avaliação externa', 'final_result' => 'resultado final', 'grade_parameters' => 'parâmetros de nota',
        'launch_window' => 'janela de lançamento', 'weekly_lesson_schedule' => 'grade semanal', 'report_card' => 'boletim',
        'assessment_policy' => 'política de avaliação', 'assessment' => 'avaliação', 'year' => 'ano', 'contact' => 'contato',
        'referral' => 'encaminhamento', 'indicators' => 'indicadores', 'parameters' => 'parâmetros', 'council_list' => 'lista do conselho',
        'original' => 'original', 'version' => 'versão', 'metadata' => 'dados do documento', 'duplicate' => 'duplicidade',
        'integrity' => 'integridade', 'receive' => 'recebimento', 'policy' => 'política', 'renewal' => 'rematrícula',
        'inep_stage' => 'etapa Inep', 'request' => 'pedido', 'queue' => 'fila', 'membership' => 'vínculo', 'council' => 'conselho',
        'minutes' => 'ata', 'student' => 'aluno', 'candidate' => 'pessoa autorizada', 'candidates' => 'pessoas autorizadas',
        'prior' => 'ano anterior', 'routes' => 'rotas', 'provision' => 'preparação', 'crest' => 'brasão', 'profile' => 'cadastro',
        'cycle' => 'ciclo', 'evidence' => 'comprovante', 'panel' => 'painel', 'jornada' => 'jornada', 'expense' => 'despesa',
        'serving' => 'servimento', 'allergies' => 'alergias', 'names' => 'nomes', 'kitchen' => 'cozinha', 'counts' => 'contagens',
        'orientations' => 'orientações', 'school_actions' => 'ações da escola', 'monthly_report' => 'relatório mensal',
        'registration_print' => 'ficha impressa', 'movements' => 'movimentação', 'vacancies' => 'mapa de vagas', 'lista' => 'lista',
        'school_address' => 'endereço da escola', 'access_link' => 'link de acesso', 'user' => 'conta', 'planned_created' => 'ano planejado',
        'class_exemption' => 'dispensa da turma', 'vaar' => 'VAAR', 'names.viewed' => 'nomes',
    ];

    public static function frase(string $acao): string
    {
        if (isset(self::FRASES[$acao])) {
            return self::FRASES[$acao];
        }
        $partes = explode('.', $acao);
        $modulo = self::MODULOS[$partes[0]] ?? Str::headline($partes[0]);
        $ultima = end($partes);
        $verbo = self::VERBOS[$ultima] ?? null;
        $objeto = count($partes) > 2 ? (self::OBJETOS[$partes[count($partes) - 2]] ?? null) : null;
        if ($verbo === null) {
            return $modulo.': '.str_replace('_', ' ', implode(' ', array_slice($partes, 1)));
        }

        return Str::ucfirst($verbo).($objeto ? ' ('.$objeto.')' : '').' em '.$modulo;
    }

    public static function modulo(string $acao): string
    {
        return self::MODULOS[explode('.', $acao)[0]] ?? (isset(self::FRASES[$acao]) && ! str_contains($acao, '.') ? 'Cadastros' : Str::headline(explode('.', $acao)[0]));
    }

    /** @return array<string, string> prefixo => nome do módulo, para o filtro */
    public static function modulos(): array
    {
        $lista = self::MODULOS;
        asort($lista);

        return $lista;
    }

    public static function tipo(?string $classe): ?string
    {
        return $classe === null ? null : Str::headline(class_basename($classe));
    }
}
