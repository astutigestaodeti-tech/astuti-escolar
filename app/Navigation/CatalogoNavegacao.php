<?php

namespace App\Navigation;

use App\Academics\LessonReconciliationAccess;
use App\Academics\PedagogicalAccess;
use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CardapioVersionadoService;
use App\AlimentacaoEscolar\CozinhaAccess;
use App\Attendance\AttendanceCommunication;
use App\Attendance\AttendanceConferenceAccess;
use App\Auth\SchoolAccess;
use App\Developer\AgentAccess;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Multiprofessional\TeamAccess;
use App\PrimeiraInfancia\Access;
use App\Security\SegundoFator;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Catálogo de funções, não concessão de autorização. A rota continua soberana. */
final class CatalogoNavegacao
{
    // Grupo, rota, título, contexto, condição, sinônimos e contador opcional.
    public const ITENS = [
        ['Início', 'network.panel.index', 'Painel da rede', 'ambos', 'rede', 'inicio visão geral painel'],
        ['Escolas', 'schools.index', 'Escolas', 'ambos', 'escolas', 'unidades escolher escola trocar'],
        ['Secretaria da rede', 'academic.school-years.index', 'Anos letivos', 'rede', 'rede', 'ano calendário exercício ano letivo bimestre janelas lançamento prazo', 'janelas'],
        ['Secretaria da rede', 'waitlist.index', 'Lista de espera', 'ambos', 'espera', 'creche fila vagas'],
        ['Programas e obrigações', 'primeira-infancia.index', 'Primeira infância', 'rede', 'pi', 'cadúnico assistência social creche pré-escola encaminhamento'],
        ['Secretaria da rede', 'secretariat.monthly.index', 'Relatório mensal', 'rede', 'rede', 'secretaria relatório'],
        ['Secretaria da rede', 'reports.vacancies', 'Mapa de vagas', 'rede', 'rede', 'vagas turmas lotadas capacidade lista de espera convocar'],
        ['Secretaria da rede', 'movements.network', 'Movimentação de alunos da rede', 'rede', 'rede', 'transferência abandono entrada saída conclusão fechamento do mês'],
        ['Secretaria da rede', 'staff.allocation.network', 'Quadro de servidores e lotação', 'rede', 'rede', 'professores lotação turmas sem professor recursos humanos vínculo'],
        ['Secretaria da rede', 'institution.edit', 'Dados da Prefeitura', 'rede', 'rede', 'cadastro município timbre'],
        ['Secretaria da rede', 'transcripts.standard-notes.index', 'Observações padrão do histórico', 'rede', 'rede', 'histórico escolar texto padrão observação emissão'],
        ['Secretaria da rede', 'audit.index', 'Consulta da auditoria', 'rede', 'rede', 'log registro operações quem fez histórico de alterações rastro'],
        ['Secretaria da rede', 'accounts.index', 'Usuários e permissões', 'ambos', 'contas', 'contas acesso papéis perfis senha login professor diretor secretária'],
        ['Secretaria da rede', 'students.merges.index', 'Unificação de alunos', 'rede', 'rede', 'duplicidade cadastros repetidos desfazer unificação'],
        ['Secretaria da rede', 'enrollments.diagnostics.network', 'Diagnóstico de matrículas da rede', 'rede', 'rede', 'distorção idade série'],
        ['Pedagógico', 'pedagogical.network', 'Gestão pedagógica', 'rede', 'rede', 'indicadores pedagógicos'],
        ['Pedagógico', 'literacy.network', 'Alfabetização', 'rede', 'rede', 'leitura escrita'],
        ['Pedagógico', 'literacy.indicators', 'Indicadores de alfabetização', 'rede', 'rede', 'sondagem leitura'],
        ['Pedagógico', 'literacy.rubrics.index', 'Rubricas de alfabetização', 'rede', 'rubrica', 'níveis avaliação'],
        ['Pedagógico', 'academic.periods.choose', 'Períodos avaliativos', 'rede', 'rede', 'bimestre trimestre semestre fechamento nota'],
        ['Pedagógico', 'academic.assessment-policy.choose', 'Política de avaliação', 'rede', 'rede', 'média nota mínima parecer conceito pesos'],
        ['Pedagógico', 'academic.curriculum-matrix.choose', 'Matriz curricular', 'rede', 'rede', 'grade curricular disciplinas carga horária'],
        ['Pedagógico', 'academic.components.index', 'Componentes curriculares', 'rede', 'rede', 'disciplinas grade curricular'],
        ['Pedagógico', 'diary.management.index', 'Diário offline', 'ambos', 'diarioGestao', 'aparelhos sincronização'],
        ['Pedagógico', 'diary.home', 'Astuti Diário', 'ambos', 'professor', 'chamada frequência aula notas'],
        ['Pedagógico', 'diary.devices.index', 'Meus aparelhos', 'ambos', 'professor', 'diário dispositivo'],
        ['Pedagógico', 'attendance-conference.network', 'Conferência de chamadas', 'rede', 'rede', 'frequência'],
        ['Pedagógico', 'attendance-conference.consolidated', 'Frequência consolidada', 'rede', 'rede', 'faltas'],
        ['Pedagógico', 'justifications.network', 'Justificativas de faltas', 'rede', 'rede', 'ausência'],
        ['Programas e obrigações', 'census.readiness.index', 'Conferência do Censo', 'rede', 'rede', 'educacenso inep'],
        ['Programas e obrigações', 'census.export.create', 'Gerar arquivo Educacenso', 'ambos', 'exportarRede', 'exportar censo'],
        ['Programas e obrigações', 'census.return.create', 'Retorno do Educacenso', 'rede', 'rede', 'importar retorno inep'],
        ['Programas e obrigações', 'presence.network', 'Sistema Presença', 'rede', 'rede', 'bolsa família'],
        ['Programas e obrigações', 'presence.conference', 'Conferência do Presença', 'ambos', 'presencaConferencia', 'bolsa família digitação'],
        ['Programas e obrigações', 'presence.report', 'Relatório por período do Sistema Presença', 'rede', 'rede', 'bolsa família frequência assistência social'],
        ['Programas e obrigações', 'equity.vaar.index', 'Equidade e VAAR', 'rede', 'rede', 'fundeb financiamento'],
        ['Programas e obrigações', 'integral.index', 'Tempo integral', 'rede', 'rede', 'jornada'],
        ['Programas e obrigações', 'integral.jornada', 'Jornada comprovada da rede', 'rede', 'rede', 'tempo integral horários'],
        ['Programas e obrigações', 'active-search.network', 'Busca ativa', 'rede', 'rede', 'evasão faltas episódios', 'episodios'],
        ['Programas e obrigações', 'active-search.indicators', 'Indicadores de busca ativa', 'rede', 'rede', 'evasão'],
        ['Programas e obrigações', 'special-education.indicators', 'Educação especial e AEE', 'rede', 'rede', 'inclusão indicadores', 'aee'],
        ['Programas e obrigações', 'meals.menu', 'Alimentação escolar', 'rede', 'rede', 'merenda cardápio'],
        ['Programas e obrigações', 'meals.report', 'Relatório de alimentação', 'rede', 'rede', 'porções'],
        ['Programas e obrigações', 'meals.indicators', 'Indicadores de alimentação', 'rede', 'rede', 'pnae'],
        ['Programas e obrigações', 'meals.nutritionists.index', 'Designação de nutricionistas', 'rede', 'designar', 'rt qt pnae'],
        ['Programas e obrigações', 'team.indicators', 'Equipe multiprofissional', 'rede', 'rede', 'psicologia assistência social'],
        ['Programas e obrigações', 'tce.indicators', 'Indicadores TCE-SP', 'rede', 'rede', 'tribunal contas'],
        ['Equipe multiprofissional', 'team.index', 'Equipe multiprofissional', 'ambos', 'equipe', 'atendimentos encaminhamentos'],
        ['Alimentação escolar', 'meals.nutritionist.index', 'Área da nutricionista', 'ambos', 'nutri', 'pnae rt qt'],
        ['Alimentação escolar', 'meals.confirmation.index', 'Confirmação técnica', 'ambos', 'tecnica', 'orientações alimentares a confirmar', 'orientacoes'],
        ['Alimentação escolar', 'meals.versioned.index', 'Cardápio versionado', 'ambos', 'tecnica', 'fichas técnicas preparações'],
        ['Alimentação escolar', 'meals.versioned.week', 'Cardápio da semana', 'ambos', 'tecnicaOuRede', 'mural refeições'],
        ['Alimentação escolar', 'meals.catalog.index', 'Catálogo de orientações', 'ambos', 'rt', 'restrições catálogo'],
        ['Alimentação escolar', 'meals.execution.index', 'Execução das refeições - rede', 'ambos', 'tecnica', 'porções produção refeições', 'refeicoes'],
        ['Alimentação escolar', 'meals.operational.units', 'Unidades da cozinha escolar', 'ambos', 'cozinha', 'escolher escola trocar unidade'],
        // AU-036: o console técnico não entra no menu dos clientes; abre pela busca e pela versão no rodapé.
        ['Console técnico', 'developer.agent.index', 'Agente', 'rede', 'agente', 'console técnico versão atualização implantação', null, true],
        ['Visão e pendências', 'schools.show', 'Visão da escola', 'escola', 'ver', 'painel unidade'],
        ['Visão e pendências', 'school.pendencies.index', 'Pendências', 'escola', 'gerir', 'cadastro incompleto'],
        ['Alunos e matrículas', 'school.students.index', 'Alunos', 'escola', 'ver', 'ficha estudante consultar aluno declaração histórico'],
        // AU-026 e AU-027: os documentos escolares mais procurados com nome próprio na pesquisa.
        ['Alunos e matrículas', 'school.students.index', 'Histórico escolar (escolher aluno)', 'escola', 'ver', 'histórico escolar documento anos anteriores transcrição', null, true],
        ['Alunos e matrículas', 'school.movements.index', 'Movimentação de alunos', 'escola', 'gerir', 'transferência abandono entrada saída conclusão fechamento do mês'],
        ['Alunos e matrículas', 'school.students.create', 'Novo aluno', 'escola', 'gerir', 'cadastro matrícula'],
        ['Alunos e matrículas', 'school.certificates.index', 'Certificados de conclusão', 'escola', 'gerir', 'certificado diploma conclusão declaração etapa'],
        ['Alunos e matrículas', 'school.eja-completion.index', 'Conclusão da EJA', 'escola', 'eja_conclusao', 'educação de jovens e adultos integralização segundo segmento anos finais decisão carga horária'],
        ['Alunos e matrículas', 'school.enrollments.blank', 'Ficha de matrícula em branco', 'escola', 'gerir', 'ficha em branco formulário de matrícula'],
        ['Alunos e matrículas', 'school.enrollments.index', 'Matrículas', 'escola', 'ver', 'transferência transferências encerrar remanejar'],
        ['Alunos e matrículas', 'school.enrollments.ingress.index', 'Ingresso de aluno existente', 'escola', 'gerir', 'matricular'],
        ['Alunos e matrículas', 'school.enrollments.corrections.index', 'Correções administrativas', 'escola', 'excluir', 'matrícula arquivada'],
        ['Alunos e matrículas', 'school.enrollments.diagnostics', 'Diagnóstico de matrículas', 'escola', 'diagnostico', 'distorção idade série'],
        ['Alunos e matrículas', 'school.exits.index', 'Saída de alunos', 'escola', 'ver', 'retirada autorização'],
        ['Alunos e matrículas', 'school.imports.students.index', 'Importar alunos', 'escola', 'gerir', 'planilha importação'],
        ['Turmas e diário', 'school.opinions.index', 'Pareceres por turma', 'escola', 'pareceres', 'parecer relatório descritivo avaliação descritiva educação infantil prazo janela lançamento', 'janelas'],
        ['Turmas e diário', 'school.classes.index', 'Turmas', 'escola', 'ver', 'chamada diário notas boletim conselho grade semanal aulas ministradas frequência mensal'],
        ['Turmas e diário', 'school.classes.index', 'Boletim escolar (escolher turma)', 'escola', 'ver', 'boletim escolar notas bimestre publicação impressão', null, true],
        ['Turmas e diário', 'school.classes.create', 'Nova turma', 'escola', 'gerir', 'cadastro'],
        ['Turmas e diário', 'school.calendar.index', 'Calendário', 'escola', 'ver', 'dias letivos feriados'],
        ['Turmas e diário', 'school.absences.index', 'Alertas de faltas', 'escola', 'gerir', 'frequência ausência'],
        ['Turmas e diário', 'school.attendance-conference.index', 'Conferência de chamadas', 'escola', 'chamadas', 'frequência'],
        ['Turmas e diário', 'school.attendance-conference.consolidated', 'Frequência consolidada', 'escola', 'chamadas', 'faltas'],
        ['Turmas e diário', 'school.lesson-reconciliation.index', 'Apuração de aulas', 'escola', 'aulas', 'previstas ministradas'],
        ['Turmas e diário', 'school.lesson-reconciliation.report', 'Relatório de apuração de aulas', 'escola', 'aulas', 'aulas previstas ministradas impressão'],
        ['Turmas e diário', 'diary.management.school', 'Diário offline da escola', 'escola', 'diretor', 'sincronização aparelhos'],
        ['Acompanhamento', 'school.active-search.index', 'Busca ativa', 'escola', 'busca', 'alertas evasão'],
        ['Acompanhamento', 'school.active-search.episodes.index', 'Episódios da busca ativa', 'escola', 'episodios', 'prazos acompanhamento contatos', 'episodios'],
        ['Acompanhamento', 'school.students.index', 'PEI e estudo de caso (escolher aluno)', 'escola', 'saude', 'plano educacional individualizado inclusão', null, true],
        ['Acompanhamento', 'school.support.daily', 'Cobertura de apoio PAE/AVE', 'escola', 'saude', 'profissional apoio inclusão'],
        ['Acompanhamento', 'school.aee.daily', 'Sessões diárias do AEE', 'escola', 'saude', 'agenda atendimento especializado', 'aee'],
        ['Acompanhamento', 'school.presence.index', 'Sistema Presença da escola', 'escola', 'gerir', 'bolsa família'],
        ['Acompanhamento', 'school.presence.report', 'Relatório por período do Sistema Presença', 'escola', 'gerir', 'bolsa família frequência assistência social'],
        ['Serviços', 'school.meals.index', 'Alimentação escolar', 'escola', 'gerir', 'merenda refeições'],
        ['Serviços', 'school.meals.menu', 'Cardápio da semana (legado)', 'escola', 'gerir', 'merenda'],
        ['Serviços', 'school.meals.versioned.index', 'Cardápio versionado do dia', 'escola', 'cardapio', 'semana mural refeições'],
        ['Serviços', 'school.meals.execution.index', 'Execução das refeições', 'escola', 'execucao', 'porções refeições produzidas servidas', 'refeicoes'],
        ['Serviços', 'school.meals.operational', 'Orientações da cozinha', 'escola', 'operacional', 'alimentação restrições confirmadas'],
        ['Serviços', 'school.meals.kitchen', 'Cozinha (registro anterior)', 'escola', 'gerir', 'refeições'],
        ['Serviços', 'school.meals.allergies', 'Restrições alimentares', 'escola', 'alergias', 'alergia'],
        ['Serviços', 'school.meals.orientations.index', 'Orientações alimentares', 'escola', 'alergias', 'nutrição'],
        ['Serviços', 'school.meals.orientations.select', 'Registrar orientação alimentar', 'escola', 'alergias', 'nova orientação'],
        ['Serviços', 'school.meals.report', 'Relatório de alimentação', 'escola', 'gerir', 'porções'],
        ['Serviços', 'school.transport.routes.index', 'Transporte por rota', 'escola', 'gerir', 'ônibus escolar'],
        ['Serviços', 'school.imports.transport.index', 'Importar transporte', 'escola', 'gerir', 'planilha'],
        ['Serviços', 'school.staff.index', 'Servidores', 'escola', 'ver', 'funcionários professores'],
        ['Serviços', 'school.staff.create', 'Novo servidor', 'escola', 'gerir', 'cadastro'],
        ['Serviços', 'schools.geo.edit', 'Localização da escola', 'escola', 'gerir', 'endereço mapa'],
        ['Censo da escola', 'school.census.school.edit', 'Escola no Censo', 'escola', 'gerir', 'educacenso dados escola'],
        ['Censo da escola', 'school.census.infrastructure.edit', 'Infraestrutura no Censo', 'escola', 'gerir', 'estrutura'],
        ['Censo da escola', 'school.census.classes.index', 'Turmas no Censo', 'escola', 'gerir', 'educacenso'],
        ['Censo da escola', 'school.census.students.index', 'Alunos no Censo', 'escola', 'gerir', 'educacenso'],
        ['Censo da escola', 'school.census.staff.index', 'Servidores no Censo', 'escola', 'gerir', 'docentes'],
        ['Censo da escola', 'school.census.transport.edit', 'Transporte no Censo', 'escola', 'gerir', 'educacenso'],
        ['Censo da escola', 'census.educacenso.school', 'Leiaute Educacenso', 'escola', 'rede', 'censo escola'],
        ['Censo da escola', 'census.export.conference', 'Conferência do arquivo', 'escola', 'exportar', 'educacenso exportação'],
        ['Indicadores', 'school.literacy.panel', 'Alfabetização', 'escola', 'gerir', 'leitura escrita'],
        ['Indicadores', 'school.literacy.indicators', 'Indicadores de alfabetização', 'escola', 'gerir', 'sondagem'],
        ['Indicadores', 'integral.school', 'Tempo integral', 'escola', 'gerir', 'jornada'],
        ['Indicadores', 'integral.jornada.school', 'Jornada comprovada', 'escola', 'gerir', 'horários'],
        ['Indicadores', 'equity.vaar.school', 'Equidade e VAAR', 'escola', 'equidade', 'fundeb'],
        ['Indicadores', 'pedagogical.school', 'Gestão pedagógica', 'escola', 'pedagogico', 'indicadores'],
        ['Indicadores', 'school.active-search.indicators', 'Indicadores de busca ativa', 'escola', 'gerir', 'evasão'],
        ['Indicadores', 'school.special-education.indicators', 'Indicadores de educação especial', 'escola', 'saude', 'aee inclusão'],
        ['Indicadores', 'school.meals.indicators', 'Indicadores de alimentação', 'escola', 'gerir', 'pnae'],
        ['Conta', 'two-factor.settings', 'Segurança da conta', 'ambos', 'segundoFator', '2fa senha segundo fator'],
        ['Conta', 'logout', 'Sair', 'ambos', 'conta', 'encerrar sessão'],
    ];

