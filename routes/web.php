<?php

use App\Http\Controllers\AbsenceJustificationController;
use App\Http\Controllers\AcademicConfigController;
use App\Http\Controllers\AcademicYearNavigationController;
use App\Http\Controllers\ActiveSearchController;
use App\Http\Controllers\ActiveSearchCouncilListController;
use App\Http\Controllers\AlimentacaoIndicadoresController;
use App\Http\Controllers\ApoioEscolarController;
use App\Http\Controllers\ArchiveConsultaController;
use App\Http\Controllers\ArchiveReceiptController;
use App\Http\Controllers\AssessmentLaunchWindowsController;
use App\Http\Controllers\AssessmentPolicyController;
use App\Http\Controllers\AssessmentRecordsController;
use App\Http\Controllers\AtribuicoesNutricionistasController;
use App\Http\Controllers\AttendanceConferenceController;
use App\Http\Controllers\AttendanceConsolidatedController;
use App\Http\Controllers\AuditConsultationController;
use App\Http\Controllers\Auth\AccountAccessController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\BuscaAtivaEpisodiosController;
use App\Http\Controllers\BuscaAtivaIndicadoresController;
use App\Http\Controllers\CardapioVersionadoController;
use App\Http\Controllers\CatalogoAlimentarController;
use App\Http\Controllers\CensusReadinessController;
use App\Http\Controllers\ClassCensusController;
use App\Http\Controllers\ClassCouncilController;
use App\Http\Controllers\ClassDiaryController;
use App\Http\Controllers\ClassGradesController;
use App\Http\Controllers\ClassOpinionsController;
use App\Http\Controllers\ClassTeacherAssignmentController;
use App\Http\Controllers\ClassYearEndController;
use App\Http\Controllers\CompletionCertificateController;
use App\Http\Controllers\ConferenciaPresencaController;
use App\Http\Controllers\ConfirmacaoAlimentarController;
use App\Http\Controllers\ConfirmedStudentImportController;
use App\Http\Controllers\ConfirmedTransportImportController;
use App\Http\Controllers\CozinhaOrientacoesController;
use App\Http\Controllers\CurriculumMatrixController;
use App\Http\Controllers\DemonstrationController;
use App\Http\Controllers\DeveloperAgentController;
use App\Http\Controllers\DiaryHomeController;
use App\Http\Controllers\EducacaoEspecialIndicadoresController;
use App\Http\Controllers\EducacensoExportController;
use App\Http\Controllers\EducacensoReturnController;
use App\Http\Controllers\EducacensoSchoolController;
use App\Http\Controllers\EjaCompletionController;
use App\Http\Controllers\EnrollmentAdministrativeCorrectionController;
use App\Http\Controllers\EnrollmentDeclarationController;
use App\Http\Controllers\EnrollmentDiagnosticsController;
use App\Http\Controllers\EnrollmentMovementController;
use App\Http\Controllers\EnrollmentRenewalController;
use App\Http\Controllers\EquityVaarController;
use App\Http\Controllers\ExecucaoRefeicoesController;
use App\Http\Controllers\ExistingStudentEnrollmentController;
use App\Http\Controllers\FullTimeEducationController;
use App\Http\Controllers\GeoLocationController;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IdentificationPhotoController;
use App\Http\Controllers\InstitutionProfileController;
use App\Http\Controllers\LessonReconciliationController;
use App\Http\Controllers\LessonRecordController;
use App\Http\Controllers\LiteracyController;
use App\Http\Controllers\MonthlySecretariatReportController;
use App\Http\Controllers\MultiprofessionalController;
use App\Http\Controllers\MultiprofessionalIndicatorsController;
use App\Http\Controllers\NavegacaoContadoresController;
use App\Http\Controllers\NetworkPanelController;
use App\Http\Controllers\OfflineAttendanceController;
use App\Http\Controllers\OfflineDiaryManagementController;
use App\Http\Controllers\OrientacoesAlimentaresEscolaController;
use App\Http\Controllers\PedagogicalPanelController;
use App\Http\Controllers\PlanoPedagogicoController;
use App\Http\Controllers\PostalCodeLookupController;
use App\Http\Controllers\PrimeiraInfanciaController;
use App\Http\Controllers\PrimeiraInfanciaFollowupController;
use App\Http\Controllers\PublicDocumentVerificationController;
use App\Http\Controllers\PublicWaitlistController;
use App\Http\Controllers\RelatorioPresencaController;
use App\Http\Controllers\ReportCardPublicationController;
use App\Http\Controllers\RubricaAlfabetizacaoController;
use App\Http\Controllers\SchoolAbsenceAlertsController;
use App\Http\Controllers\SchoolAttendanceController;
use App\Http\Controllers\SchoolCalendarController;
use App\Http\Controllers\SchoolCensusController;
use App\Http\Controllers\SchoolClassController;
use App\Http\Controllers\SchoolController;
use App\Http\Controllers\SchoolEnrollmentController;
use App\Http\Controllers\SchoolInfrastructureCensusController;
use App\Http\Controllers\SchoolMealsController;
use App\Http\Controllers\SchoolMonthlyAttendanceReportController;
use App\Http\Controllers\SchoolPendenciesController;
use App\Http\Controllers\SchoolStaffController;
use App\Http\Controllers\SchoolStudentController;
use App\Http\Controllers\SchoolTranscriptController;
use App\Http\Controllers\SchoolTransportRoutesController;
use App\Http\Controllers\SchoolYearLifecycleController;
use App\Http\Controllers\SessoesAeeController;
use App\Http\Controllers\SistemaPresencaController;
use App\Http\Controllers\SondagemVersionadaController;
use App\Http\Controllers\StaffAllocationReportController;
use App\Http\Controllers\StaffCensusController;
use App\Http\Controllers\StaffLinkCensusController;
use App\Http\Controllers\StudentCensusController;
use App\Http\Controllers\StudentExitController;
use App\Http\Controllers\StudentHealthController;
use App\Http\Controllers\StudentMergeController;
use App\Http\Controllers\StudentMovementReportController;
use App\Http\Controllers\StudentPickupAuthorizationController;
use App\Http\Controllers\StudentPickupRestrictionController;
use App\Http\Controllers\StudentRecordController;
use App\Http\Controllers\StudentRegistrationPrintController;
use App\Http\Controllers\StudentReportCardController;
use App\Http\Controllers\StudentsCensusController;
use App\Http\Controllers\StudentSocialBenefitController;
use App\Http\Controllers\StudentSpecialEducationController;
use App\Http\Controllers\SupplementalAssessmentController;
use App\Http\Controllers\TceIndicadoresController;
use App\Http\Controllers\TeacherDeviceController;
use App\Http\Controllers\TranscriptStandardNoteController;
use App\Http\Controllers\TransportCensusController;
use App\Http\Controllers\UserAdministrationController;
use App\Http\Controllers\VacancyMapController;
use App\Http\Controllers\WaitlistController;
use App\Http\Controllers\WaitlistReportController;
use App\Http\Controllers\WeeklyLessonScheduleController;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Http\Middleware\RequireLoginTwoFactor;
use App\Http\Middleware\ResolveMunicipality;
use App\Http\Middleware\RestrictTeacherToOwnClasses;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->middleware(RequireLoginTwoFactor::class)->name('home');

Route::get('/saude', fn () => response()->json(['status' => 'ok']));

Route::get('/demonstracao', [DemonstrationController::class, 'index'])->name('demo');

Route::get('/diario-manifesto/{municipio}.webmanifest', [DiaryHomeController::class, 'manifest'])
    ->where('municipio', '[a-z0-9-]+')->name('diary.manifest');

// A consulta pública é restrita ao município configurado nesta VPS e não usa sessão.
Route::get('/verificar', [PublicDocumentVerificationController::class, 'form'])
    ->middleware('throttle:20,1')->name('documents.verify.form');
Route::get('/verificar/{codigo}', PublicDocumentVerificationController::class)
    ->middleware('throttle:20,1')->name('documents.verify');
Route::post('/verificar/{codigo}', PublicDocumentVerificationController::class)
    ->middleware('throttle:20,1')->name('documents.verify.hash');

// Lista de espera na internet (Lei 14.851/2024; Lei 2.937/2019 de Santa Isabel): só do município
// desta instalação e só quando a gestão municipal liga a publicação. Sem sessão e sem login.
Route::get('/lista-de-espera-publica', PublicWaitlistController::class)
    ->middleware('throttle:30,1')->name('waitlist.public');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:astuti-login')->name('login.attempt');
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

// E15: link de primeiro acesso ou de nova senha, gerado pela gestão municipal.
Route::get('/acesso/{codigo}', [AccountAccessController::class, 'show'])->middleware('throttle:20,1')->name('account-access.show');
Route::post('/acesso/{codigo}', [AccountAccessController::class, 'store'])->middleware('throttle:10,1')->name('account-access.store');

