<?php

namespace App\Http\Controllers;

use App\PrimeiraInfancia\Access;
use App\PrimeiraInfancia\Followup;
use App\PrimeiraInfancia\History;
use App\PrimeiraInfancia\Records;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class PrimeiraInfanciaFollowupController extends Controller
{
    public function __construct(private readonly Followup $followup, private readonly Records $records) {}

    private function authorizeModule(Request $request, bool $education = true): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $role = app(Access::class)->role($request->user(), $municipality);
        abort_unless($role !== null && (! $education || $role === 'education')
            && app(TenantContext::class)->current()?->id === $municipality->id, 403);

        return [$municipality, $role];
    }

    public function contact(Request $request, string $municipio, string $ficha): RedirectResponse
    {
        $this->authorizeModule($request);
        abort_if($this->records->referral($ficha) === null, 404);
        $back = redirect()->route('primeira-infancia.show', ['municipio' => $municipio, 'ficha' => $ficha], 303);
        $validator = Validator::make($request->only(['contacted_on', 'method', 'result', 'action', 'school_id', 'observation']), [
            'contacted_on' => ['required', 'string', 'max:10'],
            'method' => ['required', Rule::in(array_keys(Followup::METHODS))],
            'result' => ['required', Rule::in(array_keys(Followup::RESULTS))],
            'action' => ['required', Rule::in(array_keys(Followup::ACTIONS))],
            'school_id' => ['nullable', 'uuid'],
            'observation' => ['nullable', 'string', 'max:300', 'not_regex:/\p{C}/u'],
        ]);
        if ($validator->fails()) {
            return $back->with('pi_error', 'Confira a data, forma, resultado, providência e observação (até 300 caracteres).');
        }
        try {
            $this->followup->contact($ficha, $validator->validated(), $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $back->with('pi_error', $e->getMessage());
        }

        return $back->with('status', 'Contato e providência registrados no histórico.');
    }

    public function publish(Request $request, string $municipio, string $ficha): RedirectResponse
    {
        $this->authorizeModule($request);
        abort_if($this->records->referral($ficha) === null, 404);
        $back = redirect()->route('primeira-infancia.show', ['municipio' => $municipio, 'ficha' => $ficha], 303);
        $validator = Validator::make($request->only(['status_version', 'contact_version', 'feedback_version', 'school_situation', 'feedback_actions', 'feedback_result', 'result_other', 'feedback_school_id', 'unit_text', 'feedback_observation', 'confirmed']), [
            'status_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'contact_version' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'feedback_version' => ['required', 'integer', 'min:0', 'max:2147483647'],
            'school_situation' => ['required', Rule::in(array_keys(Followup::SCHOOL_SITUATIONS))],
            'feedback_actions' => ['nullable', 'array', 'max:5'],
            'feedback_actions.*' => ['required', 'string', 'distinct', Rule::in(array_keys(Followup::FEEDBACK_ACTIONS))],
            'feedback_result' => ['required', Rule::in(array_keys(Followup::FEEDBACK_RESULTS))],
            'result_other' => ['nullable', 'string', 'max:200'],
            'feedback_school_id' => ['nullable', 'uuid'],
            'unit_text' => ['nullable', 'string', 'max:120'],
            'feedback_observation' => ['nullable', 'string', 'max:300'],
            'confirmed' => ['accepted'],
        ]);
        if ($validator->fails()) {
            return $back->with('pi_error', 'Confira e confirme a devolutiva antes de registrar.');
        }
        try {
            $data = $validator->validated();
            $this->followup->publish($ficha, $request->user(), (int) $data['status_version'], (int) $data['contact_version'], $data);
        } catch (InvalidArgumentException $e) {
            return $back->with('pi_error', $e->getMessage());
        }

        return $back->with('status', 'Devolutiva registrada. Imprima ou entregue pelo canal institucional; nenhum envio externo foi realizado.');
    }

    public function printReferral(Request $request, string $municipio, string $ficha, string $tipo): Response
    {
        return $this->document($request, $tipo, $ficha, null);
    }

    public function printBatch(Request $request, string $municipio, string $lote, string $tipo): Response
    {
        return $this->document($request, $tipo, null, $lote);
    }

    private function document(Request $request, string $type, ?string $id, ?string $batchId): Response
    {
        [$municipality, $role] = $this->authorizeModule($request, false);
        abort_unless(in_array($type, ['encaminhamento', 'devolutiva', 'quadro'], true)
            && ($type !== 'quadro' || $batchId !== null), 404);
        abort_if($role === 'social' && $type !== 'devolutiva', 403);
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($request, $municipality, $role, $type, $id, $batchId, $db): Response {
            Records::lock();
            $batches = $db->table('pi_batches')->where('expires_on', '>', today('America/Sao_Paulo')->toDateString());
            if ($role === 'social') {
                $batches->where('entry_role', 'social')->where('sent_by', $request->user()->id);
            }
            if ($id !== null) {
                $batches->whereIn('id', $db->table('pi_referrals')->where('id', $id)->select('batch_id'));
            } else {
                $batches->where('id', $batchId);
            }
            $batch = $batches->first();
            abort_if($batch === null, 404);
            $query = $db->query()->fromSub($this->followup->query(), 'f')->where('batch_id', $batch->id);
            if ($id !== null) {
                $query->where('id', $id);
            }
            $rows = [];
            foreach ($query->orderBy('protocol')->get() as $row) {
                $feedback = $type === 'encaminhamento' ? null : $this->followup->feedback($row->id);
                if ($type === 'devolutiva' && $feedback === null) {
                    continue;
                }
                $referral = $this->records->referral($row->id);
                $identity = $this->records->identity($referral);
                $rows[] = [
                    'row' => $row, 'name' => $identity['nome_crianca'],
                    'identity' => $type === 'encaminhamento' ? $identity : [],
                    'reason' => $referral->reported_reason, 'nis' => $referral->nis_hmac === null ? 'Não informado' : '***********',
                    'feedback' => $feedback, 'entry' => $type === 'encaminhamento' ? History::entry($row->id) : null,
                ];
                $documentName = match ($type) {
                    'encaminhamento' => 'Anexo I - Ficha de Encaminhamento',
                    'devolutiva' => 'Anexo II - Ficha de Devolutiva',
                    'quadro' => 'Anexo III - Quadro de Acompanhamento',
                };
                History::record($row->id, 'print', $request->user(), $role, $documentName, $type === 'devolutiva' ? $feedback?->version : null);
                Records::audit('print.'.$type, $row->id);
            }
            abort_if($rows === [], 404);
            if ($batchId !== null) {
                Records::audit('print.batch.'.$type, $batch->id);
            }

            return response()->view('primeira-infancia.print', compact('municipality', 'batch', 'rows', 'type', 'role'))
                ->header('Cache-Control', 'private, no-store');
        });
    }
}