    // Rotas que não podem ser abertas sem registro selecionado ou que
    // são saídas auxiliares, com o item pai para a trilha.
    /** GETs da rede auxiliares, com justificativa individual. */
    public const EXCECOES_REDE = [
        'diary.manifest' => 'Manifesto público PWA, não é tela.',
        'developer.agent.snapshot' => 'JSON auxiliar do console técnico, não é tela.',
        'accounts.create' => 'Cadastro de conta, aberto pelo botão Nova conta da lista de usuários.',
        'audit.export' => 'Planilha da consulta da auditoria, aberta pelo botão Exportar planilha.',
        'navigation.counts' => 'JSON de contadores do menu, não é tela.',
        'diary.reconfirm' => 'Reconfirmação do diário, acionada pelo fluxo de autenticação.',
        'waitlist.create' => 'Formulário de novo pedido, acessível na lista de espera.',
        'waitlist.publication' => 'Lista A4 para publicação, aberta pelo botão da lista de espera.',
        'waitlist.reports' => 'Relatórios da lista de espera, abertos pelo botão da própria lista.',
        'institution.print' => 'Folha A4 de Dados da Prefeitura, aberta pelo botão Imprimir da tela.',
        'institution.crest' => 'Imagem do brasão enviado, não é tela.',
        'primeira-infancia.create' => 'Registro de lote encaminhado ou recebido.',
        'primeira-infancia.template' => 'Modelo CSV disponível no formulário de envio.',
        'primeira-infancia.print.referral' => 'Impressos individuais da ficha.',
        'primeira-infancia.print.batch' => 'Impressos do lote de encaminhamento.',
        'primeira-infancia.queue.create' => 'Cadastro de pedido de vaga a partir da ficha.',
        'students.merges.preview' => 'Prévia da unificação, aberta a partir da tela Unificação de alunos.',
    ];

