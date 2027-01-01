<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\Models\Platform\Municipality;
use App\Models\Tenant\Student;
use App\Students\StudentMergeService;
use App\Students\StudentSearch;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class StudentMergeController extends Controller
{
    public function index(Request $request, string $municipio): Response
    {
        $municipality = $this->municipality($request);
        $search = $request->query('busca', '');
        abort_unless(is_string($search) && mb_strlen($search) <= 120, 422);
        $search = trim($search);
        $students = collect();
        if ($search !== '') {
            $query = Student::query();
            StudentSearch::apply($query, $search);
            $students = $query->orderBy('full_name')->orderBy('id')->limit(50)->get(['id', 'full_name', 'birth_date', 'ra']);
        }
        $history = DB::connection('tenant')->table('student_merges as m')
            ->join('students as kept', 'kept.id', '=', 'm.kept_student_id')
            ->join('students as merged', 'merged.id', '=', 'm.merged_student_id')
            ->select('m.id', 'm.kept_student_id', 'm.merged_student_id', 'm.merged_at', 'm.reverted_at',
                'kept.full_name as kept_name', 'merged.full_name as merged_name')
            ->orderByDesc('m.merged_at')->orderBy('m.id')->paginate(25);

        return response()->view('students.merges.index', compact('municipality', 'students', 'search', 'history'));
    }

    public function preview(Request $request, string $municipio, StudentMergeService $service): Response
    {
        $municipality = $this->municipality($request);
        $validator = Validator::make($request->query(), ['mantido' => 'required|uuid', 'origem' => 'required|uuid|different:mantido']);
        abort_if($validator->fails(), 422, 'Escolha dois cadastros diferentes.');
        $data = $validator->validated();
        $plan = $service->preview($request, $data['mantido'], $data['origem']);

        return response()->view('students.merges.preview', compact('municipality', 'plan'));
    }

    public function store(Request $request, string $municipio, StudentMergeService $service): RedirectResponse
    {
        $municipality = $this->municipality($request);
        $validator = Validator::make($request->all(), [
            'mantido' => 'required|uuid', 'origem' => 'required|uuid|different:mantido',
            'preview_sha256' => 'required|string|size:64', 'motivo' => 'required|string|min:10|max:500',
            'ciencia' => 'nullable|in:1',
        ]);
        if ($validator->fails()) {
            return redirect()->route('students.merges.index', ['municipio' => $municipality->slug], 303)
                ->with('merge_errors', ['Confira os dados e informe motivo de 10 a 500 caracteres.']);
        }
        $data = $validator->validated();
        try {
            $service->merge($request, $data['mantido'], $data['origem'], $data['preview_sha256'], $data['motivo'], (string) ($data['ciencia'] ?? '') === '1');
        } catch (ValidationException $exception) {
            return redirect()->route('students.merges.preview', [
                'municipio' => $municipality->slug, 'mantido' => $data['mantido'], 'origem' => $data['origem'],
            ], 303)->with('merge_errors', $exception->validator->errors()->all());
        }

        return redirect()->route('students.merges.index', ['municipio' => $municipality->slug], 303)->with('status', 'Unificação registrada.');
    }

    public function revertForm(Request $request, string $municipio, string $unificacao, StudentMergeService $service): Response
    {
        $municipality = $this->municipality($request);
        $plan = $service->reversalPreview($request, $unificacao);

        return response()->view('students.merges.revert', compact('municipality', 'plan'));
    }

    public function revert(Request $request, string $municipio, string $unificacao, StudentMergeService $service): RedirectResponse
    {
        $municipality = $this->municipality($request);
        try {
            $service->revert($request, $unificacao, $request->input('motivo'));
        } catch (ValidationException $exception) {
            return redirect()->route('students.merges.revert-form', ['municipio' => $municipality->slug, 'unificacao' => $unificacao], 303)
                ->with('merge_errors', $exception->validator->errors()->all());
        }

        return redirect()->route('students.merges.index', ['municipio' => $municipality->slug], 303)->with('status', 'Unificação desfeita.');
    }

    public function identity(Request $request, string $municipio, string $cadastro): Response
    {
        $municipality = $this->municipality($request);
        $student = Student::query()->withoutGlobalScope('not_merged')->findOrFail($cadastro);
        $kept = $student->merged_into_id === null ? null : Student::query()->findOrFail($student->merged_into_id);
        $keptUrl = $kept === null ? null : route('students.merges.identity', ['municipio' => $municipio, 'cadastro' => $kept->id]);

        app(AuditTrail::class)->record('tenant', 'student.viewed', Student::class, $student->id);

        return response()->view('students.merged-record', compact('municipality', 'student', 'kept', 'keptUrl') + ['school' => null]);
    }

    private function municipality(Request $request): Municipality
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless(app(SchoolAccess::class)->managesMunicipality($request->user(), $municipality), 403);

        return $municipality;
    }
}
