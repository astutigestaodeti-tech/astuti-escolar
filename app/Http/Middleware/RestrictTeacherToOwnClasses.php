<?php

namespace App\Http\Middleware;

use App\Auth\TeacherClassScope;
use App\Http\Controllers\OfflineAttendanceController;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Barreira única para o perfil só de professor: nas telas e ações de uma escola que
 * apontam para uma turma, um aluno ou uma matrícula, só passa o que é das turmas
 * atribuídas a ele. As regras de cada tela continuam valendo depois desta.
 */
class RestrictTeacherToOwnClasses
{
    public function __construct(private readonly TeacherClassScope $scope) {}

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        // A sincronização da chamada sem conexão já confere a atribuição no dia de cada operação
        // e registra a recusa para auditoria; a barreira aqui apagaria esse registro.
        if ($route?->getActionName() === OfflineAttendanceController::class.'@sync') {
            return $next($request);
        }
        $schoolId = $route?->parameter('escola');
        // Só identificadores válidos; os demais seguem para a tela, que responde "não encontrado".
        $uuid = fn (mixed $value): ?string => is_string($value) && Str::isUuid($value) ? $value : null;
        $classId = $uuid($route?->parameter('turma'));
        $studentId = $uuid($route?->parameter('aluno'));
        $enrollmentId = $uuid($route?->parameter('matricula'));
        $user = $request->user();
        $municipality = $request->attributes->get('astuti.municipality');

        if (! is_string($schoolId) || ! Str::isUuid($schoolId) || $user === null || ! $municipality instanceof Municipality
            || (! is_string($classId) && ! is_string($studentId) && ! is_string($enrollmentId))
            || ! $this->scope->isTeacherOnly($user, $municipality)) {
            return $next($request);
        }

        $school = School::query()->find($schoolId);
        if ($school === null) {
            return $next($request);
        }

        $allowed = (! is_string($classId) || $this->scope->mayOpenClass($user, $municipality, $school, $classId))
            && (! is_string($studentId) || $this->scope->mayOpenStudent($user, $municipality, $school, $studentId))
            && (! is_string($enrollmentId) || $this->scope->mayOpenEnrollment($user, $municipality, $school, $enrollmentId));
        if (! $allowed) {
            // Chamada sem conexão e outras chamadas do aparelho esperam resposta em JSON.
            abort_if($request->expectsJson(), response()->json([
                'status' => 'refused', 'message' => 'Esta turma não está atribuída a você.',
            ], 403));
            // O acervo responde 404 a toda negativa, para não revelar se o documento existe.
            abort($request->routeIs('school.students.archive.index', 'school.students.archive.original') ? 404 : 403);
        }

        return $next($request);
    }
}
