<?php

namespace App\PrimeiraInfancia;

use App\Audit\AuditTrail;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Records
{
    public const STATUSES = [
        'situacao_nao_confirmada' => 'Situação não confirmada',
        'matriculada' => 'Matriculada',
        'matriculada_privada' => 'Matriculada na rede privada',
        'sem_matricula_identificada' => 'Sem matrícula identificada após conferência',
        'solicitacao_ja_registrada' => 'Solicitação já registrada',
        'demanda_por_vaga' => 'Demanda por vaga',
    ];

    public function __construct(private readonly Intake $intake, private readonly Matcher $matcher) {}

    public static function lock(): void
    {
        DB::connection('tenant')->select("SELECT pg_advisory_xact_lock(hashtextextended('pi01',0))");
    }

    public static function audit(string $action, ?string $id = null): void
    {
        app(AuditTrail::class)->record('tenant', 'primeira-infancia.'.$action, 'pi_record', $id);
    }

    public function import(array $inputs, string $month, string $sent, string $source, string $actor, string $municipalityId, array $previewDates, string $role = 'social', ?string $method = null, ?array $previewTerritories = null): string
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $inputs, $month, $sent, $source, $actor, $municipalityId, $previewDates, $role, $method, $previewTerritories): string {
            self::lock();
            $policy = $this->intake->settings();
            $dates = $this->intake->dates($month, $sent, $policy, $role, $method);
            $territories = Intake::territories($policy);
            if ($dates !== $previewDates || ($previewTerritories !== null && $territories !== $previewTerritories) || count($inputs) < 1 || count($inputs) > ($source === 'manual' ? Intake::MAX_MANUAL_ROWS : Intake::MAX_ROWS)
                || ! in_array($source, ['manual', 'csv'], true)) {
                throw new InvalidArgumentException('A prévia expirou ou os parâmetros mudaram. Confira o lote novamente.');
            }
            [$rows, $errors, $duplicates] = $this->intake->preview($inputs, [], $dates, $municipalityId, $role, $territories, $actor);
            if ($errors !== [] || $duplicates !== [] || $rows === []) {
                throw new InvalidArgumentException('Há linhas inválidas ou repetidas. Refaça a prévia.');
            }
            $batch = (string) Str::uuid();
            $db->table('pi_batches')->insert($dates + [
                'id' => $batch, 'sent_by' => $role === 'social' ? $actor : null,
                'entered_by' => $actor, 'source' => $source, 'quantity' => count($rows),
            ]);
            $author = User::query()->findOrFail($actor);
            foreach ($rows as $row) {
                $id = (string) Str::uuid();
                $identity = array_intersect_key($row, array_flip(['nome_crianca', 'data_nascimento', 'responsavel', 'telefone', 'bairro', 'endereco', 'outra_situacao']));
                $db->table('pi_referrals')->insert([
                    'id' => $id, 'batch_id' => $batch,
                    'protocol' => 'PI-'.str_replace('-', '', substr($dates['reference_month'], 0, 7)).'-'.strtoupper(bin2hex(random_bytes(7))),
                    'identity_encrypted' => Crypt::encryptString(json_encode($identity, JSON_THROW_ON_ERROR)),
                    'identity_hmac' => $row['identity_hmac'],
                    'nis_encrypted' => $row['nis'] === '' ? null : Crypt::encryptString($row['nis']),
                    'nis_hmac' => $row['nis_hmac'], 'age_band' => $row['age_band'], 'reported_reason' => $row['situacao'],
                    'territory' => $row['territory'],
                ]);
                $db->table('pi_status_versions')->insert([
                    'id' => (string) Str::uuid(), 'referral_id' => $id, 'version' => 1, 'previous_status' => null,
                    'new_status' => 'situacao_nao_confirmada', 'decision' => 'initial', 'recorded_by' => $actor,
                ]);
                History::record($id, 'entry', $author, $role, $role === 'education'
                    ? 'Recebimento: '.Intake::RECEIPT_METHODS[$method].' / '.$dates['received_on']
                    : 'Encaminhamento no sistema / '.$dates['sent_on']);
                $this->saveMatches($id, 1, $this->matcher->find($identity, $dates));
                History::record($id, 'crossing', $author, $role, 'Cruzamento inicial do sistema', 1);
            }
            self::audit('batch.imported', $batch);

            return $batch;
        });
    }

    public function identity(object $referral): array
    {
        return json_decode(Crypt::decryptString($referral->identity_encrypted), true, 16, JSON_THROW_ON_ERROR);
    }

    private function saveMatches(string $id, int $run, array $matches): void
    {
        $db = DB::connection('tenant');
        foreach ($matches as $match) {
            $match['criteria'] = json_encode($match['criteria'], JSON_THROW_ON_ERROR);
            $db->table('pi_match_suggestions')->insert($match + [
                'id' => (string) Str::uuid(), 'referral_id' => $id, 'run_number' => $run,
            ]);
        }
    }

    public function referral(string $id): ?object
    {
        return DB::connection('tenant')->table('pi_referrals as r')->join('pi_batches as b', 'b.id', '=', 'r.batch_id')
            ->where('r.id', $id)->where('b.expires_on', '>', today('America/Sao_Paulo')->toDateString())
            ->select('r.*', 'b.reference_month', 'b.sent_on', 'b.received_on', 'b.cutoff_date')->first();
    }

    public function suggestions(string $id): array
    {
        $db = DB::connection('tenant');
        $run = $db->table('pi_match_suggestions')->where('referral_id', $id)->max('run_number');

        return $db->table('pi_match_suggestions')->where('referral_id', $id)->where('run_number', $run)
            ->orderByDesc('score')->orderBy('id')->get()->all();
    }

    public function refresh(string $id, string $actor): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $id, $actor): void {
            self::lock();
            $referral = $this->referral($id) ?? throw new InvalidArgumentException('Ficha indisponível.');
            $run = (int) $db->table('pi_match_suggestions')->where('referral_id', $id)->max('run_number');
            $this->saveMatches($id, $run + 1, $this->matcher->find($this->identity($referral), (array) $referral));
            History::record($id, 'crossing', $actor, 'education', 'Cruzamento atualizado', $run + 1);
            self::audit('crossing.refreshed', $id);
        });
    }

    public function decide(string $id, int $expectedVersion, string $decision, ?string $suggestionId, string $status, string $actor): void
    {
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $id, $expectedVersion, $decision, $suggestionId, $status, $actor): void {
            self::lock();
            $referral = $this->referral($id) ?? throw new InvalidArgumentException('Ficha indisponível.');
            $previous = $db->table('pi_status_versions')->where('referral_id', $id)->orderByDesc('version')->first();
            if ($previous === null || (int) $previous->version !== $expectedVersion) {
                throw new InvalidArgumentException('A ficha foi alterada. Confira a versão atual.');
            }
            $suggestion = collect($this->suggestions($id))->firstWhere('id', $suggestionId);
            if ($suggestionId !== null && $suggestion === null) {
                throw new InvalidArgumentException('A sugestão não pertence à conferência atual.');
            }
            if ($decision === 'confirm') {
                if ($status === 'sem_matricula_identificada' && $suggestionId === null) {
                    // A escolha explícita registra conferência humana inclusive fora da rede.
                    // A ausência de candidato nunca escolhe esta situação automaticamente.
                } elseif ($suggestion === null || $suggestion->kind === 'none') {
                    throw new InvalidArgumentException('Selecione uma correspondência ou marque a verificar.');
                } else {
                    $fresh = collect($this->matcher->find($this->identity($referral), (array) $referral))
                        ->first(fn ($m) => $m['kind'] === $suggestion->kind
                            && $m['student_id'] === $suggestion->student_id && $m['enrollment_id'] === $suggestion->enrollment_id
                            && $m['waitlist_request_id'] === $suggestion->waitlist_request_id);
                    $expectedStatus = $suggestion->kind === 'waitlist' ? 'solicitacao_ja_registrada'
                        : ($suggestion->enrollment_id !== null ? 'matriculada' : 'situacao_nao_confirmada');
                    if ($fresh === null || $status !== $expectedStatus
                        || $fresh['score'] !== (int) $suggestion->score || $fresh['confidence'] !== $suggestion->confidence
                        || $fresh['criteria'] !== json_decode($suggestion->criteria, true, 16, JSON_THROW_ON_ERROR)) {
                        throw new InvalidArgumentException('A correspondência mudou. Atualize o cruzamento antes de confirmar.');
                    }
                }
            } elseif (in_array($decision, ['reject', 'pending'], true)) {
                if ($decision === 'reject' && ($suggestion === null || $suggestion->kind === 'none')) {
                    throw new InvalidArgumentException('Selecione a correspondência a recusar.');
                }
                $status = 'situacao_nao_confirmada';
            } else {
                throw new InvalidArgumentException('Decisão inválida.');
            }
            $db->table('pi_status_versions')->insert([
                'id' => (string) Str::uuid(), 'referral_id' => $id, 'version' => $expectedVersion + 1,
                'previous_status' => $previous->new_status, 'new_status' => $status, 'decision' => $decision,
                'suggestion_id' => $suggestionId, 'recorded_by' => $actor,
            ]);
            History::record($id, 'decision', $actor, 'education', self::STATUSES[$status], $expectedVersion + 1);
            self::audit('status.decided', $id);
        });
    }
}