    public const EXCECOES = [
        'school.launch-windows.index' => ['school.opinions.index', 'Exige ano letivo selecionado'],
        'school.classes.opinions.index' => ['school.opinions.index', 'Exige turma selecionada'],
        'school.navigation.counts' => ['schools.show', 'Resposta JSON agregada do menu, não é tela'],
        'school.literacy.classroom' => ['school.classes.index', 'Exige registro selecionado'],
        'school.active-search.class' => ['school.active-search.index', 'Exige registro selecionado'],
        'school.active-search.episodes.print' => ['school.active-search.episodes.index', 'Impressão vinculada'],
        'school.active-search.council' => ['school.active-search.index', 'Impressão vinculada'],
        'school.students.episodes.show' => ['school.active-search.episodes.index', 'Exige registro selecionado'],
        'school.active-search.detail' => ['school.active-search.index', 'Exige registro selecionado'],
        'school.active-search.document' => ['school.active-search.index', 'Exige registro selecionado'],
        'school.meals.orientations.create' => ['school.meals.orientations.index', 'Exige registro selecionado'],
        'school.meals.orientations.show' => ['school.meals.orientations.index', 'Exige registro selecionado'],
        'pedagogical.council.index' => ['school.classes.index', 'Exige registro selecionado'],
        'pedagogical.council.minutes' => ['school.classes.index', 'Exige registro selecionado'],
        'school.staff.edit' => ['school.staff.index', 'Exige registro selecionado'],
        'school.classes.teachers.census.edit' => ['school.classes.index', 'Exige registro selecionado'],
        'school.staff.census.edit' => ['school.staff.index', 'Exige registro selecionado'],
        'school.staff.remove.form' => ['school.staff.index', 'Exige registro selecionado'],
        'school.staff.allocation' => ['school.staff.index', 'Aberta pelo botão Quadro e lotação da tela Servidores'],
        'school.classes.show' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.edit' => ['school.classes.index', 'Exige registro selecionado'],
        'school.census.classes.edit' => ['school.census.classes.index', 'Exige registro selecionado'],
        'school.classes.grades.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.supplemental.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.renewal.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.report-publications.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.report-publications.review' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.report-publications.print' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.year-end.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.year-end.minutes' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.lesson-reconciliation.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.lesson-reconciliation.report' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.weekly-schedule.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.diary.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.diary.report' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.lessons.report' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.attendance.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.students.justifications.index' => ['school.students.index', 'Exige registro selecionado'],
        'school.classes.attendance-conference.consolidated' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.attendance-conference.index' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.attendance.monthly' => ['school.classes.index', 'Exige registro selecionado'],
        'school.classes.attendance.roster' => ['school.classes.index', 'Exige registro selecionado'],
        'diary.management.review' => ['diary.management.school', 'Exige registro selecionado'],
        'school.students.postal.lookup' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.aee.show' => ['school.aee.daily', 'Exige registro selecionado'],
        'school.aee.print' => ['school.aee.daily', 'Impressão vinculada'],
        'school.students.support.show' => ['school.support.daily', 'Exige registro selecionado'],
        'school.support.print' => ['school.support.daily', 'Impressão vinculada'],
        'school.students.plans.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.plans.print' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.print.configure' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.declarations.create' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.certificates.create' => ['school.certificates.index', 'Exige registro selecionado'],
        'school.students.certificates.show' => ['school.certificates.index', 'Exige documento selecionado'],
        'school.eja-completion.show' => ['school.eja-completion.index', 'Exige matrícula selecionada'],
        'school.students.declarations.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.archive.index' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.archive.original' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.archive.create' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.transcripts.index' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.transcripts.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.guardians.create' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.guardians.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.guardians.unlink.form' => ['school.students.index', 'Exige registro selecionado'],
        'schools.geo.reverse' => ['schools.geo.edit', 'Resposta auxiliar'],
        'school.students.geo.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.assessment-records.index' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.report-card.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.census.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.special-education.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.health.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.social-benefits.edit' => [
            'school.students.index',
            'Cadastro social restrito de um estudante selecionado',
        ],
        'school.photos.show' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.pickup-restrictions.index' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.pickups.create' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.pickups.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.pickups.remove.form' => ['school.students.index', 'Exige registro selecionado'],
        'school.students.edit' => ['school.students.index', 'Exige registro selecionado'],
        'school.enrollments.transfer.form' => ['school.enrollments.index', 'Exige registro selecionado'],
        'school.enrollments.end.form' => ['school.enrollments.index', 'Exige registro selecionado'],
        'school.enrollments.delete-registration.form' => ['school.enrollments.index', 'Exige registro selecionado'],
    ];

    public static function normalizar(string $texto): string
    {
        return Str::lower(Str::ascii($texto, 'pt'));
    }

    public function para(Request $request, Municipality $municipality, bool $somenteContadores = false, mixed $escolaCarregada = null): array
    {
        $vazio = ['menu' => [], 'busca' => [], 'escola' => null, 'trocarEscola' => null, 'ativo' => null, 'grupo' => null, 'contadoresUrl' => null];
        $actor = $request->user();
        if (! $actor instanceof User || $actor->status !== 'active' || $municipality->status !== 'active'
            || app(TenantContext::class)->current()?->id !== $municipality->id) {
            return $vazio;
        }
        $db = DB::connection('tenant');
        $gate = Gate::forUser($actor);
        $roles = Membership::query()->where('user_id', $actor->id)->where('municipality_id', $municipality->id)
            ->where('status', 'active')->pluck('role')->all();
        $has = fn (string $role): bool => in_array($role, $roles, true);
        $access = app(SchoolAccess::class);
        $network = $gate->allows('viewNetworkPanel', [School::class, $municipality]);
        $visible = $access->visibleSchoolIds($actor, $municipality);
        $exportIds = $somenteContadores ? null : $access->educacensoExportSchoolIds($actor, $municipality);
        $kitchen = app(CozinhaAccess::class)->kitchenSchoolIds($actor, $municipality);
        $authority = app(AutoridadeTecnicaPnae::class);
        $today = today('America/Sao_Paulo')->toDateString();
        $nutrition = $authority->hasIdentity($actor, $municipality);
        $rt = $nutrition && (! $somenteContadores || $request->route('escola') !== null) && $authority->canManageCatalog($db, $actor, $today);
        $technical = $nutrition && $authority->canConfirm($db, $municipality, $actor, $today);
        $recent = app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor);
        $id = $request->route('escola');
        // A tela já leu a unidade da rota: reaproveitar evita consulta extra
        // em toda página, mantendo a exigência de unidade ativa.
        $school = ! is_string($id) || ! Str::isUuid($id) ? null
            : ($escolaCarregada instanceof School && $escolaCarregada->exists && $escolaCarregada->id === $id && $escolaCarregada->status === 'active'
                ? $escolaCarregada : School::query()->where('status', 'active')->find($id));
        $coord = $school !== null && app(PedagogicalAccess::class)->directs($actor, $municipality, $school);
        $schoolContext = $school !== null && ($visible === null || in_array($school->id, $visible, true)
            || $coord || in_array($school->id, $kitchen, true) || $rt);
        if ($id !== null && ! $schoolContext) {
            return $vazio;
        }
        $base = $somenteContadores ? ['rede' => $network, 'tecnica' => $technical] : [
            'rede' => $network, 'escolas' => $gate->allows('viewAny', [School::class, $municipality]),
            'espera' => $gate->allows('viewWaitlist', [School::class, $municipality]),
            'pi' => app(Access::class)->role($actor, $municipality) !== null,
            'rubrica' => $gate->allows('publishLiteracyRubric', [School::class, $municipality]),
            'diarioGestao' => $network || ($has('school_director') && $exportIds !== []),
            'professor' => $has('teacher'), 'presencaConferencia' => $access->manageableSchoolIds($actor, $municipality) !== [],
            'exportarRede' => $exportIds !== [],
            'designar' => $gate->allows('designatePnaeNutritionist', [School::class, $municipality]),
            'equipe' => app(TeamAccess::class)->isTeam($actor, $municipality),
            'nutri' => $nutrition, 'tecnica' => $technical, 'tecnicaOuRede' => $technical || $network,
            'rt' => $rt, 'cozinha' => $kitchen !== [], 'agente' => app(AgentAccess::class)->allows($actor), 'conta' => true,
            'segundoFator' => SegundoFator::exigido(),
            'contas' => $network || $has('school_director'),
        ];
        $flags = function (School $s) use ($actor, $municipality, $gate, $exportIds, $rt, $kitchen, $network, $somenteContadores, $has, $coord, $visible, $school): array {
            $gerir = $gate->allows('manageStudents', [$s, $municipality]);
            $canSeeWindows = $network || ($coord && $school?->id === $s->id)
                || ($has('teacher') && in_array($s->id, $visible ?? [], true));
            $counterFlags = [
                'pareceres' => $canSeeWindows,
                'saude' => $gate->allows('manageHealth', [$s, $municipality]),
                'episodios' => $gerir && app(AttendanceCommunication::class)->roles($actor, $municipality, $s) !== [],
                'execucao' => in_array($s->id, $kitchen, true) || ($gerir && app(CardapioVersionadoService::class)->canManageLocalException($municipality, $actor, $s->id, $s)),
            ];
            if ($somenteContadores) {
                return $counterFlags;
            }
            $ver = $gate->allows('view', [$s, $municipality]);
            $operacional = $gate->allows('viewMealOrientationOperational', [$s, $municipality]);
            $chamadas = app(AttendanceConferenceAccess::class)->school($actor, $municipality, $s);
            $diretor = in_array($s->id, $exportIds ?? [], true);
            if ($network && $exportIds === null) {
                $diretor = DB::connection('platform')->table('school_scopes as s')->join('memberships as m', 'm.id', '=', 's.membership_id')
                    ->where('m.user_id', $actor->id)->where('m.municipality_id', $municipality->id)->where('m.status', 'active')
                    ->where('m.role', 'school_director')->where('s.school_id', $s->id)->exists();
            }

            $pedagogico = $ver && ($network || app(PedagogicalAccess::class)->directs($actor, $municipality, $s));

            return [
                ...$counterFlags,
                'rede' => $network, 'ver' => $ver, 'gerir' => $gerir,
                'excluir' => $gate->allows('deleteEnrollment', [$s, $municipality]),
                'diagnostico' => $gate->allows('viewEnrollmentDiagnostics', [$s, $municipality]),
                'equidade' => $gate->allows('viewEquity', [$s, $municipality]),
                'eja_conclusao' => $gate->allows('viewEjaCompletion', [$s, $municipality]),
                'exportar' => $gate->allows('exportEducacenso', [$s, $municipality]),
                'diretor' => $diretor, 'chamadas' => $chamadas,
                'aulas' => app(LessonReconciliationAccess::class)->school($actor, $municipality, $s),
                'busca' => $gerir || $chamadas,
                'cardapio' => $rt || $gerir || $operacional, 'operacional' => $operacional,
                'alergias' => $gate->allows('viewMealAllergyNames', [$s, $municipality]),
                'pedagogico' => $pedagogico,
                'pareceres' => $canSeeWindows || $diretor || $pedagogico,
            ];
        };
        $local = $school === null ? [] : $flags($school);
        // Para a busca sem escola, usar somente unidades que o seletor
        // existente pode abrir. Gestão da rede tem regras uniformes;
        // somar às candidatas as escolas explicitamente vinculadas.
        $fallback = [];
        if (! $somenteContadores && $school === null && ($base['escolas'] || $base['cozinha'])) {
            $candidates = School::query()->where('status', 'active')
                ->when($visible !== null, fn ($q) => $q->whereIn('id', array_unique([...$visible, ...$kitchen])));
            if ($network) {
                $scoped = DB::connection('platform')->table('school_scopes as s')->join('memberships as m', 'm.id', '=', 's.membership_id')
                    ->where('m.user_id', $actor->id)->where('m.municipality_id', $municipality->id)->where('m.status', 'active')->pluck('s.school_id');
                $first = (clone $candidates)->orderBy('id')->value('id');
                $candidates->whereIn('id', [...$scoped->all(), $first]);
            }
            foreach ($candidates->get() as $candidate) {
                foreach ($flags($candidate) as $permission => $allowed) {
                    $fallback[$permission] = ($fallback[$permission] ?? false) || $allowed;
                }
            }
        }
        $restricted = ! $network && ! $has('school_director') && ! $has('school_secretary') && ! $coord;
        $current = $request->route()?->getName();
        $activeRoute = self::EXCECOES[$current][0] ?? match ($current) {
            'academic.periods.index' => 'academic.periods.choose',
            'academic.assessment-policy.index' => 'academic.assessment-policy.choose',
            'academic.curriculum-matrix.index' => 'academic.curriculum-matrix.choose',
            'waitlist.create', 'waitlist.show', 'waitlist.enroll.form', 'waitlist.reports' => 'waitlist.index',
            'primeira-infancia.create', 'primeira-infancia.batch', 'primeira-infancia.show' => 'primeira-infancia.index',
            'meals.catalog.show' => 'meals.catalog.index',
            'meals.confirmation.show' => 'meals.confirmation.index',
            'meals.versioned.recipe', 'meals.versioned.menu' => 'meals.versioned.index',
            'literacy.rubrics.show' => 'literacy.rubrics.index',
            'team.show', 'team.document' => 'team.index',
            default => $current,
        };
        $params = ['municipio' => $municipality->slug];
        $menu = $search = [];
        $active = $activeGroup = $trocarEscola = null;
        $temContadores = false;
        foreach (self::ITENS as $definition) {
            [$group, $route, $label, $context, $permission, $synonyms] = $definition;
            if ($somenteContadores && (! isset($definition[6]) || ($context === 'escola' && $school === null))) {
                continue;
            }
            $troca = $school !== null && ($route === 'schools.index'
                || ($route === 'meals.operational.units' && ! $base['escolas']));
            if ($troca) {
                // Reutilizar o seletor autorizado, inclusive para a cozinha.
                $synonyms = $label.' '.$synonyms;
                $label = 'Trocar de escola';
                $group = 'Escolas';
            } elseif ($school !== null && ! $restricted && $context === 'ambos') {
                $group = match ($route) {
                    'network.panel.index' => 'Visão e pendências',
                    'waitlist.index' => 'Alunos e matrículas',
                    'diary.management.index', 'diary.home', 'diary.devices.index' => 'Turmas e diário',
                    'presence.conference', 'team.index' => 'Acompanhamento',
                    'census.export.create' => 'Censo da escola',
                    'two-factor.settings', 'logout' => 'Conta',
                    default => 'Serviços',
                };
            } elseif ($school === null && $network && $group === 'Alimentação escolar') {
                $group = 'Programas e obrigações';
            }
            $schoolItem = $context === 'escola';
            $choose = $schoolItem && $school === null;
            $allowed = $schoolItem ? ($choose ? ($fallback[$permission] ?? false) : ($local[$permission] ?? false)) : ($base[$permission] ?? false);
            if ($context === 'rede' && $school !== null) {
                continue;
            }
            if ($choose && ! $base['escolas'] && ! ($base['cozinha'] && in_array($permission, ['cardapio', 'operacional', 'execucao'], true))) {
                continue;
            }
            if (! $allowed) {
                continue;
            }
            if ($school !== null && in_array($route, ['presence.conference', 'census.export.create'], true)
                && ! ($local[$route === 'presence.conference' ? 'gerir' : 'exportar'] ?? false)) {
                continue;
            }
            $destination = $choose ? ($base['escolas'] ? 'schools.index' : 'meals.operational.units') : $route;
            $url = route($destination, in_array($route, ['two-factor.settings', 'logout'], true) ? []
                : (($schoolItem && ! $choose) || ($school !== null && in_array($route, ['presence.conference', 'census.export.create'], true))
                    ? [...$params, 'escola' => $school->id] : $params));
            $onlySearch = $definition[7] ?? false;
            $item = ['rota' => $route, 'titulo' => $label, 'grupo' => $group, 'url' => $url,
                'busca' => self::normalizar($label.' '.$synonyms), 'sinonimos' => $synonyms, 'escolher' => $choose, 'ativo' => ! $choose && ! $onlySearch && $activeRoute === $route,
                'contadorChave' => null, 'contadorRotulo' => null, 'post' => $route === 'logout'];
            if ($route !== 'logout') {
                $search[] = $item;
            }
            if ($troca) {
                $trocarEscola = $item;

                continue;
            }
            if ($onlySearch || $choose || ($restricted && $schoolItem && ! $item['ativo'] && ! in_array($route, [
                'schools.show', 'school.classes.index', 'school.opinions.index', 'school.meals.versioned.index', 'school.meals.execution.index', 'school.meals.operational',
            ], true))) {
                continue;
            }
            if (isset($definition[6]) && $recent) {
                // Apenas metadados; nenhuma consulta de pendência no HTML.
                // Em perfil cumulativo, o item técnico da rede não se
                // confunde com o registro quantitativo da própria escola.
                $item['contadorChave'] = $school !== null && $route === 'meals.execution.index'
                    ? 'refeicoes_rede' : $definition[6];
                $item['contadorRotulo'] = ContadoresNavegacao::ROTULOS[$definition[6]];
                $temContadores = true;
            }
            if ($item['ativo']) {
                $active = $label;
                $activeGroup = $group;
            }
            $menu[$group][] = $item;
        }
        $ordem = $school === null ? ['Início', 'Escolas', 'Secretaria da rede', 'Pedagógico', 'Programas e obrigações', 'Equipe multiprofissional', 'Alimentação escolar', 'Console técnico', 'Conta']
            : ['Visão e pendências', 'Escolas', 'Alunos e matrículas', 'Turmas e diário', 'Pedagógico', 'Acompanhamento', 'Serviços', 'Alimentação escolar', 'Censo da escola', 'Indicadores', 'Conta'];
        $menu = array_replace(array_intersect_key(array_fill_keys($ordem, []), $menu), $menu);
        $conta = $menu['Conta'] ?? null;
        unset($menu['Conta']);
        if ($conta !== null) {
            $menu['Conta'] = $conta;
        }

        $contadoresUrl = $temContadores ? route($school === null ? 'navigation.counts' : 'school.navigation.counts',
            $school === null ? $params : [...$params, 'escola' => $school->id], absolute: false) : null;

        // Trilha de navegação: a escola leva à página da escola; o grupo, à primeira
        // tela dele (auditoria de 02/01/2027: os itens da trilha não eram links).
        $schoolUrl = $school === null ? null : route('schools.show', [...$params, 'escola' => $school->id]);
        $groupUrl = $activeGroup === null ? null
            : collect($menu[$activeGroup] ?? [])->first(fn (array $item): bool => ! $item['ativo'] && ! $item['post'])['url'] ?? null;

        return ['menu' => $menu, 'busca' => $search, 'escola' => $school?->name, 'trocarEscola' => $trocarEscola,
            'ativo' => $active, 'grupo' => $activeGroup, 'contadoresUrl' => $contadoresUrl,
            'escolaUrl' => $schoolUrl, 'grupoUrl' => $groupUrl];
    }
}