Route::prefix('/seguranca/segundo-fator')->middleware('auth')->group(function (): void {
    Route::get('/', [TwoFactorController::class, 'show'])->name('two-factor.settings');
    Route::post('/iniciar', [TwoFactorController::class, 'begin'])->middleware('throttle:astuti-second-factor')->name('two-factor.begin');
    Route::post('/confirmar', [TwoFactorController::class, 'confirm'])->middleware('throttle:astuti-second-factor')->name('two-factor.confirm');
    Route::get('/desafio', [TwoFactorController::class, 'challengePage'])->name('two-factor.challenge');
    Route::post('/desafio', [TwoFactorController::class, 'challenge'])->middleware('throttle:astuti-second-factor')->name('two-factor.verify');
    Route::post('/codigos-recuperacao', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:astuti-second-factor')->name('two-factor.recovery-codes');
    Route::post('/desativar', [TwoFactorController::class, 'disable'])->middleware('throttle:astuti-second-factor')->name('two-factor.disable');
});

Route::prefix('/m/{municipio}')->middleware(['auth', RequireLoginTwoFactor::class, ResolveMunicipality::class, RestrictTeacherToOwnClasses::class])->group(function (): void {
    Route::get('/anos-letivos', [SchoolYearLifecycleController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('academic.school-years.index');
    Route::post('/anos-letivos', [SchoolYearLifecycleController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('academic.school-years.store');
    Route::post('/anos-letivos/{ano}/abrir', [SchoolYearLifecycleController::class, 'open'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('academic.school-years.open');
    Route::post('/anos-letivos/{ano}/concluir', [SchoolYearLifecycleController::class, 'complete'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('academic.school-years.complete');
    Route::post('/anos-letivos/{ano}/reabrir', [SchoolYearLifecycleController::class, 'reopen'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('academic.school-years.reopen');

    // E05: observações padrão do histórico escolar, escritas pela Secretaria.
    Route::get('/historico-escolar/observacoes-padrao', [TranscriptStandardNoteController::class, 'index'])->name('transcripts.standard-notes.index');
    Route::post('/historico-escolar/observacoes-padrao', [TranscriptStandardNoteController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('transcripts.standard-notes.store');
    Route::post('/historico-escolar/observacoes-padrao/{nota}', [TranscriptStandardNoteController::class, 'update'])->whereUuid('nota')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('transcripts.standard-notes.update');

    // E16: consulta da auditoria, só para a gestão municipal.
    Route::get('/auditoria', [AuditConsultationController::class, 'index'])
        ->middleware([RequireConfirmedTwoFactor::class, 'throttle:60,1'])->name('audit.index');
    Route::get('/auditoria/exportar', [AuditConsultationController::class, 'export'])
        ->middleware([RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT, 'throttle:10,1'])->name('audit.export');

    // E15: usuários e permissões, só para a gestão municipal.
    Route::get('/usuarios', [UserAdministrationController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('accounts.index');
    Route::get('/usuarios/nova', [UserAdministrationController::class, 'create'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('accounts.create');
    Route::post('/usuarios', [UserAdministrationController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('accounts.store');
    Route::get('/usuarios/{usuario}', [UserAdministrationController::class, 'edit'])
        ->whereUuid('usuario')->middleware(RequireConfirmedTwoFactor::class)->name('accounts.edit');
    Route::post('/usuarios/{usuario}', [UserAdministrationController::class, 'update'])
        ->whereUuid('usuario')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('accounts.update');
    Route::post('/usuarios/{usuario}/link-de-acesso', [UserAdministrationController::class, 'link'])
        ->whereUuid('usuario')->middleware([RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT, 'throttle:10,1'])->name('accounts.link');

    // Console técnico: opt-in local por UUID, 2FA real e auditoria no controlador.
    Route::get('/agente', [DeveloperAgentController::class, 'index'])->middleware('throttle:20,1')->name('developer.agent.index');
    Route::get('/agente/snapshot', [DeveloperAgentController::class, 'snapshot'])->middleware('throttle:20,1')->name('developer.agent.snapshot');

    // Primeira infância: perfis municipais próprios e segundo fator real recente.
    Route::prefix('/primeira-infancia')->name('primeira-infancia.')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->group(function (): void {
            Route::get('/', [PrimeiraInfanciaController::class, 'index'])->name('index');
            Route::get('/novo', [PrimeiraInfanciaController::class, 'create'])->name('create');
            Route::get('/modelo', [PrimeiraInfanciaController::class, 'template'])->name('template');
            Route::post('/previa', [PrimeiraInfanciaController::class, 'preview'])->middleware('throttle:15,1')->name('preview');
            Route::post('/importar', [PrimeiraInfanciaController::class, 'store'])->middleware('throttle:10,1')->name('store');
            Route::get('/lotes/{lote}', [PrimeiraInfanciaController::class, 'batch'])->whereUuid('lote')->name('batch');
            Route::get('/fichas/{ficha}', [PrimeiraInfanciaController::class, 'show'])->whereUuid('ficha')->name('show');
            Route::post('/fichas/{ficha}/cruzar', [PrimeiraInfanciaController::class, 'refresh'])->whereUuid('ficha')->name('refresh');
            Route::post('/fichas/{ficha}/decidir', [PrimeiraInfanciaController::class, 'decide'])->whereUuid('ficha')->name('decide');
            Route::post('/fichas/{ficha}/contatos', [PrimeiraInfanciaFollowupController::class, 'contact'])->whereUuid('ficha')->name('contact');
            Route::post('/fichas/{ficha}/devolutiva', [PrimeiraInfanciaFollowupController::class, 'publish'])->whereUuid('ficha')->name('feedback');
            Route::get('/fichas/{ficha}/imprimir/{tipo}', [PrimeiraInfanciaFollowupController::class, 'printReferral'])->whereUuid('ficha')->whereIn('tipo', ['encaminhamento', 'devolutiva'])->name('print.referral');
            Route::get('/lotes/{lote}/imprimir/{tipo}', [PrimeiraInfanciaFollowupController::class, 'printBatch'])->whereUuid('lote')->whereIn('tipo', ['encaminhamento', 'devolutiva', 'quadro'])->name('print.batch');
            Route::get('/fichas/{ficha}/lista-de-espera', [WaitlistController::class, 'create'])->whereUuid('ficha')->name('queue.create');
            Route::post('/fichas/{ficha}/lista-de-espera', [WaitlistController::class, 'store'])->whereUuid('ficha')->name('queue.store');
        });

    // Lista de espera: somente gestão municipal e unidades autorizadas. Sem acesso público.
    Route::get('/lista-de-espera', [WaitlistController::class, 'index'])->name('waitlist.index');
    Route::get('/lista-de-espera/publicacao', [WaitlistController::class, 'publication'])->name('waitlist.publication');
    Route::get('/lista-de-espera/relatorios', [WaitlistReportController::class, 'index'])->name('waitlist.reports');
    Route::post('/lista-de-espera/publicacao/internet', [WaitlistController::class, 'publicationSettings'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('waitlist.publication.settings');
    Route::get('/lista-de-espera/novo', [WaitlistController::class, 'create'])->middleware(RequireConfirmedTwoFactor::class)->name('waitlist.create');
    Route::post('/lista-de-espera', [WaitlistController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('waitlist.store');
    Route::get('/lista-de-espera/cep/{cep}', [WaitlistController::class, 'postalLookup'])
        ->middleware('throttle:20,1')->where('cep', '[0-9-]+')->name('waitlist.postal.lookup');
    Route::get('/lista-de-espera/{pedido}', [WaitlistController::class, 'show'])->whereUuid('pedido')->name('waitlist.show');
    Route::post('/lista-de-espera/{pedido}/situacao', [WaitlistController::class, 'changeStatus'])
        ->whereUuid('pedido')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('waitlist.status');
    Route::get('/lista-de-espera/{pedido}/matricular', [WaitlistController::class, 'enrollForm'])
        ->whereUuid('pedido')->middleware(RequireConfirmedTwoFactor::class)->name('waitlist.enroll.form');
    Route::post('/lista-de-espera/{pedido}/matricular/buscar', [WaitlistController::class, 'enrollForm'])
        ->whereUuid('pedido')->middleware([RequireConfirmedTwoFactor::class, 'throttle:20,1'])->name('waitlist.enroll.search');
    Route::post('/lista-de-espera/{pedido}/matricular', [WaitlistController::class, 'enroll'])
        ->whereUuid('pedido')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('waitlist.enroll');
    Route::post('/lista-de-espera/{pedido}/arquivar', [WaitlistController::class, 'archive'])
        ->whereUuid('pedido')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('waitlist.archive');
    // Configuração municipal de notas e períodos, exclusiva da Secretaria.
    Route::get('/avaliacoes/periodos', [AcademicYearNavigationController::class, 'periods'])->name('academic.periods.choose');
    Route::get('/avaliacoes/politica-avaliacao', [AcademicYearNavigationController::class, 'policy'])->name('academic.assessment-policy.choose');
    Route::get('/avaliacoes/matriz-curricular', [AcademicYearNavigationController::class, 'matrix'])->name('academic.curriculum-matrix.choose');
    Route::get('/avaliacoes/anos/{ano}/janelas', [AssessmentLaunchWindowsController::class, 'index'])
        ->whereUuid('ano')->name('academic.launch-windows.index');
    Route::post('/avaliacoes/anos/{ano}/janelas', [AssessmentLaunchWindowsController::class, 'store'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('academic.launch-windows.store');
    Route::get('/escolas/{escola}/avaliacoes/anos/{ano}/janelas', [AssessmentLaunchWindowsController::class, 'school'])
        ->whereUuid('escola')->whereUuid('ano')->name('school.launch-windows.index');
    Route::get('/avaliacoes/componentes', [AcademicConfigController::class, 'components'])->name('academic.components.index');
    Route::post('/avaliacoes/componentes', [AcademicConfigController::class, 'storeComponent'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('academic.components.store');
    Route::post('/avaliacoes/componentes/{componente}/situacao', [AcademicConfigController::class, 'toggleComponent'])
        ->whereUuid('componente')->middleware(RequireConfirmedTwoFactor::class)->name('academic.components.toggle');
    Route::get('/avaliacoes/anos/{ano}/matriz-curricular', [CurriculumMatrixController::class, 'index'])
        ->whereUuid('ano')->name('academic.curriculum-matrix.index');
    Route::post('/avaliacoes/anos/{ano}/matriz-curricular', [CurriculumMatrixController::class, 'store'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('academic.curriculum-matrix.store');
    Route::get('/avaliacoes/anos/{ano}/periodos', [AcademicConfigController::class, 'periods'])
        ->whereUuid('ano')->name('academic.periods.index');
    Route::post('/avaliacoes/anos/{ano}/periodos', [AcademicConfigController::class, 'updatePeriods'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class)->name('academic.periods.update');
    Route::post('/avaliacoes/anos/{ano}/periodos/prazos-do-diario', [AcademicConfigController::class, 'updateDiaryDeadlines'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class)->name('academic.periods.deadlines');
    Route::get('/avaliacoes/anos/{ano}/politica-avaliacao', [AssessmentPolicyController::class, 'index'])
        ->whereUuid('ano')->name('academic.assessment-policy.index');
    Route::post('/avaliacoes/anos/{ano}/politica-avaliacao', [AssessmentPolicyController::class, 'store'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('academic.assessment-policy.store');
    Route::post('/avaliacoes/anos/{ano}/parametros-notas', [AcademicConfigController::class, 'updateGradeParameters'])
        ->whereUuid('ano')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('academic.grade-parameters.update');
    Route::post('/avaliacoes/anos/{ano}/periodos/{periodo}/fechar', [AcademicConfigController::class, 'closePeriod'])
        ->whereUuid('ano')->whereUuid('periodo')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('academic.periods.close');
    Route::get('/painel-da-rede', [NetworkPanelController::class, 'index'])->name('network.panel.index');
    Route::get('/mapa-de-vagas', [VacancyMapController::class, 'index'])->name('reports.vacancies');
    Route::get('/movimentacao-de-alunos', [StudentMovementReportController::class, 'network'])->name('movements.network');
    Route::get('/quadro-de-servidores', [StaffAllocationReportController::class, 'network'])->name('staff.allocation.network');
    Route::get('/tce/indicadores', [TceIndicadoresController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('tce.indicators');
    Route::get('/relatorio-mensal-secretaria', [MonthlySecretariatReportController::class, 'index'])->name('secretariat.monthly.index');
    Route::get('/equipe-multiprofissional/indicadores', [MultiprofessionalIndicatorsController::class, 'index'])->name('team.indicators');
    Route::get('/equipe-multiprofissional', [MultiprofessionalController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('team.index');
    Route::get('/equipe-multiprofissional/{pedido}', [MultiprofessionalController::class, 'show'])
        ->whereUuid('pedido')->middleware(RequireConfirmedTwoFactor::class)->name('team.show');
    Route::get('/equipe-multiprofissional/{pedido}/encaminhamentos/{encaminhamento}', [MultiprofessionalController::class, 'document'])
        ->whereUuid('pedido')->whereUuid('encaminhamento')->middleware(RequireConfirmedTwoFactor::class)->name('team.document');
    Route::middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->group(function (): void {
        Route::post('/escolas/{escola}/equipe-multiprofissional/{matricula}', [MultiprofessionalController::class, 'store'])
            ->whereUuid('escola')->whereUuid('matricula')->name('school.team.store');
        Route::post('/escolas/{escola}/busca-ativa/{matricula}/equipe-multiprofissional', [MultiprofessionalController::class, 'fromActiveSearch'])
            ->whereUuid('escola')->whereUuid('matricula')->name('school.team.active-search');
        Route::post('/equipe-multiprofissional/{pedido}/assumir', [MultiprofessionalController::class, 'claim'])->whereUuid('pedido')->name('team.claim');
        Route::post('/equipe-multiprofissional/{pedido}/agendar', [MultiprofessionalController::class, 'schedule'])->whereUuid('pedido')->name('team.schedule');
        Route::post('/equipe-multiprofissional/{pedido}/atendimento', [MultiprofessionalController::class, 'attend'])->whereUuid('pedido')->name('team.attend');
        Route::post('/equipe-multiprofissional/{pedido}/devolutiva', [MultiprofessionalController::class, 'guidance'])->whereUuid('pedido')->name('team.guidance');
        Route::post('/equipe-multiprofissional/{pedido}/encaminhar', [MultiprofessionalController::class, 'refer'])->whereUuid('pedido')->name('team.refer');
        Route::post('/equipe-multiprofissional/{pedido}/encaminhamentos/{encaminhamento}/retorno', [MultiprofessionalController::class, 'recordReturn'])
            ->whereUuid('pedido')->whereUuid('encaminhamento')->name('team.return');
        Route::post('/equipe-multiprofissional/{pedido}/encerrar', [MultiprofessionalController::class, 'close'])->whereUuid('pedido')->name('team.close');
    });
    // Dados da Prefeitura: timbre e rodapé de todos os documentos emitidos.
    Route::get('/dados-da-prefeitura', [InstitutionProfileController::class, 'edit'])->name('institution.edit');
    Route::post('/dados-da-prefeitura', [InstitutionProfileController::class, 'update'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('institution.update');
    Route::get('/dados-da-prefeitura/imprimir', [InstitutionProfileController::class, 'print'])->name('institution.print');
    Route::post('/dados-da-prefeitura/brasao', [InstitutionProfileController::class, 'uploadCrest'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('institution.crest.upload');
    Route::delete('/dados-da-prefeitura/brasao', [InstitutionProfileController::class, 'removeCrest'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('institution.crest.remove');
    // Brasão enviado: imagem pública do órgão, lida por qualquer tela autenticada do município.
    Route::get('/brasao', [InstitutionProfileController::class, 'crest'])->name('institution.crest');
    // Busca ativa: ficha restrita, alertas de turma e documento verificável.
    Route::get('/alfabetizacao', [LiteracyController::class, 'network'])->name('literacy.network');
    Route::post('/alfabetizacao/politica', [LiteracyController::class, 'settings'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('literacy.settings');
    Route::get('/escolas/{escola}/alfabetizacao', [LiteracyController::class, 'school'])
        ->whereUuid('escola')->name('school.literacy.panel');
    Route::get('/alfabetizacao/rubricas', [RubricaAlfabetizacaoController::class, 'index'])->name('literacy.rubrics.index');
    Route::post('/alfabetizacao/rubricas', [RubricaAlfabetizacaoController::class, 'create'])->name('literacy.rubrics.create');
    Route::get('/alfabetizacao/rubricas/{versao}', [RubricaAlfabetizacaoController::class, 'show'])
        ->whereUuid('versao')->name('literacy.rubrics.show');
    Route::post('/alfabetizacao/rubricas/{versao}/niveis', [RubricaAlfabetizacaoController::class, 'level'])
        ->whereUuid('versao')->name('literacy.rubrics.level');
    Route::post('/alfabetizacao/rubricas/{versao}/publicar', [RubricaAlfabetizacaoController::class, 'publish'])
        ->whereUuid('versao')->name('literacy.rubrics.publish');
    Route::get('/alfabetizacao/indicadores', [LiteracyController::class, 'indicators'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('literacy.indicators');
    Route::get('/escolas/{escola}/alfabetizacao/indicadores', [LiteracyController::class, 'schoolIndicators'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.literacy.indicators');
    Route::get('/escolas/{escola}/turmas/{turma}/alfabetizacao', [LiteracyController::class, 'classroom'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.literacy.classroom');
    Route::post('/escolas/{escola}/turmas/{turma}/alfabetizacao', [LiteracyController::class, 'save'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.literacy.save');
    Route::post('/escolas/{escola}/turmas/{turma}/alfabetizacao/observacoes', [SondagemVersionadaController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.literacy.versioned.store');
    Route::post('/escolas/{escola}/turmas/{turma}/alfabetizacao/observacoes/{versao}/revisar', [SondagemVersionadaController::class, 'revise'])
        ->whereUuid('escola')->whereUuid('turma')->whereUuid('versao')->name('school.literacy.versioned.revise');

    Route::get('/busca-ativa', [ActiveSearchController::class, 'network'])->name('active-search.network');
    Route::get('/busca-ativa/indicadores', [BuscaAtivaIndicadoresController::class, 'network'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('active-search.indicators');
    Route::get('/escolas/{escola}/busca-ativa/indicadores', [BuscaAtivaIndicadoresController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.active-search.indicators');
    Route::post('/busca-ativa/parametros', [ActiveSearchController::class, 'saveParameters'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('active-search.parameters');
    Route::get('/escolas/{escola}/busca-ativa', [ActiveSearchController::class, 'school'])
        ->whereUuid('escola')->name('school.active-search.index');
    Route::get('/escolas/{escola}/turmas/{turma}/busca-ativa', [ActiveSearchController::class, 'classAlerts'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.active-search.class');
    Route::get('/escolas/{escola}/busca-ativa/conselho-tutelar', ActiveSearchCouncilListController::class)
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.council');
    Route::get('/escolas/{escola}/busca-ativa/episodios', [BuscaAtivaEpisodiosController::class, 'index'])
        ->whereUuid('escola')->name('school.active-search.episodes.index');
    Route::get('/escolas/{escola}/busca-ativa/episodios/imprimir', [BuscaAtivaEpisodiosController::class, 'print'])
        ->whereUuid('escola')->name('school.active-search.episodes.print');
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa', [BuscaAtivaEpisodiosController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->name('school.students.episodes.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa/abrir', [BuscaAtivaEpisodiosController::class, 'open'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.episodes.open');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa/transicao', [BuscaAtivaEpisodiosController::class, 'transition'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.episodes.transition');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa/responsavel', [BuscaAtivaEpisodiosController::class, 'replaceResponsible'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.episodes.replaceResponsible');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa/acao', [BuscaAtivaEpisodiosController::class, 'reviseAction'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.episodes.reviseAction');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/episodios-busca-ativa/encerrar', [BuscaAtivaEpisodiosController::class, 'close'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.episodes.close');
    Route::get('/escolas/{escola}/busca-ativa/{matricula}', [ActiveSearchController::class, 'detail'])
        ->whereUuid('escola')->whereUuid('matricula')->name('school.active-search.detail');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}', [ActiveSearchController::class, 'saveCase'])
        ->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.save');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}/contatos', [ActiveSearchController::class, 'contact'])
        ->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.contact');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}/encaminhamento', [ActiveSearchController::class, 'issue'])
        ->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.issue');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}/comunicacao-legal', [ActiveSearchController::class, 'issueLegal'])
        ->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.issue-legal');
    Route::get('/escolas/{escola}/busca-ativa/{matricula}/documentos/{documento}', [ActiveSearchController::class, 'document'])
        ->whereUuid('escola')->whereUuid('matricula')->whereUuid('documento')->name('school.active-search.document');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}/documentos/{documento}/entrega', [ActiveSearchController::class, 'delivery'])
        ->whereUuid('escola')->whereUuid('matricula')->whereUuid('documento')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.delivery');
    Route::post('/escolas/{escola}/busca-ativa/{matricula}/documentos/{documento}/revogar', [ActiveSearchController::class, 'revoke'])
        ->whereUuid('escola')->whereUuid('matricula')->whereUuid('documento')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.active-search.revoke');
    Route::get('/escolas/{escola}/educacenso', [EducacensoSchoolController::class, 'show'])->whereUuid('escola')->name('census.educacenso.school');
    Route::get('/sistema-presenca', [SistemaPresencaController::class, 'network'])->name('presence.network');
    Route::get('/sistema-presenca/conferencia', [ConferenciaPresencaController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('presence.conference');
    Route::get('/sistema-presenca/relatorio', [RelatorioPresencaController::class, 'network'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('presence.report');
    Route::get('/escolas/{escola}/sistema-presenca', [SistemaPresencaController::class, 'school'])->whereUuid('escola')->name('school.presence.index');
    Route::get('/escolas/{escola}/sistema-presenca/relatorio', [RelatorioPresencaController::class, 'school'])->whereUuid('escola')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('school.presence.report');
    Route::post('/escolas/{escola}/sistema-presenca', [SistemaPresencaController::class, 'mark'])->whereUuid('escola')
        ->middleware(RequireConfirmedTwoFactor::class)->name('school.presence.mark');
    Route::get('/conferencia-do-censo', [CensusReadinessController::class, 'index'])->name('census.readiness.index');
    Route::post('/conferencia-do-censo/parametros', [CensusReadinessController::class, 'updateParameters'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('census.readiness.parameters');
    Route::get('/conferencia-do-censo/gerar', [EducacensoExportController::class, 'create'])->name('census.export.create');
    Route::post('/conferencia-do-censo/gerar', [EducacensoExportController::class, 'generate'])->name('census.export.generate');
    Route::post('/conferencia-do-censo/gerar/download', [EducacensoExportController::class, 'download'])->name('census.export.download');
    Route::get('/escolas/{escola}/educacenso/conferencia-arquivo', [EducacensoSchoolController::class, 'showForExport'])->whereUuid('escola')->name('census.export.conference');
    Route::get('/conferencia-do-censo/retorno', [EducacensoReturnController::class, 'create'])->name('census.return.create');
    Route::post('/conferencia-do-censo/retorno/conferir', [EducacensoReturnController::class, 'preview'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('census.return.preview');
    Route::post('/conferencia-do-censo/retorno', [EducacensoReturnController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('census.return.store');
    // Alimentação escolar: cardápio na rede, registro na escola, PNAE agregado.
    Route::get('/alimentacao/nutricionistas', [AtribuicoesNutricionistasController::class, 'index'])->name('meals.nutritionists.index');
    Route::post('/alimentacao/nutricionistas', [AtribuicoesNutricionistasController::class, 'store'])->name('meals.nutritionists.store');
    Route::get('/alimentacao/nutricionistas/{atribuicao}/encerrar', [AtribuicoesNutricionistasController::class, 'closeForm'])
        ->whereUuid('atribuicao')->name('meals.nutritionists.close-form');
    Route::post('/alimentacao/nutricionistas/{atribuicao}/encerrar', [AtribuicoesNutricionistasController::class, 'close'])
        ->whereUuid('atribuicao')->name('meals.nutritionists.close');
    Route::get('/alimentacao/nutricionista', [CatalogoAlimentarController::class, 'portal'])->name('meals.nutritionist.index');
    Route::get('/alimentacao/catalogo-orientacoes', [CatalogoAlimentarController::class, 'index'])->name('meals.catalog.index');
    Route::post('/alimentacao/catalogo-orientacoes', [CatalogoAlimentarController::class, 'create'])->name('meals.catalog.create');
    Route::get('/alimentacao/catalogo-orientacoes/{versao}', [CatalogoAlimentarController::class, 'show'])
        ->whereNumber('versao')->name('meals.catalog.show');
    Route::post('/alimentacao/catalogo-orientacoes/{versao}/itens', [CatalogoAlimentarController::class, 'item'])
        ->whereNumber('versao')->name('meals.catalog.item');
    Route::post('/alimentacao/catalogo-orientacoes/{versao}/publicar', [CatalogoAlimentarController::class, 'publish'])
        ->whereNumber('versao')->name('meals.catalog.publish');
    Route::get('/alimentacao/confirmacoes', [ConfirmacaoAlimentarController::class, 'index'])->name('meals.confirmation.index');
    Route::get('/alimentacao/confirmacoes/{orientacao}', [ConfirmacaoAlimentarController::class, 'show'])
        ->whereUuid('orientacao')->name('meals.confirmation.show');
    Route::post('/alimentacao/confirmacoes/{orientacao}', [ConfirmacaoAlimentarController::class, 'store'])
        ->whereUuid('orientacao')->name('meals.confirmation.store');
    Route::get('/alimentacao/cardapio-versionado', [CardapioVersionadoController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.index');
    Route::get('/alimentacao/cardapio-versionado/semana', [CardapioVersionadoController::class, 'week'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.week');
    Route::post('/alimentacao/cardapio-versionado/generos', [CardapioVersionadoController::class, 'genre'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.genre');
    Route::get('/alimentacao/cardapio-versionado/fichas/{serie}', [CardapioVersionadoController::class, 'recipe'])
        ->whereUuid('serie')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.recipe');
    Route::post('/alimentacao/cardapio-versionado/fichas', [CardapioVersionadoController::class, 'saveRecipe'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.recipe.save');
    Route::post('/alimentacao/cardapio-versionado/fichas/publicar', [CardapioVersionadoController::class, 'publishRecipe'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.recipe.publish');
    Route::get('/alimentacao/cardapio-versionado/series/{serie}', [CardapioVersionadoController::class, 'menu'])
        ->whereUuid('serie')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.menu');
    Route::post('/alimentacao/cardapio-versionado/series', [CardapioVersionadoController::class, 'saveMenu'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.menu.save');
    Route::post('/alimentacao/cardapio-versionado/series/publicar', [CardapioVersionadoController::class, 'publishMenu'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.versioned.menu.publish');
    Route::get('/escolas/{escola}/alimentacao/cardapio-versionado', [CardapioVersionadoController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.versioned.index');
    Route::post('/escolas/{escola}/alimentacao/cardapio-versionado/excecao', [CardapioVersionadoController::class, 'exception'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.versioned.exception');
    Route::post('/escolas/{escola}/alimentacao/cardapio-versionado/confirmar', [CardapioVersionadoController::class, 'confirm'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.versioned.confirm');
    Route::get('/alimentacao/execucao-refeicoes', [ExecucaoRefeicoesController::class, 'network'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.execution.index');
    Route::get('/escolas/{escola}/alimentacao/execucao-refeicoes', [ExecucaoRefeicoesController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.execution.index');
    Route::post('/escolas/{escola}/alimentacao/execucao-refeicoes', [ExecucaoRefeicoesController::class, 'store'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.execution.store');
    Route::post('/escolas/{escola}/alimentacao/execucao-refeicoes/revisar', [ExecucaoRefeicoesController::class, 'revise'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.execution.revise');
    Route::get('/alimentacao/cardapio', [SchoolMealsController::class, 'menu'])->name('meals.menu');
    Route::post('/alimentacao/cardapio', [SchoolMealsController::class, 'saveMenu'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('meals.menu.save');
    Route::post('/alimentacao/cardapio/copiar', [SchoolMealsController::class, 'copyMenu'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('meals.menu.copy');
    Route::get('/alimentacao/relatorio', [SchoolMealsController::class, 'report'])->name('meals.report');
    Route::get('/alimentacao/indicadores', [AlimentacaoIndicadoresController::class, 'network'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('meals.indicators');
    Route::get('/escolas/{escola}/alimentacao/indicadores', [AlimentacaoIndicadoresController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.meals.indicators');
    Route::get('/escolas/{escola}/alimentacao', [SchoolMealsController::class, 'school'])
        ->whereUuid('escola')->name('school.meals.index');
    Route::post('/escolas/{escola}/alimentacao', [SchoolMealsController::class, 'saveServing'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.meals.save');
    Route::get('/escolas/{escola}/alimentacao/cardapio', [SchoolMealsController::class, 'schoolMenu'])
        ->whereUuid('escola')->name('school.meals.menu');
    Route::get('/alimentacao/orientacoes-cozinha/unidades', [CozinhaOrientacoesController::class, 'units'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('meals.operational.units');
    Route::get('/escolas/{escola}/alimentacao/orientacoes-cozinha', [CozinhaOrientacoesController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('school.meals.operational');
    Route::get('/escolas/{escola}/alimentacao/cozinha', [SchoolMealsController::class, 'kitchen'])
        ->whereUuid('escola')->name('school.meals.kitchen');
    Route::get('/escolas/{escola}/alimentacao/restricoes', [SchoolMealsController::class, 'allergies'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.meals.allergies');
    Route::get('/escolas/{escola}/alimentacao/orientacoes', [OrientacoesAlimentaresEscolaController::class, 'index'])
        ->whereUuid('escola')->name('school.meals.orientations.index');
    Route::get('/escolas/{escola}/alimentacao/orientacoes/nova', [OrientacoesAlimentaresEscolaController::class, 'select'])
        ->whereUuid('escola')->name('school.meals.orientations.select');
    Route::post('/escolas/{escola}/alimentacao/orientacoes/nova', [OrientacoesAlimentaresEscolaController::class, 'search'])
        ->whereUuid('escola')->name('school.meals.orientations.search');
    Route::get('/escolas/{escola}/alimentacao/orientacoes/nova/{matricula}', [OrientacoesAlimentaresEscolaController::class, 'create'])
        ->whereUuid('escola')->whereUuid('matricula')->name('school.meals.orientations.create');
    Route::post('/escolas/{escola}/alimentacao/orientacoes/nova/{matricula}', [OrientacoesAlimentaresEscolaController::class, 'store'])
        ->whereUuid('escola')->whereUuid('matricula')->name('school.meals.orientations.store');
    Route::get('/escolas/{escola}/alimentacao/orientacoes/{orientacao}', [OrientacoesAlimentaresEscolaController::class, 'show'])
        ->whereUuid('escola')->whereUuid('orientacao')->name('school.meals.orientations.show');
    Route::post('/escolas/{escola}/alimentacao/orientacoes/{orientacao}/encerrar', [OrientacoesAlimentaresEscolaController::class, 'close'])
        ->whereUuid('escola')->whereUuid('orientacao')->name('school.meals.orientations.close');
    Route::get('/escolas/{escola}/alimentacao/relatorio', [SchoolMealsController::class, 'schoolReport'])
        ->whereUuid('escola')->name('school.meals.report');
    // Tempo integral: rede pela gestao, escola propria pela direcao/secretaria.
    Route::get('/tempo-integral', [FullTimeEducationController::class, 'index'])->name('integral.index');
    Route::get('/escolas/{escola}/tempo-integral', [FullTimeEducationController::class, 'school'])
        ->whereUuid('escola')->name('integral.school');
    Route::get('/tempo-integral/jornada-comprovada', [FullTimeEducationController::class, 'jornada'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('integral.jornada');
    Route::get('/escolas/{escola}/tempo-integral/jornada-comprovada', [FullTimeEducationController::class, 'jornadaEscola'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('integral.jornada.school');
    Route::post('/tempo-integral/metas', [FullTimeEducationController::class, 'saveTarget'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('integral.target');
    Route::post('/tempo-integral/receita', [FullTimeEducationController::class, 'saveRevenue'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('integral.revenue');
    Route::post('/tempo-integral/aplicacoes', [FullTimeEducationController::class, 'storeExpense'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('integral.expense.store');
    Route::get('/tempo-integral/aplicacoes/{despesa}/documento', [FullTimeEducationController::class, 'evidence'])
        ->whereUuid('despesa')->name('integral.expense.evidence');
    Route::post('/escolas/{escola}/turmas/{turma}/jornada', [FullTimeEducationController::class, 'updateHours'])
        ->whereUuid('escola')->whereUuid('turma')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('integral.hours.update');
    // Equidade: totais anonimizados para a rede e para a direcao de cada escola.
    Route::get('/gestao-pedagogica', [PedagogicalPanelController::class, 'network'])->name('pedagogical.network');
    Route::get('/escolas/{escola}/gestao-pedagogica', [PedagogicalPanelController::class, 'school'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('pedagogical.school');
    Route::get('/escolas/{escola}/turmas/{turma}/conselho-de-classe', [ClassCouncilController::class, 'index'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('pedagogical.council.index');
    Route::get('/escolas/{escola}/turmas/{turma}/conselho-de-classe/ata/{periodo}', [ClassCouncilController::class, 'minutes'])->whereUuid('escola')->whereUuid('turma')->whereUuid('periodo')->middleware(RequireConfirmedTwoFactor::class)->name('pedagogical.council.minutes');
    Route::post('/escolas/{escola}/turmas/{turma}/conselho-de-classe', [ClassCouncilController::class, 'save'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('pedagogical.council.save');
    Route::post('/escolas/{escola}/turmas/{turma}/conselho-de-classe/situacao', [ClassCouncilController::class, 'transition'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('pedagogical.council.transition');
    Route::get('/equidade-vaar', [EquityVaarController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('equity.vaar.index');
    Route::get('/escolas/{escola}/equidade-vaar', [EquityVaarController::class, 'school'])
        ->whereUuid('escola')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('equity.vaar.school');
    Route::post('/equidade-vaar/condicionalidades/{condicao}', [EquityVaarController::class, 'updateCondition'])
        ->where('condicao', '[1-5]')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('equity.vaar.condition');
    Route::get('/equidade-vaar/condicionalidades/{condicao}/documento', [EquityVaarController::class, 'evidence'])
        ->where('condicao', '[1-5]')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('equity.vaar.evidence');
    Route::get('/navegacao/contadores', [NavegacaoContadoresController::class, 'index'])->name('navigation.counts');
    Route::get('/escolas/{escola}/navegacao/contadores', [NavegacaoContadoresController::class, 'index'])
        ->whereUuid('escola')->name('school.navigation.counts');
    Route::get('/escolas', [SchoolController::class, 'index'])->name('schools.index');
    Route::get('/escolas/{escola}', [SchoolController::class, 'show'])->whereUuid('escola')->name('schools.show');
    Route::get('/escolas/{escola}/pendencias', [SchoolPendenciesController::class, 'index'])->whereUuid('escola')->name('school.pendencies.index');
    Route::get('/escolas/{escola}/alertas-faltas', [SchoolAbsenceAlertsController::class, 'index'])->whereUuid('escola')->name('school.absences.index');
    // Servidores da unidade: leitura da escola, escrita somente para gestão com 2FA.
    Route::get('/escolas/{escola}/calendario', [SchoolCalendarController::class, 'index'])->whereUuid('escola')->name('school.calendar.index');
    Route::post('/escolas/{escola}/calendario', [SchoolCalendarController::class, 'store'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.calendar.store');
    Route::post('/escolas/{escola}/calendario/feriados-nacionais', [SchoolCalendarController::class, 'addNationalHolidays'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.calendar.national-holidays');
    Route::delete('/escolas/{escola}/calendario/{dia}', [SchoolCalendarController::class, 'destroy'])->whereUuid('escola')->whereUuid('dia')->middleware(RequireConfirmedTwoFactor::class)->name('school.calendar.destroy');
    Route::get('/escolas/{escola}/servidores/quadro-e-lotacao', [StaffAllocationReportController::class, 'school'])->whereUuid('escola')->name('school.staff.allocation');
    Route::get('/escolas/{escola}/servidores', [SchoolStaffController::class, 'index'])->whereUuid('escola')->name('school.staff.index');
    Route::get('/escolas/{escola}/servidores/novo', [SchoolStaffController::class, 'create'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.create');
    Route::post('/escolas/{escola}/servidores', [SchoolStaffController::class, 'store'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.store');
    Route::get('/escolas/{escola}/servidores/{servidor}/editar', [SchoolStaffController::class, 'edit'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.edit');
    Route::put('/escolas/{escola}/servidores/{servidor}', [SchoolStaffController::class, 'update'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.update');
    Route::get('/escolas/{escola}/censo/servidores', [StaffLinkCensusController::class, 'index'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.staff.index');
    Route::put('/escolas/{escola}/servidores/{servidor}/censo/gestao', [StaffLinkCensusController::class, 'manager'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.census.manager');
    Route::get('/escolas/{escola}/turmas/{turma}/atribuicoes/{atribuicao}/censo', [StaffLinkCensusController::class, 'edit'])->whereUuid('escola')->whereUuid('turma')->whereUuid('atribuicao')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.teachers.census.edit');
    Route::put('/escolas/{escola}/turmas/{turma}/atribuicoes/{atribuicao}/censo', [StaffLinkCensusController::class, 'update'])->whereUuid('escola')->whereUuid('turma')->whereUuid('atribuicao')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.teachers.census.update');
    Route::get('/escolas/{escola}/servidores/{servidor}/censo', [StaffCensusController::class, 'edit'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.census.edit');
    Route::put('/escolas/{escola}/servidores/{servidor}/censo', [StaffCensusController::class, 'update'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class)->name('school.staff.census.update');
    Route::get('/escolas/{escola}/servidores/{servidor}/arquivar', [SchoolStaffController::class, 'removeForm'])->whereUuid('escola')->whereUuid('servidor')->name('school.staff.remove.form');
    Route::delete('/escolas/{escola}/servidores/{servidor}', [SchoolStaffController::class, 'destroy'])->whereUuid('escola')->whereUuid('servidor')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.staff.destroy');
    Route::get('/escolas/{escola}/turmas', [SchoolClassController::class, 'index'])->whereUuid('escola')->name('school.classes.index');
    Route::get('/escolas/{escola}/turmas/nova', [SchoolClassController::class, 'create'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.create');
    Route::get('/escolas/{escola}/turmas/{turma}', [SchoolClassController::class, 'show'])->whereUuid('escola')->whereUuid('turma')->name('school.classes.show');
    Route::post('/escolas/{escola}/turmas', [SchoolClassController::class, 'store'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.store');
    Route::get('/escolas/{escola}/turmas/{turma}/editar', [SchoolClassController::class, 'edit'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.edit');
    Route::put('/escolas/{escola}/turmas/{turma}', [SchoolClassController::class, 'update'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.update');
    // Dados da escola para o Censo Escolar (registro 00 do Educacenso).
    Route::get('/escolas/{escola}/censo/escola', [SchoolCensusController::class, 'edit'])->whereUuid('escola')->name('school.census.school.edit');
    Route::put('/escolas/{escola}/censo/escola', [SchoolCensusController::class, 'update'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.school.update');
    // Infraestrutura anual da escola (registro 10 do Educacenso).
    Route::get('/escolas/{escola}/censo/infraestrutura', [SchoolInfrastructureCensusController::class, 'edit'])->whereUuid('escola')->name('school.census.infrastructure.edit');
    Route::put('/escolas/{escola}/censo/infraestrutura', [SchoolInfrastructureCensusController::class, 'update'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.infrastructure.update');
    // Dados das turmas para o Censo Escolar (registro 20 do Educacenso).
    Route::get('/escolas/{escola}/censo/turmas', [ClassCensusController::class, 'index'])->whereUuid('escola')->name('school.census.classes.index');
    Route::get('/escolas/{escola}/censo/alunos', [StudentsCensusController::class, 'index'])->whereUuid('escola')->name('school.census.students.index');
    Route::post('/escolas/{escola}/censo/turmas/lote', [ClassCensusController::class, 'batch'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.classes.batch');
    Route::get('/escolas/{escola}/turmas/{turma}/censo', [ClassCensusController::class, 'edit'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.classes.edit');
    Route::put('/escolas/{escola}/turmas/{turma}/censo', [ClassCensusController::class, 'update'])->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.classes.update');
    Route::get('/escolas/{escola}/pareceres', [ClassOpinionsController::class, 'select'])
        ->whereUuid('escola')->name('school.opinions.index');
    Route::get('/escolas/{escola}/turmas/{turma}/pareceres', [ClassOpinionsController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.opinions.index');
    Route::post('/escolas/{escola}/turmas/{turma}/pareceres', [ClassOpinionsController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)
        ->name('school.classes.opinions.store');
    // Notas do Ensino Fundamental, com ajuste excepcional de período fechado.
    Route::get('/escolas/{escola}/turmas/{turma}/notas', [ClassGradesController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.grades.index');
    Route::post('/escolas/{escola}/turmas/{turma}/notas', [ClassGradesController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)
        ->name('school.classes.grades.store');
    Route::post('/escolas/{escola}/turmas/{turma}/notas/corrigir', [ClassGradesController::class, 'correct'])
        ->whereUuid('escola')->whereUuid('turma')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.grades.correct');
    Route::get('/escolas/{escola}/turmas/{turma}/notas/complementares', [SupplementalAssessmentController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.supplemental.index');
    Route::post('/escolas/{escola}/turmas/{turma}/notas/complementares', [SupplementalAssessmentController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.supplemental.store');
    // Fechamento final, sempre com confirmação humana da escola.
    Route::get('/escolas/{escola}/turmas/{turma}/renovacao', [EnrollmentRenewalController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.renewal.index');
    Route::post('/escolas/{escola}/turmas/{turma}/renovacao', [EnrollmentRenewalController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.renewal.store');
    Route::get('/escolas/{escola}/turmas/{turma}/publicacoes-boletim', [ReportCardPublicationController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.report-publications.index');
    Route::post('/escolas/{escola}/turmas/{turma}/publicacoes-boletim', [ReportCardPublicationController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.report-publications.store');
    Route::get('/escolas/{escola}/turmas/{turma}/publicacoes-boletim/conferir', [ReportCardPublicationController::class, 'review'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.report-publications.review');
    Route::get('/escolas/{escola}/turmas/{turma}/publicacoes-boletim/{publicacao}/imprimir', [ReportCardPublicationController::class, 'print'])
        ->whereUuid('escola')->whereUuid('turma')->whereUuid('publicacao')->name('school.classes.report-publications.print');
    Route::get('/escolas/{escola}/turmas/{turma}/resultado-final', [ClassYearEndController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.year-end.index');
    Route::post('/escolas/{escola}/turmas/{turma}/resultado-final/confirmar', [ClassYearEndController::class, 'confirm'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)
        ->name('school.classes.year-end.confirm');
    Route::post('/escolas/{escola}/turmas/{turma}/resultado-final/fechar', [ClassYearEndController::class, 'close'])
        ->whereUuid('escola')->whereUuid('turma')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.year-end.close');
    Route::post('/escolas/{escola}/turmas/{turma}/resultado-final/reabrir', [ClassYearEndController::class, 'reopen'])
        ->whereUuid('escola')->whereUuid('turma')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.year-end.reopen');
    Route::get('/escolas/{escola}/turmas/{turma}/ata-final', [ClassYearEndController::class, 'minutes'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.year-end.minutes');
    Route::post('/escolas/{escola}/turmas/{turma}/professores', [ClassTeacherAssignmentController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.teachers.store');
    Route::post('/escolas/{escola}/turmas/{turma}/professores/{atribuicao}/encerrar', [ClassTeacherAssignmentController::class, 'end'])
        ->whereUuid('escola')->whereUuid('turma')->whereUuid('atribuicao')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.teachers.end');
    // Diário: escrita por docente atribuído ou direção/coordenação, com 2FA; consulta conforme o fluxo.
    Route::post('/escolas/{escola}/turmas/{turma}/conteudo-da-aula', [LessonRecordController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.lessons.store');
    Route::get('/escolas/{escola}/turmas/{turma}/apuracao-aulas', [LessonReconciliationController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.lesson-reconciliation.index');
    Route::get('/escolas/{escola}/turmas/{turma}/apuracao-aulas/relatorio', [LessonReconciliationController::class, 'report'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.lesson-reconciliation.report');
    Route::get('/escolas/{escola}/apuracao-aulas', [LessonReconciliationController::class, 'school'])
        ->whereUuid('escola')->name('school.lesson-reconciliation.index');
    Route::get('/escolas/{escola}/apuracao-aulas/relatorio', [LessonReconciliationController::class, 'schoolReport'])
        ->whereUuid('escola')->name('school.lesson-reconciliation.report');
    Route::get('/escolas/{escola}/turmas/{turma}/grade-semanal', [WeeklyLessonScheduleController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.weekly-schedule.index');
    Route::post('/escolas/{escola}/turmas/{turma}/grade-semanal', [WeeklyLessonScheduleController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.weekly-schedule.store');
    Route::get('/escolas/{escola}/turmas/{turma}/diario', [ClassDiaryController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.diary.index');
    Route::get('/escolas/{escola}/turmas/{turma}/diario/relatorio', [ClassDiaryController::class, 'report'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.diary.report');
    Route::get('/escolas/{escola}/turmas/{turma}/conteudos-ministrados', [LessonRecordController::class, 'report'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.lessons.report');
    Route::get('/escolas/{escola}/turmas/{turma}/chamada', [SchoolAttendanceController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.attendance.index');
    Route::get('/justificativas-faltas', [AbsenceJustificationController::class, 'network'])->name('justifications.network');
    Route::get('/escolas/{escola}/alunos/{aluno}/justificativas-faltas', [AbsenceJustificationController::class, 'index'])
        ->whereUuid('escola')->whereUuid('aluno')->name('school.students.justifications.index');
    Route::post('/escolas/{escola}/alunos/{aluno}/justificativas-faltas', [AbsenceJustificationController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.justifications.store');
    Route::post('/escolas/{escola}/alunos/{aluno}/justificativas-faltas/{justificativa}', [AbsenceJustificationController::class, 'decide'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('justificativa')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.justifications.decide');
    Route::get('/conferencia-chamadas', [AttendanceConferenceController::class, 'network'])->name('attendance-conference.network');
    Route::get('/frequencia-consolidada', [AttendanceConsolidatedController::class, 'network'])->name('attendance-conference.consolidated');
    Route::get('/escolas/{escola}/frequencia-consolidada', [AttendanceConsolidatedController::class, 'school'])
        ->whereUuid('escola')->name('school.attendance-conference.consolidated');
    Route::get('/escolas/{escola}/turmas/{turma}/frequencia-consolidada', [AttendanceConsolidatedController::class, 'classroom'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.attendance-conference.consolidated');
    Route::get('/escolas/{escola}/conferencia-chamadas', [AttendanceConferenceController::class, 'school'])
        ->whereUuid('escola')->name('school.attendance-conference.index');
    Route::get('/escolas/{escola}/turmas/{turma}/conferencia-chamadas', [AttendanceConferenceController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.attendance-conference.index');
    Route::get('/escolas/{escola}/turmas/{turma}/frequencia-mensal', [SchoolMonthlyAttendanceReportController::class, 'index'])
        ->whereUuid('escola')->whereUuid('turma')->name('school.classes.attendance.monthly');
    Route::post('/escolas/{escola}/turmas/{turma}/chamada', [SchoolAttendanceController::class, 'store'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.attendance.store');
    Route::get('/escolas/{escola}/turmas/{turma}/chamada/lista-offline', [OfflineAttendanceController::class, 'roster'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.attendance.roster');
    Route::post('/escolas/{escola}/turmas/{turma}/chamada/sincronizar', [OfflineAttendanceController::class, 'sync'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class)->name('school.classes.attendance.sync');
    Route::get('/diario', [DiaryHomeController::class, 'index'])->name('diary.home');
    Route::get('/diario/gestao', [OfflineDiaryManagementController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('diary.management.index');
    Route::post('/diario/gestao/validade', [OfflineDiaryManagementController::class, 'policy'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('diary.management.policy');
    Route::post('/diario/gestao/aparelhos/{aparelho}/revogar', [OfflineDiaryManagementController::class, 'revokeNetwork'])
        ->whereUuid('aparelho')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('diary.management.revoke-network');
    Route::get('/escolas/{escola}/diario-offline', [OfflineDiaryManagementController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('diary.management.school');
    Route::post('/escolas/{escola}/diario-offline/aparelhos/{aparelho}/revogar', [OfflineDiaryManagementController::class, 'revokeSchool'])
        ->whereUuid('escola')->whereUuid('aparelho')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('diary.management.revoke-school');
    Route::get('/escolas/{escola}/diario-offline/conferencia/{operacao}', [OfflineDiaryManagementController::class, 'review'])
        ->whereUuid('escola')->whereUuid('operacao')->middleware(RequireConfirmedTwoFactor::class)->name('diary.management.review');
    Route::post('/escolas/{escola}/diario-offline/conferencia/{operacao}', [OfflineDiaryManagementController::class, 'resolve'])
        ->whereUuid('escola')->whereUuid('operacao')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('diary.management.resolve');
    Route::get('/diario/reconfirmar', [DiaryHomeController::class, 'reconfirm'])->name('diary.reconfirm');
    Route::get('/diario/aparelhos', [TeacherDeviceController::class, 'index'])
        ->middleware(RequireConfirmedTwoFactor::class)->name('diary.devices.index');
    Route::post('/diario/aparelhos', [TeacherDeviceController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('diary.devices.store');
    Route::post('/diario/aparelhos/{aparelho}/revogar', [TeacherDeviceController::class, 'revoke'])
        ->whereUuid('aparelho')->middleware(RequireConfirmedTwoFactor::class)->name('diary.devices.revoke');
    Route::post('/escolas/{escola}/turmas/{turma}/chamada/corrigir', [SchoolAttendanceController::class, 'correct'])
        ->whereUuid('escola')->whereUuid('turma')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.classes.attendance.correct');
    Route::get('/escolas/{escola}/transporte/rotas', [SchoolTransportRoutesController::class, 'index'])->whereUuid('escola')->name('school.transport.routes.index');
    Route::get('/escolas/{escola}/censo/transporte', [TransportCensusController::class, 'edit'])->whereUuid('escola')->name('school.census.transport.edit');
    Route::put('/escolas/{escola}/censo/transporte', [TransportCensusController::class, 'update'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.census.transport.update');
    Route::get('/escolas/{escola}/matriculas', [SchoolEnrollmentController::class, 'index'])->whereUuid('escola')->name('school.enrollments.index');
    Route::get('/escolas/{escola}/matriculas/ingresso', [ExistingStudentEnrollmentController::class, 'index'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.ingress.index');
    Route::post('/escolas/{escola}/matriculas/ingresso/localizar', [ExistingStudentEnrollmentController::class, 'search'])->whereUuid('escola')->middleware([RequireConfirmedTwoFactor::class, 'throttle:12,1'])->name('school.enrollments.ingress.search');
    Route::post('/escolas/{escola}/matriculas/ingresso', [ExistingStudentEnrollmentController::class, 'store'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.ingress.store');
    Route::get('/escolas/{escola}/matriculas/correcoes', [EnrollmentAdministrativeCorrectionController::class, 'index'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.enrollments.corrections.index');
    Route::post('/escolas/{escola}/matriculas/correcoes/{matricula}', [EnrollmentAdministrativeCorrectionController::class, 'store'])
        ->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.enrollments.corrections.store');
    Route::get('/matriculas/diagnostico', [EnrollmentDiagnosticsController::class, 'network'])->middleware(RequireConfirmedTwoFactor::class)->name('enrollments.diagnostics.network');
    Route::get('/escolas/{escola}/matriculas/diagnostico', [EnrollmentDiagnosticsController::class, 'school'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.diagnostics');
    Route::get('/escolas/{escola}/importacoes/transporte', [ConfirmedTransportImportController::class, 'index'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.imports.transport.index');
    Route::post('/escolas/{escola}/importacoes/transporte/previa', [ConfirmedTransportImportController::class, 'preview'])->whereUuid('escola')->middleware([RequireConfirmedTwoFactor::class, 'throttle:6,1'])->name('school.imports.transport.preview');
    Route::post('/escolas/{escola}/importacoes/transporte/confirmar', [ConfirmedTransportImportController::class, 'confirm'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.imports.transport.confirm');
    Route::get('/escolas/{escola}/importacoes/alunos', [ConfirmedStudentImportController::class, 'index'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.imports.students.index');
    Route::post('/escolas/{escola}/importacoes/alunos/previa', [ConfirmedStudentImportController::class, 'preview'])->whereUuid('escola')->middleware([RequireConfirmedTwoFactor::class, 'throttle:6,1'])->name('school.imports.students.preview');
    Route::post('/escolas/{escola}/importacoes/alunos/confirmar', [ConfirmedStudentImportController::class, 'confirm'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.imports.students.confirm');
    Route::get('/alunos/unificacoes', [StudentMergeController::class, 'index'])->name('students.merges.index');
    Route::get('/alunos/unificacoes/previa', [StudentMergeController::class, 'preview'])->name('students.merges.preview');
    Route::post('/alunos/unificacoes', [StudentMergeController::class, 'store'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('students.merges.store');
    Route::get('/alunos/unificacoes/{unificacao}/desfazer', [StudentMergeController::class, 'revertForm'])->whereUuid('unificacao')->name('students.merges.revert-form');
    Route::post('/alunos/unificacoes/{unificacao}/desfazer', [StudentMergeController::class, 'revert'])->whereUuid('unificacao')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('students.merges.revert');
    Route::get('/alunos/unificacoes/cadastro/{cadastro}', [StudentMergeController::class, 'identity'])->whereUuid('cadastro')->name('students.merges.identity');
    Route::get('/escolas/{escola}/alunos', [SchoolStudentController::class, 'index'])->whereUuid('escola')->name('school.students.index');
    Route::get('/escolas/{escola}/alunos/cep/{cep}', [PostalCodeLookupController::class, 'show'])->whereUuid('escola')->middleware([RequireConfirmedTwoFactor::class, 'throttle:20,1'])->name('school.students.postal.lookup');
    Route::get('/escolas/{escola}/alunos/{aluno}', [SchoolStudentController::class, 'show'])->whereUuid('escola')->whereUuid('aluno')->name('school.students.show');
    // S08: agenda e sessões do AEE, independentes do diário curricular.
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/aee', [SessoesAeeController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->name('school.students.aee.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/aee/oferta', [SessoesAeeController::class, 'offer'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.aee.offer');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/aee/encerrar', [SessoesAeeController::class, 'close'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.aee.close');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/aee/sessao', [SessoesAeeController::class, 'session'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.aee.session');
    Route::get('/escolas/{escola}/sessoes-aee', [SessoesAeeController::class, 'daily'])
        ->whereUuid('escola')->name('school.aee.daily');
    Route::get('/escolas/{escola}/sessoes-aee/imprimir', [SessoesAeeController::class, 'print'])
        ->whereUuid('escola')->name('school.aee.print');

    // S07: apoio funcional e cobertura diária, sem inferir atendimento.
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio', [ApoioEscolarController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->name('school.students.support.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio/necessidade', [ApoioEscolarController::class, 'need'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.support.need');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio/decisao', [ApoioEscolarController::class, 'decision'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.support.decision');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio/atribuicao', [ApoioEscolarController::class, 'assign'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.support.assign');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio/ausencia', [ApoioEscolarController::class, 'absence'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.support.absence');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/apoio/substituicao', [ApoioEscolarController::class, 'substitute'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.support.substitute');
    Route::get('/escolas/{escola}/apoio-escolar', [ApoioEscolarController::class, 'daily'])
        ->whereUuid('escola')->name('school.support.daily');
    Route::get('/escolas/{escola}/apoio-escolar/imprimir', [ApoioEscolarController::class, 'print'])
        ->whereUuid('escola')->name('school.support.print');

    // S06: planejamento pedagógico nominal, isolado da ficha de saúde.
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/planejamento/{tipo}', [PlanoPedagogicoController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->whereIn('tipo', ['estudo-de-caso', 'pei'])->name('school.students.plans.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/planejamento/{tipo}/rascunho', [PlanoPedagogicoController::class, 'draft'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->whereIn('tipo', ['estudo-de-caso', 'pei'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.plans.draft');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/planejamento/{tipo}/vigente', [PlanoPedagogicoController::class, 'activate'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->whereIn('tipo', ['estudo-de-caso', 'pei'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.plans.activate');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/planejamento/{tipo}/encerrar', [PlanoPedagogicoController::class, 'close'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->whereIn('tipo', ['estudo-de-caso', 'pei'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.plans.close');
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/planejamento/{tipo}/imprimir', [PlanoPedagogicoController::class, 'print'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->whereIn('tipo', ['estudo-de-caso', 'pei'])->name('school.students.plans.print');
    Route::get('/escolas/{escola}/alunos/{aluno}/imprimir', [StudentRegistrationPrintController::class, 'configure'])
        ->whereUuid('escola')->whereUuid('aluno')->name('school.students.print.configure');
    Route::post('/escolas/{escola}/alunos/{aluno}/imprimir', [StudentRegistrationPrintController::class, 'preview'])
        ->whereUuid('escola')->whereUuid('aluno')->name('school.students.print.preview');

    // EJA03: decisão acadêmica da conclusão da EJA, sem emissão de certificado.
    Route::get('/escolas/{escola}/eja/conclusao', [EjaCompletionController::class, 'index'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.eja-completion.index');
    Route::get('/escolas/{escola}/eja/conclusao/{matricula}', [EjaCompletionController::class, 'show'])->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.eja-completion.show');
    Route::post('/escolas/{escola}/eja/conclusao/{matricula}', [EjaCompletionController::class, 'store'])->whereUuid('escola')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.eja-completion.store');

    // Emissão, impressão e revogação ficam restritas à gestão da escola.
    Route::get('/escolas/{escola}/certificados', [CompletionCertificateController::class, 'index'])->whereUuid('escola')->name('school.certificates.index');
    Route::get('/escolas/{escola}/alunos/{aluno}/certificados', [CompletionCertificateController::class, 'create'])->whereUuid('escola')->whereUuid('aluno')->name('school.students.certificates.create');
    Route::post('/escolas/{escola}/alunos/{aluno}/certificados', [CompletionCertificateController::class, 'store'])->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.certificates.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/certificados/{documento}', [CompletionCertificateController::class, 'show'])->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')->name('school.students.certificates.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/certificados/{documento}/revogar', [CompletionCertificateController::class, 'revoke'])->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.certificates.revoke');
    Route::get('/escolas/{escola}/matriculas/ficha-em-branco', [CompletionCertificateController::class, 'blank'])->whereUuid('escola')->name('school.enrollments.blank');

    Route::get('/escolas/{escola}/alunos/{aluno}/declaracoes/nova', [EnrollmentDeclarationController::class, 'create'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.declarations.create');
    Route::post('/escolas/{escola}/alunos/{aluno}/declaracoes', [EnrollmentDeclarationController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.declarations.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/declaracoes/{documento}', [EnrollmentDeclarationController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')->name('school.students.declarations.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/declaracoes/{documento}/revogar', [EnrollmentDeclarationController::class, 'revoke'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.declarations.revoke');

    // Histórico escolar com anos anteriores digitados e snapshot verificável.
    Route::get('/escolas/{escola}/alunos/{aluno}/acervo', [ArchiveConsultaController::class, 'index'])
        ->whereUuid('escola')->whereUuid('aluno')
        ->middleware(RequireConfirmedTwoFactor::class.':confirmado,'.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.archive.index');
    Route::get('/escolas/{escola}/alunos/{aluno}/acervo/versoes/{versao}/original', [ArchiveConsultaController::class, 'original'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('versao')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.archive.original');
    Route::get('/escolas/{escola}/alunos/{aluno}/acervo/receber', [ArchiveReceiptController::class, 'create'])
        ->whereUuid('escola')->whereUuid('aluno')
        ->middleware(RequireConfirmedTwoFactor::class.':confirmado,'.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.archive.create');
    Route::post('/escolas/{escola}/alunos/{aluno}/acervo/receber', [ArchiveReceiptController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.students.archive.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/historico-escolar', [SchoolTranscriptController::class, 'index'])
        ->whereUuid('escola')->whereUuid('aluno')->name('school.students.transcripts.index');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/anteriores', [SchoolTranscriptController::class, 'savePrevious'])
        ->whereUuid('escola')->whereUuid('aluno')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.previous.save');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/anteriores/{registro}/excluir', [SchoolTranscriptController::class, 'archivePrevious'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('registro')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.previous.archive');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/anteriores/{registro}/confirmar', [SchoolTranscriptController::class, 'confirmPrevious'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('registro')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.previous.confirm');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/emitir', [SchoolTranscriptController::class, 'issue'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.issue');
    Route::get('/escolas/{escola}/alunos/{aluno}/historico-escolar/documentos/{documento}', [SchoolTranscriptController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')
        ->name('school.students.transcripts.show');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/documentos/{documento}/retificar', [SchoolTranscriptController::class, 'issue'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.rectify');
    Route::post('/escolas/{escola}/alunos/{aluno}/historico-escolar/documentos/{documento}/revogar', [SchoolTranscriptController::class, 'revoke'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('documento')
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.transcripts.revoke');

    // Responsáveis: cadastro municipal, vínculo por aluno e gravação protegida pelo segundo fator.
    Route::get('/escolas/{escola}/alunos/{aluno}/responsaveis/novo', [GuardianController::class, 'create'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.guardians.create');
    Route::post('/escolas/{escola}/alunos/{aluno}/responsaveis', [GuardianController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.guardians.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/responsaveis/{vinculo}/editar', [GuardianController::class, 'edit'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('vinculo')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.guardians.edit');
    Route::put('/escolas/{escola}/alunos/{aluno}/responsaveis/{vinculo}', [GuardianController::class, 'update'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('vinculo')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.guardians.update');

    // Desvincular não apaga o responsável municipal; exige uma confirmação recente do segundo fator.
    Route::get('/escolas/{escola}/alunos/{aluno}/responsaveis/{vinculo}/desvincular', [GuardianController::class, 'unlinkForm'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('vinculo')->name('school.students.guardians.unlink.form');
    Route::post('/escolas/{escola}/alunos/{aluno}/responsaveis/{vinculo}/desvincular', [GuardianController::class, 'unlink'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('vinculo')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.guardians.unlink');

    // Localização no mapa (residência do aluno e escola): só quem gere a escola; gravação com segundo fator.
    Route::get('/escolas/{escola}/localizacao', [GeoLocationController::class, 'editSchool'])->whereUuid('escola')->name('schools.geo.edit');
    Route::get('/escolas/{escola}/localizacao/endereco', [GeoLocationController::class, 'reverseSchool'])->whereUuid('escola')->middleware('throttle:20,1')->name('schools.geo.reverse');
    Route::post('/escolas/{escola}/localizacao', [GeoLocationController::class, 'updateSchool'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('schools.geo.update');
    Route::get('/escolas/{escola}/alunos/{aluno}/localizacao', [GeoLocationController::class, 'editStudent'])->whereUuid('escola')->whereUuid('aluno')->name('school.students.geo.edit');
    Route::post('/escolas/{escola}/alunos/{aluno}/localizacao', [GeoLocationController::class, 'updateStudent'])->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.geo.update');

    // Saída de alunos (portão): consulta da escola basta; registra a quem o aluno foi entregue.
    Route::get('/escolas/{escola}/movimentacao-de-alunos', [StudentMovementReportController::class, 'school'])->whereUuid('escola')->name('school.movements.index');
    Route::get('/escolas/{escola}/saida', [StudentExitController::class, 'index'])->whereUuid('escola')->name('school.exits.index');
    Route::post('/escolas/{escola}/saida/{aluno}', [StudentExitController::class, 'store'])->whereUuid('escola')->whereUuid('aluno')->name('school.exits.store');
    // Ficha de saúde: gestão vê e edita (2FA); quem consulta vê só alertas graves na ficha e na chamada.
    Route::get('/escolas/{escola}/alunos/{aluno}/avaliacoes/{matricula}', [AssessmentRecordsController::class, 'index'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->name('school.students.assessment-records.index');
    Route::post('/escolas/{escola}/alunos/{aluno}/avaliacoes/{matricula}', [AssessmentRecordsController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.assessment-records.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/boletim', [StudentReportCardController::class, 'show'])
        ->whereUuid('escola')->whereUuid('aluno')->name('school.students.report-card.show');
    // Dados do aluno para o Censo (registro 30): mesmo acesso do cadastro do aluno.
    Route::get('/escolas/{escola}/alunos/{aluno}/censo', [StudentCensusController::class, 'edit'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.census.edit');
    Route::put('/escolas/{escola}/alunos/{aluno}/censo', [StudentCensusController::class, 'update'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.census.update');
    // Educação especial e AEE (Censo): mesmo acesso da ficha de saúde.
    Route::get('/educacao-especial/indicadores', [EducacaoEspecialIndicadoresController::class, 'network'])
        ->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('special-education.indicators');
    Route::get('/escolas/{escola}/educacao-especial/indicadores', [EducacaoEspecialIndicadoresController::class, 'school'])
        ->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT.','.RequireConfirmedTwoFactor::WITHOUT_BYPASS)->name('school.special-education.indicators');
    Route::get('/escolas/{escola}/alunos/{aluno}/educacao-especial', [StudentSpecialEducationController::class, 'edit'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.special-education.edit');
    Route::post('/escolas/{escola}/alunos/{aluno}/educacao-especial', [StudentSpecialEducationController::class, 'update'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)
        ->name('school.students.special-education.update');
    Route::get(
        '/escolas/{escola}/alunos/{aluno}/cadastro-social',
        [StudentSocialBenefitController::class, 'edit'],
    )
        ->whereUuid('escola')
        ->whereUuid('aluno')
        ->middleware(
            RequireConfirmedTwoFactor::class
            .':'.RequireConfirmedTwoFactor::RECENT
            .','.RequireConfirmedTwoFactor::WITHOUT_BYPASS
        )
        ->name('school.students.social-benefits.edit');

    Route::post(
        '/escolas/{escola}/alunos/{aluno}/cadastro-social',
        [StudentSocialBenefitController::class, 'update'],
    )
        ->whereUuid('escola')
        ->whereUuid('aluno')
        ->middleware(
            RequireConfirmedTwoFactor::class
            .':'.RequireConfirmedTwoFactor::RECENT
            .','.RequireConfirmedTwoFactor::WITHOUT_BYPASS
        )
        ->name('school.students.social-benefits.update');
    Route::get('/escolas/{escola}/alunos/{aluno}/saude', [StudentHealthController::class, 'edit'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.health.edit');
    Route::post('/escolas/{escola}/alunos/{aluno}/saude', [StudentHealthController::class, 'updateProfile'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.health.update');
    Route::post('/escolas/{escola}/alunos/{aluno}/saude/alertas', [StudentHealthController::class, 'storeAlert'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.health.alerts.store');
    Route::post('/escolas/{escola}/alunos/{aluno}/saude/alertas/{alerta}/remover', [StudentHealthController::class, 'destroyAlert'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('alerta')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.health.alerts.destroy');
    Route::post('/escolas/{escola}/saida/registro/{saida}/desfazer', [StudentExitController::class, 'cancel'])->whereUuid('escola')->whereUuid('saida')->name('school.exits.cancel');

    // Foto de identificação: consulta com a permissão da escola; envio e remoção com segundo fator.
    Route::get('/escolas/{escola}/fotos/{tipo}/{id}', [IdentificationPhotoController::class, 'show'])
        ->whereUuid('escola')->whereIn('tipo', IdentificationPhotoController::TYPES)->whereUuid('id')->name('school.photos.show');
    Route::post('/escolas/{escola}/fotos/{tipo}/{id}', [IdentificationPhotoController::class, 'update'])
        ->whereUuid('escola')->whereIn('tipo', IdentificationPhotoController::TYPES)->whereUuid('id')->middleware(RequireConfirmedTwoFactor::class)->name('school.photos.update');
    Route::post('/escolas/{escola}/fotos/{tipo}/{id}/remover', [IdentificationPhotoController::class, 'destroy'])
        ->whereUuid('escola')->whereIn('tipo', IdentificationPhotoController::TYPES)->whereUuid('id')->middleware(RequireConfirmedTwoFactor::class)->name('school.photos.destroy');

    // Restrições independentes do vínculo familiar, com gestão restrita e 2FA recente.
    Route::get('/escolas/{escola}/alunos/{aluno}/restricoes-retirada', [StudentPickupRestrictionController::class, 'index'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.pickup-restrictions.index');
    Route::post('/escolas/{escola}/alunos/{aluno}/restricoes-retirada', [StudentPickupRestrictionController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.pickup-restrictions.store');
    Route::post('/escolas/{escola}/alunos/{aluno}/restricoes-retirada/{restricao}/conferir', [StudentPickupRestrictionController::class, 'verifyCandidate'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('restricao')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.pickup-restrictions.verify');
    Route::post('/escolas/{escola}/alunos/{aluno}/restricoes-retirada/{restricao}/limpar-conferencias', [StudentPickupRestrictionController::class, 'clearCandidates'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('restricao')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.pickup-restrictions.clear');
    Route::post('/escolas/{escola}/alunos/{aluno}/restricoes-retirada/{restricao}/encerrar', [StudentPickupRestrictionController::class, 'close'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('restricao')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.pickup-restrictions.close');

    // Pessoas adicionais para retirada: responsáveis vinculados, ressalvadas restrições.
    Route::get('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas/nova', [StudentPickupAuthorizationController::class, 'create'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.pickups.create');
    Route::post('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas', [StudentPickupAuthorizationController::class, 'store'])
        ->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.pickups.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas/{autorizacao}/editar', [StudentPickupAuthorizationController::class, 'edit'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('autorizacao')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.pickups.edit');
    Route::put('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas/{autorizacao}', [StudentPickupAuthorizationController::class, 'update'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('autorizacao')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.pickups.update');
    Route::get('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas/{autorizacao}/remover', [StudentPickupAuthorizationController::class, 'removeForm'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('autorizacao')->name('school.students.pickups.remove.form');
    Route::post('/escolas/{escola}/alunos/{aluno}/pessoas-autorizadas/{autorizacao}/remover', [StudentPickupAuthorizationController::class, 'remove'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('autorizacao')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.students.pickups.remove');

    // Gravação: permissão de gestão na escola (no controlador) e segundo fator confirmado.
    Route::get('/escolas/{escola}/alunos/novo', [StudentRecordController::class, 'create'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.create');
    Route::post('/escolas/{escola}/alunos', [StudentRecordController::class, 'store'])->whereUuid('escola')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.store');
    Route::get('/escolas/{escola}/alunos/{aluno}/editar', [StudentRecordController::class, 'edit'])->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.edit');
    Route::put('/escolas/{escola}/alunos/{aluno}', [StudentRecordController::class, 'update'])->whereUuid('escola')->whereUuid('aluno')->middleware(RequireConfirmedTwoFactor::class)->name('school.students.update');

    // Movimentações são confirmadas em GET e gravadas somente com segundo fator.
    // A exclusão de cadastro é ação delicada: pede o código digitado nos últimos 15 minutos.
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/transferir', [EnrollmentMovementController::class, 'transferForm'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.transfer.form');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/transferir', [EnrollmentMovementController::class, 'transfer'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.transfer');
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/encerrar', [EnrollmentMovementController::class, 'endForm'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.end.form');
    Route::post('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/encerrar', [EnrollmentMovementController::class, 'end'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class)->name('school.enrollments.end');
    Route::get('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/excluir-cadastro', [EnrollmentMovementController::class, 'deleteForm'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.enrollments.delete-registration.form');
    Route::delete('/escolas/{escola}/alunos/{aluno}/matriculas/{matricula}/excluir-cadastro', [EnrollmentMovementController::class, 'deleteRegistration'])
        ->whereUuid('escola')->whereUuid('aluno')->whereUuid('matricula')->middleware(RequireConfirmedTwoFactor::class.':'.RequireConfirmedTwoFactor::RECENT)->name('school.enrollments.delete-registration');
});
