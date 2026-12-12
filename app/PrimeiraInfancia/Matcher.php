<?php

namespace App\PrimeiraInfancia;

use App\Models\Tenant\Student;
use App\Models\Tenant\WaitlistRequest;
use Illuminate\Support\Facades\DB;

final class Matcher
{
    public const LABELS = [
        'name_exact' => 'Nome normalizado igual',
        'name_similar' => 'Nome semelhante',
        'birth_exact' => 'Nascimento igual',
        'birth_swapped' => 'Possível troca de dia e mês',
        'guardian_exact' => 'Responsável com nome igual',
        'guardian_similar' => 'Responsável com nome semelhante',
        'active_enrollment' => 'Matrícula ativa no ano de referência',
        'open_waitlist' => 'Pedido aberto na fila do ano de ingresso',
        'ambiguous' => 'Há outra correspondência próxima',
    ];

    public function score(array $row, string $name, string $birth, string $guardian): ?array
    {
        $criteria = [];
        $score = 0;
        $nameScore = Identity::similarity(Identity::name($row['nome_crianca']), Identity::name($name));
        if ($nameScore === 1.0) {
            $score += 45;
            $criteria[] = 'name_exact';
        } elseif ($nameScore >= 0.85) {
            $score += $nameScore >= 0.92 ? 35 : 20;
            $criteria[] = 'name_similar';
        }
        if ($birth === $row['data_nascimento']) {
            $score += 35;
            $criteria[] = 'birth_exact';
        } elseif ($birth === self::swapped($row['data_nascimento'])) {
            $score += 15;
            $criteria[] = 'birth_swapped';
        }
        $guardianScore = Identity::similarity(Identity::name($row['responsavel']), Identity::name($guardian));
        if ($guardianScore === 1.0) {
            $score += 20;
            $criteria[] = 'guardian_exact';
        } elseif ($guardianScore >= 0.92) {
            $score += 15;
            $criteria[] = 'guardian_similar';
        }
        if ($score < 50 || $nameScore < 0.85) {
            return null;
        }
        $high = $birth === $row['data_nascimento'] && $nameScore >= 0.92
            && $guardianScore >= 0.92 && $score >= 90;

        return ['score' => min(100, $score), 'confidence' => $high ? 'high' : 'possible', 'criteria' => $criteria];
    }

    public static function swapped(string $birth): ?string
    {
        $date = Intake::date($birth);
        if ($date === null || $date->day === $date->month || ! checkdate($date->day, $date->month, $date->year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $date->year, $date->day, $date->month);
    }

    public function find(array $row, array $dates): array
    {
        $db = DB::connection('tenant');
        $births = array_values(array_filter([$row['data_nascimento'], self::swapped($row['data_nascimento'])]));
        $year = (int) substr($dates['reference_month'], 0, 4);
        $today = today('America/Sao_Paulo')->toDateString();
        // BOLSA02 não fornece HMAC: não ler nem decifrar NIS escolar neste PR.
        $matches = [];
        $students = Student::query()->whereIn('birth_date', $births)
            ->with(['primaryGuardianLink:id,student_id,guardian_id', 'primaryGuardianLink.guardian:id,full_name'])->get(['id', 'full_name', 'birth_date']);
        foreach ($students as $student) {
            $score = $this->score($row, $student->full_name, $student->birth_date?->toDateString() ?? '',
                $student->primaryGuardianLink?->guardian?->full_name ?? '');
            if ($score === null) {
                continue;
            }
            $enrollments = $db->table('student_enrollments as e')->join('school_years as y', 'y.id', '=', 'e.school_year_id')
                ->join('schools as s', 's.id', '=', 'e.school_id')
                ->where('e.student_id', $student->id)->where('y.year', $year)->where('e.status', 'active')
                ->whereNull('e.deleted_at')->whereNull('s.deleted_at')->where('s.status', 'active')
                ->where(fn ($q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $today))
                ->where(fn ($q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>=', $today))
                ->orderBy('e.id')->limit(2)->pluck('e.id');
            $enrollment = $enrollments->count() === 1 ? $enrollments->first() : null;
            if ($enrollment !== null) {
                $score['criteria'][] = 'active_enrollment';
            } elseif ($enrollments->count() > 1) {
                $score['confidence'] = 'possible';
                $score['criteria'][] = 'ambiguous';
            }
            $matches[] = $score + ['kind' => 'student', 'student_id' => $student->id, 'enrollment_id' => $enrollment, 'waitlist_request_id' => null];
        }
        $queue = WaitlistRequest::query()->where('intake_year', $year)->whereIn('status', ['aguardando', 'convocado'])
            ->whereIn('birth_date', $births)->get(['id', 'child_name', 'birth_date', 'guardian_name']);
        foreach ($queue as $request) {
            $score = $this->score($row, $request->child_name, $request->birth_date->toDateString(), $request->guardian_name ?? '');
            if ($score !== null) {
                $score['criteria'][] = 'open_waitlist';
                $matches[] = $score + ['kind' => 'waitlist', 'student_id' => null, 'enrollment_id' => null, 'waitlist_request_id' => $request->id];
            }
        }
        usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']
            ?: strcmp((string) ($a['student_id'] ?? $a['waitlist_request_id']), (string) ($b['student_id'] ?? $b['waitlist_request_id'])));
        foreach ($matches as $i => &$match) {
            foreach ($matches as $j => $other) {
                if ($i !== $j && $match['kind'] === $other['kind'] && abs($match['score'] - $other['score']) <= 8) {
                    $match['confidence'] = 'possible';
                    $match['criteria'][] = 'ambiguous';
                    break;
                }
            }
        }
        unset($match);

        return $matches === [] ? [[
            'kind' => 'none', 'student_id' => null, 'enrollment_id' => null, 'waitlist_request_id' => null,
            'score' => 0, 'confidence' => 'none', 'criteria' => [],
        ]] : array_slice($matches, 0, 10);
    }
}
