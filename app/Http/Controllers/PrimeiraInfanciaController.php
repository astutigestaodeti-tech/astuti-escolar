<?php

namespace App\Http\Controllers;

use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\WaitlistRequest;
use App\PrimeiraInfancia\Access;
use App\PrimeiraInfancia\Followup;
use App\PrimeiraInfancia\History;
use App\PrimeiraInfancia\Intake;
use App\PrimeiraInfancia\Records;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;

final class PrimeiraInfanciaController extends Controller
{
    public function __construct(private readonly Access $access, private readonly Intake $intake, private readonly Records $records) {}

    public function index(Request $request): Response
    {
        [$municipality, $role] = $this->authorizeModule($request);
        $db = DB::connection('tenant');
        $batchQuery = $db->table('pi_batches');
        if ($role === 'social') {
            $batchQuery->where('entry_role', 'social')->where('sent_by', $request->user()->id);
        }
        $batches = (clone $batchQuery)->orderByDesc('reference_month')->orderByDesc('created_at')->paginate(30, ['*'], 'lotes');
        $dashboard = null;
        if ($role === 'education') {
            $base = $db->query()->fromSub(app(Followup::class)->query(), 'f');
            $filters = [];
            foreach (['batch_id', 'status', 'territory', 'age_band'] as $key) {
                $value = $request->query($key);
                if (is_string($value) && $value !== '' && mb_strlen($value) <= 120
                    && ($key !== 'batch_id' || Str::isUuid($value))
                    && ($key !== 'status' || isset(Records::STATUSES[$value]))
                    && ($key !== 'age_band' || in_array($value, ['creche', 'pre_escola'], true))) {
                    $filters[$key] = $value;
                    $base->where($key === 'status' && $value !== 'matriculada_privada' ? 'status_group' : $key, $value);
                }
            }
            $dashboard = [
                'filters' => $filters,
                'rows' => (clone $base)->orderBy('feedback_due')->orderBy('protocol')->paginate(30)->appends($filters),
                'status' => (clone $base)->select('status_group')->selectRaw('count(*) as total')->groupBy('status_group')->pluck('total', 'status_group'),
                'age' => (clone $base)->select('age_band')->selectRaw('count(*) as total')->groupBy('age_band')->pluck('total', 'age_band'),
                'territory' => (clone $base)->select('territory')->selectRaw('count(*) as total')->groupBy('territory')->orderBy('territory')->pluck('total', 'territory'),
                'territories' => $db->query()->fromSub(app(Followup::class)->query(), 'f')->distinct()->orderBy('territory')->pluck('territory'),
                'batches' => (clone $batchQuery)->orderByDesc('reference_month')->orderByDesc('created_at')->get(['id', 'reference_month', 'sent_on', 'received_on']),
            ];
        }
        $configured = $db->table('pi_settings')->where('id', 1)->exists();
        Records::audit('batches.viewed');

        return response()->view('primeira-infancia.index', compact('municipality', 'role', 'batches', 'configured', 'dashboard'));
    }

    public function create(Request $request): Response
    {
        [$municipality, $role] = $this->authorizeModule($request);
        $db = DB::connection('tenant');
        $policy = $db->table('pi_settings')->where('id', 1)->first();
        $configured = $policy !== null;
        $territories = $configured ? Intake::territories($policy) : [];
        $previous = $db->table('pi_batches')->where('entered_by', $request->user()->id)
            ->where('entry_role', $role)->orderByDesc('created_at')->orderByDesc('id')->first();
        $month = $previous === null ? today('America/Sao_Paulo')->format('Y-m') : substr($previous->reference_month, 0, 7);
        $date = $previous === null ? today('America/Sao_Paulo')->format('d/m/Y')
            : Intake::date($previous->received_on ?? $previous->sent_on)->format('d/m/Y');
        $method = $previous?->receipt_method ?? 'papel';
        Records::audit('form.viewed');

        return response()->view('primeira-infancia.create', compact('municipality', 'configured', 'role', 'territories', 'month', 'date', 'method'));
    }

