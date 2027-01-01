<?php

namespace App\Http\Middleware;

use App\Auth\TeacherClassScope;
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

        abort_if(is_string($classId) && ! $this->scope->mayOpenClass($user, $municipality, $school, $classId), 403);
        abort_if(is_string($studentId) && ! $this->scope->mayOpenStudent($user, $municipality, $school, $studentId), 403);
        abort_if(is_string($enrollmentId) && ! $this->scope->mayOpenEnrollment($user, $municipality, $school, $enrollmentId), 403);

        return $next($request);
    }
}
