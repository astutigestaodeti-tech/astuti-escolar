<?php

namespace App\PrimeiraInfancia;

use App\EducacaoEspecial\TextoPedagogico;
use App\Models\Tenant\School;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Followup
{
    public const METHODS = [
        'telefone' => 'Telefone', 'visita' => 'Visita', 'whatsapp' => 'WhatsApp institucional',
        'presencial' => 'Atendimento presencial', 'carta' => 'Carta',
    ];

    public const RESULTS = [
        'realizado' => 'Contato realizado', 'sem_sucesso' => 'Sem sucesso',
        'nao_localizada' => 'Família não localizada', 'recusou' => 'Família recusou', 'interessada' => 'Família interessada',
    ];

    public const ACTIONS = [
        'orientacao' => 'Orientação à família', 'encaminhamento' => 'Encaminhamento à unidade',
        'solicitacao' => 'Registro de solicitação de vaga', 'nenhuma' => 'Sem providência',
    ];

    public const SCHOOL_SITUATIONS = [
        'municipal' => 'Matriculada na rede municipal',
        'privada' => 'Matriculada na rede privada',
        'sem_matricula' => 'Sem matrícula identificada',
        'a_verificar' => 'A verificar',
    ];

    public const FEEDBACK_ACTIONS = [
        'contatada' => 'Família contatada',
        'orientada' => 'Orientada',
        'matricula_efetivada' => 'Matrícula efetivada',
        'demanda_registrada' => 'Demanda por vaga registrada',
        'novas_tentativas' => 'Novas tentativas de contato',
    ];

    public const FEEDBACK_RESULTS = [
        'acesso_efetivado' => 'Acesso efetivado',
        'aguardando_vaga' => 'Aguardando vaga',
        'familia_nao_localizada' => 'Família não localizada',
        'pendente_analise' => 'Pendente de análise',
        'outro' => 'Outro:',
    ];

    public static function schoolSituation(string $status): string
    {
        return match ($status) {
            'matriculada' => 'municipal',
            'matriculada_privada' => 'privada',
            'sem_matricula_identificada', 'solicitacao_ja_registrada', 'demanda_por_vaga' => 'sem_matricula',
            default => 'a_verificar',
        };
    }

    public function query(): Builder
    {
        $db = DB::connection('tenant');

        return $db->table('pi_referrals as r')->join('pi_batches as b', 'b.id', '=', 'r.batch_id')
            ->where('b.expires_on', '>', today('America/Sao_Paulo')->toDateString())
            ->select('r.id', 'r.protocol', 'r.age_band', 'r.territory', 'r.batch_id', 'b.reference_month',
                'b.sent_on', 'b.received_on', 'b.preparation_due', 'b.sending_due', 'b.feedback_due')
            ->selectSub($db->table('pi_status_versions')->select('new_status')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'status')
            ->selectSub($db->table('pi_status_versions')->selectRaw("CASE WHEN new_status = 'matriculada_privada' THEN 'matriculada' ELSE new_status END")->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'status_group')
            ->selectSub($db->table('pi_feedback_versions')->select('recorded_at')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'feedback_at')
            ->selectSub($db->table('pi_feedback_versions')->select('status_version')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'feedback_status_version')
            ->selectSub($db->table('pi_status_versions')->select('version')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'current_version')
            ->selectSub($db->table('pi_feedback_versions')->select('contact_id')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'feedback_contact')
            ->selectSub($db->table('pi_contacts')->select('id')->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'current_contact');
    }

    public static function deadline(string $date, bool $done = false): string
    {
        if ($done) {
            return 'Registrada';
        }
        $days = (int) today('America/Sao_Paulo')->diffInDays(Intake::date($date), false);

        return match (true) {
            $days < 0 => 'Vencida',
            $days === 0 => 'Vence hoje',
            $days <= 3 => 'Vence em '.$days.' dia'.($days === 1 ? '' : 's'),
            default => 'No prazo',
        };
    }

    public static function feedbackCurrent(object $row): bool
    {
        return $row->feedback_at !== null && (int) $row->feedback_status_version === (int) $row->current_version
            && $row->feedback_contact === $row->current_contact;
    }

    public function contacts(string $id): array
    {
        return DB::connection('tenant')->table('pi_contacts as c')->leftJoin('schools as s', 's.id', '=', 'c.school_id')
            ->where('c.referral_id', $id)->select('c.*', 's.name as school_name')->orderByDesc('version')->get()
            ->map(function ($row) {
                $row->observation = $row->observation_encrypted === null ? '' : Crypt::decryptString($row->observation_encrypted);
                unset($row->observation_encrypted);

                return $row;
            })->all();
    }

    public function contact(string $id, array $data, string $actor): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $id, $data, $actor): void {
            Records::lock();
            if (app(Records::class)->referral($id) === null) {
                throw new InvalidArgumentException('Ficha indisponível.');
            }
            $date = Intake::date($data['contacted_on']);
            if ($date === null || $date->gt(today('America/Sao_Paulo'))) {
                throw new InvalidArgumentException('Informe uma data de contato válida, até hoje.');
            }
            $school = $data['school_id'] ?? null;
            if ($school !== null && ! School::query()->where('status', 'active')->whereKey($school)->exists()) {
                throw new InvalidArgumentException('Selecione uma unidade ativa da rede.');
            }
            if ($data['action'] === 'encaminhamento' && $school === null) {
                throw new InvalidArgumentException('Indique a unidade do encaminhamento.');
            }
            $observation = trim($data['observation'] ?? '');
            if ($observation !== '' && (TextoPedagogico::motivo($observation, 300) !== null
                || preg_match('/(?:\d[.\s-]*){11}/u', $observation) === 1)) {
                throw new InvalidArgumentException('Use uma observação administrativa breve, sem conteúdo clínico.');
            }
            $version = 1 + (int) $db->table('pi_contacts')->where('referral_id', $id)->max('version');
            $db->table('pi_contacts')->insert([
                'id' => (string) Str::uuid(), 'referral_id' => $id,
                'version' => $version,
                'contacted_on' => $date->toDateString(), 'method' => $data['method'], 'result' => $data['result'],
                'action' => $data['action'], 'school_id' => $school,
                'observation_encrypted' => $observation === '' ? null : Crypt::encryptString($observation),
                'recorded_by' => $actor,
            ]);
            History::record($id, 'contact', $actor, 'education', self::METHODS[$data['method']].' / '.self::RESULTS[$data['result']], $version);
            History::record($id, 'action', $actor, 'education', self::ACTIONS[$data['action']], $version);
            Records::audit('contact.recorded', $id);
        });
    }

    public function feedback(string $id): ?object
    {
        $row = DB::connection('tenant')->table('pi_feedback_versions')->where('referral_id', $id)->orderByDesc('version')->first();
        if ($row !== null) {
            $row->snapshot = json_decode(Crypt::decryptString($row->snapshot_encrypted), true, 16, JSON_THROW_ON_ERROR);
            unset($row->snapshot_encrypted);
        }

        return $row;
    }

    public function publish(string $id, User $actor, int $statusVersion, int $contactVersion, array $data): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $id, $actor, $statusVersion, $contactVersion, $data): void {
            Records::lock();
            if (app(Records::class)->referral($id) === null) {
                throw new InvalidArgumentException('Ficha indisponível.');
            }
            $status = $db->table('pi_status_versions')->where('referral_id', $id)->orderByDesc('version')->first();
            $contact = $this->contacts($id)[0] ?? null;
            $previous = $db->table('pi_feedback_versions')->where('referral_id', $id)->orderByDesc('version')->first();
            if ((int) $status->version !== $statusVersion || (int) ($contact->version ?? 0) !== $contactVersion
                || (int) ($previous->version ?? 0) !== (int) $data['feedback_version']) {
                throw new InvalidArgumentException('A ficha mudou. Confira novamente a situação, o contato e a devolutiva.');
            }

            $actor = User::query()->findOrFail($actor->id);
            $situation = $data['school_situation'];
            $actions = array_values(array_intersect(array_keys(self::FEEDBACK_ACTIONS), $data['feedback_actions'] ?? []));
            $result = $data['feedback_result'];
            $other = trim($data['result_other'] ?? '');
            $observation = trim($data['feedback_observation'] ?? '');
            $unit = trim($data['unit_text'] ?? '');
            $school = $data['feedback_school_id'] ?? null;
            if (($result === 'outro') !== ($other !== '')
                || ! Intake::administrativeText($other, 200)
                || ! Intake::administrativeText($observation, 300)
                || ! Intake::administrativeText($unit, 120)) {
                throw new InvalidArgumentException('Confira os textos administrativos. Descreva Outro somente quando selecionado; não inclua dados clínicos ou documentos.');
            }
            if ($school !== null) {
                $schoolName = School::query()->where('status', 'active')->whereKey($school)->value('name');
                if ($schoolName === null || $unit !== '') {
                    throw new InvalidArgumentException('Selecione uma unidade ativa ou informe uma unidade/demanda em texto, não ambos.');
                }
                $unit = $schoolName;
            }
            $newStatus = match ($situation) {
                'municipal' => 'matriculada',
                'privada' => 'matriculada_privada',
                'sem_matricula' => in_array($status->new_status, ['solicitacao_ja_registrada', 'demanda_por_vaga'], true)
                    ? $status->new_status : 'sem_matricula_identificada',
                default => 'situacao_nao_confirmada',
            };
            // A informação da rede privada (e qualquer conferência manual) vem da
            // declaração expressa do funcionário. Não cria matrícula nem candidato.
            $snapshot = [
                'status' => self::SCHOOL_SITUATIONS[$situation], 'school_situation' => $situation,
                'actions' => $actions, 'result' => $result, 'result_other' => $other,
                'unit' => $unit, 'school_id' => $school, 'observation' => $observation,
                'responsible' => $actor->name, 'sector' => 'education',
                'contact' => $contact === null ? null : [
                    'date' => $contact->contacted_on, 'result' => self::RESULTS[$contact->result],
                    'method' => self::METHODS[$contact->method], 'action' => self::ACTIONS[$contact->action],
                ],
            ];
            if ($previous !== null && (int) $previous->status_version === $statusVersion && $previous->contact_id === ($contact->id ?? null)
                && json_decode(Crypt::decryptString($previous->snapshot_encrypted), true, 16, JSON_THROW_ON_ERROR) === $snapshot) {
                throw new InvalidArgumentException('Já existe devolutiva idêntica para esta conferência.');
            }
            if ($newStatus !== $status->new_status) {
                $statusVersion++;
                $db->table('pi_status_versions')->insert([
                    'id' => (string) Str::uuid(), 'referral_id' => $id, 'version' => $statusVersion,
                    'previous_status' => $status->new_status, 'new_status' => $newStatus,
                    'decision' => 'confirm', 'recorded_by' => $actor->id,
                ]);
                History::record($id, 'decision', $actor, 'education', 'Conferência manual: '.self::SCHOOL_SITUATIONS[$situation], $statusVersion);
                Records::audit('status.decided', $id);
            }
            $version = 1 + (int) ($previous->version ?? 0);
            $db->table('pi_feedback_versions')->insert([
                'id' => (string) Str::uuid(), 'referral_id' => $id, 'version' => $version,
                'status_version' => $statusVersion, 'contact_id' => $contact->id ?? null,
                'recorded_by' => $actor->id, 'snapshot_encrypted' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR)),
            ]);
            History::record($id, 'feedback', $actor, 'education', 'Devolutiva registrada: '.self::SCHOOL_SITUATIONS[$situation], $version);
            Records::audit('feedback.recorded', $id);
        });
    }

    public function queueEligible(string $id): bool
    {
        $db = DB::connection('tenant');

        return app(Records::class)->referral($id) !== null
            && $db->table('pi_status_versions')->where('referral_id', $id)->orderByDesc('version')->value('new_status') === 'sem_matricula_identificada'
            && ! $db->table('pi_waitlist_links')->where('referral_id', $id)->exists();
    }

    public function linkQueue(string $id, string $queue, string $actor): void
    {
        $db = DB::connection('tenant');
        if (! $this->queueEligible($id)) {
            throw new InvalidArgumentException('A ficha já mudou ou possui solicitação vinculada.');
        }
        $previous = $db->table('pi_status_versions')->where('referral_id', $id)->orderByDesc('version')->first();
        $db->table('pi_waitlist_links')->insert([
            'referral_id' => $id, 'waitlist_request_id' => $queue, 'recorded_by' => $actor,
        ]);
        $db->table('pi_status_versions')->insert([
            'id' => (string) Str::uuid(), 'referral_id' => $id, 'version' => $previous->version + 1,
            'previous_status' => $previous->new_status, 'new_status' => 'demanda_por_vaga',
            'decision' => 'confirm', 'recorded_by' => $actor,
        ]);
        History::record($id, 'queue', $actor, 'education', 'Pedido de vaga vinculado');
        History::record($id, 'decision', $actor, 'education', Records::STATUSES['demanda_por_vaga'], $previous->version + 1);
        Records::audit('waitlist.linked', $id);
    }
}