    public function template(Request $request): Response
    {
        $this->authorizeModule($request);
        Records::audit('template.exported');

        return response("\xEF\xBB\xBF".implode(';', Intake::allowedColumns())."\r\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="primeira-infancia-modelo.csv"',
        ]);
    }

    public function preview(Request $request): Response
    {
        [$municipality, $role] = $this->authorizeModule($request);
        $errors = $rows = $duplicates = [];
        $dates = null;
        $token = null;
        try {
            $source = $request->input('source');
            $month = $request->input('reference_month');
            $sent = $request->input($role === 'education' ? 'received_on' : 'sent_on');
            $method = $role === 'education' ? $request->input('receipt_method') : null;
            if ($method !== null && ! is_string($method)) {
                throw new InvalidArgumentException('Selecione a forma de recebimento.');
            }
            if (! is_string($source) || ! in_array($source, ['csv', 'manual'], true)
                || ! is_string($month) || ! is_string($sent)) {
                throw new InvalidArgumentException('Informe a origem e as datas do lote.');
            }
            $policy = $this->intake->settings();
            $territories = Intake::territories($policy);
            $dates = $this->intake->dates($month, $sent, $policy, $role, $method);
            if ($source === 'csv') {
                $file = $request->file('csv');
                if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getSize() > Intake::MAX_BYTES) {
                    throw new InvalidArgumentException('Envie um CSV válido de até 1 MB.');
                }
                [$inputs, $errors] = $this->intake->csv($file->getContent());
            } else {
                $inputs = $request->input('rows');
                // Compatibilidade com fichas individuais já exercitadas nos testes.
                if ($inputs === null && is_array($request->input('row'))) {
                    $inputs = [1 => $request->input('row')];
                }
                if (! is_array($inputs) || count($inputs) > Intake::MAX_MANUAL_ROWS) {
                    throw new InvalidArgumentException('Digite até 30 crianças por lote.');
                }
                $inputs = $inputs === [] ? [] : array_combine(range(1, count($inputs)), array_values($inputs));
                $inputs = array_filter($inputs, function ($row): bool {
                    if (! is_array($row)) {
                        return true;
                    }
                    if (array_diff(array_keys($row), Intake::allowedColumns()) !== []) {
                        return true;
                    }

                    foreach ($row as $key => $value) {
                        if (! is_scalar($value) && $value !== null) {
                            return true;
                        }
                        if ($key === 'situacao' && in_array($value, [null, '', 'sem_informacao'], true)) {
                            continue;
                        }
                        if ($key === 'bairro' && in_array($value, [null, '', Intake::OTHER], true)) {
                            continue;
                        }
                        if (trim((string) $value) !== '') {
                            return true;
                        }
                    }

                    return false;
                });
            }
            [$rows, $errors, $duplicates] = $this->intake->preview($inputs, $errors, $dates, $municipality->id, $role, $territories, $request->user()->id);
            if ($errors === [] && $rows !== []) {
                // Sem sessão, cache, armazenamento de CSV ou identificador público.
                // O envelope autenticado expira, pertence à conta e à Prefeitura.
                $token = Crypt::encryptString(json_encode([
                    'purpose' => 'pi01-preview', 'actor' => $request->user()->id, 'municipality' => $municipality->id,
                    'expires' => now()->addMinutes(10)->timestamp, 'source' => $source, 'month' => $month,
                    'sent' => $sent, 'dates' => $dates, 'inputs' => array_intersect_key($inputs, $rows),
                    'role' => $role, 'method' => $method,
                    'territories' => $territories,
                ], JSON_THROW_ON_ERROR));
            }
        } catch (InvalidArgumentException $e) {
            $errors[0] = $e->getMessage();
        }
        Records::audit('batch.previewed');

        return response()->view('primeira-infancia.preview', compact('municipality', 'role', 'rows', 'errors', 'duplicates', 'dates', 'token'));
    }

    public function store(Request $request): RedirectResponse
    {
        [$municipality, $role] = $this->authorizeModule($request);
        try {
            $token = $request->input('preview_token');
            if (! is_string($token) || strlen($token) > 3500000) {
                throw new InvalidArgumentException('Prévia indisponível. Confira o lote novamente.');
            }
            $data = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data) || ($data['purpose'] ?? null) !== 'pi01-preview'
                || ($data['actor'] ?? null) !== $request->user()->id
                || ($data['municipality'] ?? null) !== $municipality->id
                || ($data['role'] ?? null) !== $role
                || ! is_int($data['expires'] ?? null) || $data['expires'] <= now()->timestamp) {
                throw new InvalidArgumentException('Prévia vencida ou de outra conta. Confira o lote novamente.');
            }
            $batch = $this->records->import($data['inputs'], $data['month'], $data['sent'], $data['source'],
                $request->user()->id, $municipality->id, $data['dates'], $role, $data['method'], $data['territories']);
        } catch (DecryptException|JsonException) {
            return $this->backToNew($municipality->slug, 'Prévia inválida. Confira o lote novamente.');
        } catch (InvalidArgumentException $e) {
            return $this->backToNew($municipality->slug, $e->getMessage());
        }

        return redirect()->route('primeira-infancia.batch', ['municipio' => $municipality->slug, 'lote' => $batch], 303)
            ->with('status', $role === 'education' ? 'Lote recebido registrado. Confira as fichas.' : 'Lote encaminhado à Educação no sistema.');
    }

    public function batch(Request $request, string $municipio, string $lote): Response
    {
        [$municipality, $role] = $this->authorizeModule($request);
        $db = DB::connection('tenant');
        $batch = $db->table('pi_batches')->where('id', $lote)
            ->when($role === 'social', fn ($q) => $q->where('entry_role', 'social')->where('sent_by', $request->user()->id))->first();
        abort_if($batch === null, 404);
        $expired = $batch->expires_on <= today('America/Sao_Paulo')->toDateString();
        $referrals = null;
        if ($role === 'education' && ! $expired) {
            $referrals = $db->table('pi_referrals as r')->where('batch_id', $lote)
                ->select('r.id', 'r.protocol', 'r.age_band', 'r.identity_encrypted', 'r.territory')
                ->selectSub($db->table('pi_status_versions')->select('new_status')
                    ->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'status')
                ->orderBy('r.protocol')->paginate(50);
            $referrals->getCollection()->transform(function ($referral) {
                $identity = $this->records->identity($referral);

                return (object) [
                    'id' => $referral->id, 'protocol' => $referral->protocol, 'age_band' => $referral->age_band,
                    'name' => $identity['nome_crianca'], 'status' => $referral->status, 'territory' => $referral->territory,
                ];
            });
        }
        $entryAuthor = $db->table('pi_events as e')->join('pi_referrals as r', 'r.id', '=', 'e.referral_id')
            ->where('r.batch_id', $lote)->where('e.event_type', 'entry')->orderBy('e.recorded_at')->first(['e.actor_name', 'e.sector', 'e.recorded_at']);
        $feedbacks = [];
        if ($role === 'social' && ! $expired) {
            $feedbacks = $db->table('pi_referrals as r')->where('r.batch_id', $lote)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('pi_feedback_versions')->whereColumn('referral_id', 'r.id'))
                ->orderBy('r.protocol')->get(['r.id', 'r.protocol']);
        }
        Records::audit('batch.viewed', $lote);

        return response()->view('primeira-infancia.batch', compact('municipality', 'role', 'batch', 'expired', 'referrals', 'feedbacks', 'entryAuthor'));
    }

    public function show(Request $request, string $municipio, string $ficha): Response
    {
        [$municipality] = $this->authorizeModule($request, 'education');
        $referral = $this->records->referral($ficha);
        abort_if($referral === null, 404);
        $identity = $this->records->identity($referral);
        $suggestions = $this->records->suggestions($ficha);
        $db = DB::connection('tenant');
        $history = $db->table('pi_status_versions')->where('referral_id', $ficha)->orderByDesc('version')->get();
        foreach ($suggestions as $suggestion) {
            $suggestion->criteria = json_decode($suggestion->criteria, true, 16, JSON_THROW_ON_ERROR);
            $suggestion->name = null;
            $suggestion->birth = null;
            $suggestion->guardian = null;
            $suggestion->school = null;
            $suggestion->queue_protocol = null;
            if ($suggestion->kind === 'student') {
                $student = Student::query()->with(['primaryGuardianLink:id,student_id,guardian_id', 'primaryGuardianLink.guardian:id,full_name'])
                    ->find($suggestion->student_id, ['id', 'full_name', 'birth_date']);
                $suggestion->name = $student?->full_name;
                $suggestion->birth = $student?->birth_date?->toDateString();
                $suggestion->guardian = $student?->primaryGuardianLink?->guardian?->full_name;
                if ($student !== null && $suggestion->enrollment_id !== null) {
                    $suggestion->school = $db->table('student_enrollments as e')->join('schools as s', 's.id', '=', 'e.school_id')
                        ->where('e.id', $suggestion->enrollment_id)->where('e.student_id', $student->id)->value('s.name');
                }
            } elseif ($suggestion->kind === 'waitlist') {
                $queue = WaitlistRequest::query()->whereIn('status', ['aguardando', 'convocado'])
                    ->find($suggestion->waitlist_request_id, ['id', 'child_name', 'birth_date', 'guardian_name', 'protocol']);
                $suggestion->name = $queue?->child_name;
                $suggestion->birth = $queue?->birth_date?->toDateString();
                $suggestion->guardian = $queue?->guardian_name;
                $suggestion->queue_protocol = $queue?->protocol;
            }
        }
        $followup = app(Followup::class);
        $contacts = $followup->contacts($ficha);
        $feedback = $followup->feedback($ficha);
        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $queueEligible = $followup->queueEligible($ficha);
        $queueLink = $db->table('pi_waitlist_links as l')->join('waitlist_requests as w', 'w.id', '=', 'l.waitlist_request_id')
            ->where('l.referral_id', $ficha)->first(['w.id', 'w.protocol', 'w.status', 'w.deleted_at']);
        $events = History::entries($ficha);
        Records::audit('referral.viewed', $ficha);

        return response()->view('primeira-infancia.show', compact('municipality', 'referral', 'identity', 'suggestions', 'history', 'contacts', 'feedback', 'schools', 'queueEligible', 'queueLink', 'events'));
    }

    public function refresh(Request $request, string $municipio, string $ficha): RedirectResponse
    {
        [$municipality] = $this->authorizeModule($request, 'education');
        abort_if($this->records->referral($ficha) === null, 404);
        try {
            $this->records->refresh($ficha, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->backToReferral($municipality->slug, $ficha)->with('pi_error', $e->getMessage());
        }

        return $this->backToReferral($municipality->slug, $ficha)->with('status', 'Cruzamento atualizado. Confira as sugestões.');
    }

    public function decide(Request $request, string $municipio, string $ficha): RedirectResponse
    {
        [$municipality] = $this->authorizeModule($request, 'education');
        abort_if($this->records->referral($ficha) === null, 404);
        $decision = $request->input('decision');
        $status = $request->input('status', 'situacao_nao_confirmada');
        $suggestion = $request->input('suggestion');
        $version = filter_var($request->input('version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483646]]);
        if (! is_string($decision) || ! is_string($status) || $version === false
            || ($suggestion !== null && (! is_string($suggestion) || ! Str::isUuid($suggestion)))
            || ($decision === 'confirm' && ! $request->boolean('human_confirmed'))) {
            return $this->backToReferral($municipality->slug, $ficha)->with('pi_error', 'Confirme pessoalmente a decisão antes de registrar.');
        }
        try {
            $this->records->decide($ficha, $version, $decision, $suggestion, $status, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->backToReferral($municipality->slug, $ficha)->with('pi_error', $e->getMessage());
        }

        return $this->backToReferral($municipality->slug, $ficha)->with('status', 'Conferência registrada no histórico.');
    }

    private function authorizeModule(Request $request, ?string $required = null): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $role = $this->access->role($request->user(), $municipality);
        abort_unless($role !== null && ($required === null || $required === $role)
            && app(TenantContext::class)->current()?->id === $municipality->id, 403);

        return [$municipality, $role];
    }

    private function backToNew(string $municipio, string $error): RedirectResponse
    {
        return redirect()->route('primeira-infancia.create', ['municipio' => $municipio], 303)->with('pi_error', $error);
    }

    private function backToReferral(string $municipio, string $ficha): RedirectResponse
    {
        return redirect()->route('primeira-infancia.show', ['municipio' => $municipio, 'ficha' => $ficha], 303);
    }
}
