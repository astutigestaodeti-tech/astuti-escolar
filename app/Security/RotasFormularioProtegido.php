<?php

namespace App\Security;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * Telas cujos formulários nunca podem ficar na sessão nem em cache:
 * documentos profissionais, catálogo técnico e orientações individuais do PNAE.
 * Cada rota aponta para a tela de retorno após o desafio de 2FA.
 * Centralizado aqui para TwoFactorSession e SecurityHeaders não
 * acumularem listas próprias a cada tela nova.
 */
final class RotasFormularioProtegido
{
    private const ROTAS = [
        'primeira-infancia.index' => 'primeira-infancia.index',
        'primeira-infancia.create' => 'primeira-infancia.create',
        'primeira-infancia.template' => 'primeira-infancia.create',
        'primeira-infancia.preview' => 'primeira-infancia.create',
        'primeira-infancia.store' => 'primeira-infancia.create',
        'primeira-infancia.batch' => 'primeira-infancia.index',
        'primeira-infancia.show' => 'primeira-infancia.index',
        'primeira-infancia.refresh' => 'primeira-infancia.index',
        'primeira-infancia.decide' => 'primeira-infancia.index',
        'primeira-infancia.contact' => 'primeira-infancia.index',
        'primeira-infancia.feedback' => 'primeira-infancia.index',
        'primeira-infancia.print.referral' => 'primeira-infancia.index',
        'primeira-infancia.print.batch' => 'primeira-infancia.index',
        'primeira-infancia.queue.create' => 'primeira-infancia.index',
        'primeira-infancia.queue.store' => 'primeira-infancia.index',
        'school.students.social-benefits.edit' => 'school.students.social-benefits.edit',
        'school.students.social-benefits.update' => 'school.students.social-benefits.edit',
        'students.merges.index' => 'students.merges.index',
        'students.merges.preview' => 'students.merges.index',
        'students.merges.store' => 'students.merges.index',
        'students.merges.revert-form' => 'students.merges.index',
        'students.merges.revert' => 'students.merges.index',
        'students.merges.identity' => 'students.merges.index',
        'school.eja-completion.index' => 'school.eja-completion.index',
        'school.eja-completion.show' => 'school.eja-completion.index',
        'school.eja-completion.store' => 'school.eja-completion.index',
        'school.certificates.index' => 'school.certificates.index',
        'school.students.certificates.create' => 'school.certificates.index',
        'school.students.certificates.store' => 'school.certificates.index',
        'school.students.certificates.show' => 'school.certificates.index',
        'school.students.certificates.revoke' => 'school.certificates.index',
        'school.enrollments.blank' => 'school.enrollments.blank',
        'academic.launch-windows.index' => 'academic.launch-windows.index',
        'academic.launch-windows.store' => 'academic.launch-windows.index',
        'school.launch-windows.index' => 'school.launch-windows.index',
        'meals.nutritionists.index' => 'meals.nutritionists.index',
        'meals.nutritionists.store' => 'meals.nutritionists.index',
        'meals.nutritionists.close-form' => 'meals.nutritionists.index',
        'meals.nutritionists.close' => 'meals.nutritionists.index',
        'meals.versioned.index' => 'meals.versioned.index',
        'meals.versioned.week' => 'meals.versioned.week',
        'meals.versioned.genre' => 'meals.versioned.index',
        'meals.versioned.recipe' => 'meals.versioned.index',
        'meals.versioned.recipe.save' => 'meals.versioned.index',
        'meals.versioned.recipe.publish' => 'meals.versioned.index',
        'meals.versioned.menu' => 'meals.versioned.index',
        'meals.versioned.menu.save' => 'meals.versioned.index',
        'meals.versioned.menu.publish' => 'meals.versioned.index',
        'school.meals.versioned.index' => 'school.meals.versioned.index',
        'school.meals.versioned.exception' => 'school.meals.versioned.index',
        'school.meals.versioned.confirm' => 'school.meals.versioned.index',
        'meals.execution.index' => 'meals.execution.index',
        'school.meals.execution.index' => 'school.meals.execution.index',
        'school.meals.execution.store' => 'school.meals.execution.index',
        'school.meals.execution.revise' => 'school.meals.execution.index',
        'meals.nutritionist.index' => 'meals.nutritionist.index',
        'meals.catalog.index' => 'meals.nutritionist.index',
        'meals.catalog.show' => 'meals.nutritionist.index',
        'meals.catalog.create' => 'meals.nutritionist.index',
        'meals.catalog.item' => 'meals.nutritionist.index',
        'meals.catalog.publish' => 'meals.nutritionist.index',
        'school.meals.orientations.index' => 'school.meals.orientations.index',
        'school.meals.orientations.select' => 'school.meals.orientations.index',
        'school.meals.orientations.search' => 'school.meals.orientations.index',
        'school.meals.orientations.create' => 'school.meals.orientations.index',
        'school.meals.orientations.store' => 'school.meals.orientations.index',
        'school.meals.orientations.show' => 'school.meals.orientations.index',
        'school.meals.orientations.close' => 'school.meals.orientations.index',
        'meals.confirmation.index' => 'meals.nutritionist.index',
        'meals.confirmation.show' => 'meals.nutritionist.index',
        'meals.confirmation.store' => 'meals.nutritionist.index',
        'school.opinions.index' => 'school.opinions.index',
        'school.classes.opinions.index' => 'school.classes.opinions.index',
        'school.classes.opinions.store' => 'school.classes.opinions.index',
        'school.literacy.classroom' => 'school.literacy.classroom',
        'school.literacy.versioned.store' => 'school.literacy.classroom',
        'school.literacy.versioned.revise' => 'school.literacy.classroom',
        'school.active-search.episodes.index' => 'school.active-search.episodes.index',
        'school.active-search.episodes.print' => 'school.active-search.episodes.index',
        'school.students.episodes.show' => 'school.students.episodes.show',
        'school.students.episodes.open' => 'school.students.episodes.show',
        'school.students.episodes.transition' => 'school.students.episodes.show',
        'school.students.episodes.replaceResponsible' => 'school.students.episodes.show',
        'school.students.episodes.reviseAction' => 'school.students.episodes.show',
        'school.students.episodes.close' => 'school.students.episodes.show',
        'school.students.aee.show' => 'school.students.aee.show',
        'school.students.aee.offer' => 'school.students.aee.show',
        'school.students.aee.close' => 'school.students.aee.show',
        'school.students.aee.session' => 'school.aee.daily',
        'school.aee.daily' => 'school.aee.daily',
        'school.aee.print' => 'school.aee.daily',
        'school.students.support.show' => 'school.students.support.show',
        'school.students.support.need' => 'school.students.support.show',
        'school.students.support.decision' => 'school.students.support.show',
        'school.students.support.assign' => 'school.students.support.show',
        'school.students.support.absence' => 'school.support.daily',
        'school.students.support.substitute' => 'school.support.daily',
        'school.support.daily' => 'school.support.daily',
        'school.support.print' => 'school.support.daily',
        'school.students.plans.show' => 'school.students.plans.show',
        'school.students.plans.draft' => 'school.students.plans.show',
        'school.students.plans.activate' => 'school.students.plans.show',
        'school.students.plans.close' => 'school.students.plans.show',
        'school.students.plans.print' => 'school.students.plans.show',
        'literacy.rubrics.index' => 'literacy.rubrics.index',
        'literacy.rubrics.create' => 'literacy.rubrics.index',
        'literacy.rubrics.show' => 'literacy.rubrics.index',
        'literacy.rubrics.level' => 'literacy.rubrics.index',
        'literacy.rubrics.publish' => 'literacy.rubrics.index',
    ];

