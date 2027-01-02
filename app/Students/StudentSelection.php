<?php

namespace App\Students;

use App\Academics\SchoolYearReference;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

final class StudentSelection
{
    public const TRANSPORT_FILTERS = [
        'usa' => ['status' => 'active', 'label' => 'Usa transporte'],
        'nao_solicitado' => ['status' => 'not_requested', 'label' => 'Não solicitado'],
        'cancelado' => ['status' => 'cancelled', 'label' => 'Cancelado'],
        'sem_informacao' => ['status' => null, 'label' => 'Sem informação'],
        'adaptado' => ['status' => null, 'label' => 'Veículo adaptado'],
    ];

    public static function query(School $school, string $search = ''): Builder
    {
        $query = Student::query()->whereHas('enrollments', fn (Builder $q) => self::activeHere($q, $school));
        if ($search !== '') {
            StudentSearch::apply($query, $search);
        }

        return $query;
    }

    public static function activeHere(Builder|Relation $query, School $school): void
    {
        $query->where('school_id', $school->id)->where('status', 'active');
    }

    /**
     * Uma só matrícula por aluno nesta escola: a do ano de referência (a mesma
     * regra de todas as telas) ou, sem ela, a ativa do ano mais recente. Evita
     * contar o aluno duas vezes quando o ano anterior ainda não foi encerrado e
     * ele já tem a matrícula do ano seguinte.
     */
    public static function currentHere(Builder|Relation $query, School $school): void
    {
        $query->where('school_id', $school->id)->where('status', 'active')
            ->whereIn('id', self::currentIds($school));
    }

    /** Consulta dos ids dessas matrículas, para usar em junções. */
    public static function currentIds(School $school): \Illuminate\Database\Query\Builder
    {
        $reference = SchoolYearReference::current()->year?->id;

        return DB::connection('tenant')->query()->fromSub(
            DB::connection('tenant')->table('student_enrollments as e')
                ->join('school_years as y', 'y.id', '=', 'e.school_year_id')
                ->where('e.school_id', $school->id)->where('e.status', 'active')->whereNull('e.deleted_at')
                ->selectRaw('DISTINCT ON (e.student_id) e.id')
                ->orderBy('e.student_id')
                ->orderByRaw('(e.school_year_id = ?::uuid) DESC', [$reference])
                ->orderByDesc('y.year')->orderBy('e.id'), 'atual')->select('atual.id');
    }

    public static function filterTransport(Builder $query, School $school, string $transport): void
    {
        if ($transport === '') {
            return;
        }
        $query->whereHas('enrollments', fn (Builder $enrollments) => self::matchingTransport($enrollments, $school, $transport));
    }

    /** A linha exibida deve vir de um vínculo que satisfaça o mesmo filtro. */
    public static function matchingTransport(Builder|Relation $enrollments, School $school, string $transport): void
    {
        self::currentHere($enrollments, $school);
        if ($transport === '') {
            return;
        }

        $status = self::TRANSPORT_FILTERS[$transport]['status'];
        if ($transport === 'adaptado') {
            $enrollments->where('transport_adapted_vehicle', true);
        } elseif ($status === null) {
            $enrollments->whereNull('transport_status');
        } else {
            $enrollments->where('transport_status', $status);
        }
    }

    public static function ordered(Builder $query, string $direction = 'asc'): Builder
    {
        return $query->orderBy('students.full_name', $direction)->orderBy('students.id', $direction);
    }
}