    private const RETORNOS = [
        'academic.assessment-policy.store' => 'academic.assessment-policy.index',
        'school.classes.grades.store' => 'school.classes.grades.index',
        'school.classes.grades.correct' => 'school.classes.grades.index',
        'academic.curriculum-matrix.store' => 'academic.curriculum-matrix.index',
        'academic.periods.close' => 'academic.periods.index',
        'academic.grade-parameters.update' => 'academic.periods.index',
    ];

    public static function protegida(Request $request): bool
    {
        return self::retorno($request) !== null;
    }

    /** Nome da rota de retorno após o desafio, ou null se a rota não é protegida. */
    public static function retorno(Request $request): ?string
    {
        $name = $request->route()?->getName();

        return is_string($name) ? (self::ROTAS[$name] ?? null) : null;
    }

    /** Retorno de confirmação recente, sem alterar a política LGPD do mapa antigo. */
    public static function urlRetomada(Request $request): ?string
    {
        $target = self::RETORNOS[$request->route()?->getName()] ?? null;
        if ($target === null) {
            return self::urlRetorno($request);
        }
        $params = array_intersect_key($request->route()->parameters(),
            array_flip(app(Router::class)->getRoutes()->getByName($target)->parameterNames()));

        return route($target, $params, absolute: false);
    }

    /** Destino GET fixo, sem query, matrícula ou orientação no retorno. */
    public static function urlRetorno(Request $request): ?string
    {
        $name = self::retorno($request);
        if ($name === null) {
            return null;
        }

        $params = ['municipio' => $request->route('municipio')];
        if (is_string($request->route('escola'))) {
            $params['escola'] = $request->route('escola');
        }

        if (is_string($request->route('turma'))) {
            $params['turma'] = $request->route('turma');
        }

        // BOLSA02: retorno fixo à ficha social mascarada.
        // Nunca preservar NIS, indicador de benefício ou query de revelação.
        if ($name === 'school.students.social-benefits.edit') {
            $params['aluno'] = $request->route('aluno');
        }
        // S06 retorna ao vínculo e tipo da própria rota, nunca a query,
        // Referer ou conteúdo do formulário. Não alterar os retornos antigos.
        if ($name === 'school.students.plans.show') {
            foreach (['aluno', 'matricula', 'tipo'] as $key) {
                $params[$key] = $request->route($key);
            }
        }

        // S07: retorno fixo à ficha do vínculo, ou à cobertura diária da escola.
        if (in_array($name, ['school.students.support.show', 'school.students.aee.show', 'school.students.episodes.show'], true)) {
            foreach (['aluno', 'matricula'] as $key) {
                $params[$key] = $request->route($key);
            }
        }

        if (in_array($name, ['academic.launch-windows.index', 'school.launch-windows.index'], true)) {
            $params['ano'] = $request->route('ano');
        }

        return route($name, $params, absolute: false);
    }
}
