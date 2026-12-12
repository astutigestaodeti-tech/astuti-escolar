<?php

namespace App\PrimeiraInfancia;

use App\EducacaoEspecial\TextoPedagogico;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Intake
{
    public const COLUMNS = ['nome_crianca', 'data_nascimento', 'responsavel', 'telefone', 'bairro', 'endereco', 'situacao', 'nis'];

    public const REASONS = [
        'sem_informacao' => 'Sem informação confirmada de matrícula',
        'nao_frequencia_informada' => 'Não frequência informada',
        'outra' => 'Outra:',
    ];

    public const MAX_BYTES = 1048576;

    public const MAX_ROWS = 500;

    public const MAX_MANUAL_ROWS = 30;

    public const OTHER = 'outro / nao informado';

    public const RECEIPT_METHODS = [
        'papel' => 'Papel',
        'planilha' => 'Planilha',
        'oficio' => 'Ofício',
        'email' => 'E-mail institucional',
    ];

    public static function allowedColumns(): array
    {
        return [...self::COLUMNS, 'outra_situacao'];
    }

    public function settings(): object
    {
        return DB::connection('tenant')->table('pi_settings')->where('id', 1)->first()
            ?? throw new InvalidArgumentException('Configure os prazos e a retenção antes de enviar lotes.');
    }

    public static function date(string $value): ?CarbonImmutable
    {
        $value = trim($value);
        if (preg_match('/\A(\d{2})\/(\d{2})\/(\d{4})\z/', $value, $parts) === 1) {
            $value = $parts[3].'-'.$parts[2].'-'.$parts[1];
        }
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? CarbonImmutable::parse($value, 'America/Sao_Paulo')->startOfDay() : null;
    }

    public function dates(string $month, string $sent, object $policy, string $role = 'social', ?string $method = null): array
    {
        if (! in_array($role, ['education', 'social'], true)
            || ($role === 'education' && ! isset(self::RECEIPT_METHODS[$method]))
            || ($role === 'social' && $method !== null)) {
            throw new InvalidArgumentException('Selecione a forma de recebimento.');
        }
        $reference = self::date($month.'-01');
        $sentOn = self::date($sent);
        if ($reference === null || $sentOn === null || $reference->year < 2020 || $reference->year > 2100
            || $sentOn->gt(today('America/Sao_Paulo'))) {
            throw new InvalidArgumentException('Informe o mês de referência e uma data válida, não posterior a hoje.');
        }
        $cutoff = $reference->setDate($reference->year, $policy->cutoff_month, $policy->cutoff_day);
        $due = fn (int $day): string => $reference->day(min($day, $reference->daysInMonth))->toDateString();
        // A retenção parte do envio ou recebimento, sem reiniciar na conferência.
        $expires = $sentOn->addDays($policy->retention_days);
        if ($expires->lte(today('America/Sao_Paulo'))) {
            throw new InvalidArgumentException('O prazo de retenção deste lote já terminou.');
        }

        return [
            'reference_month' => $reference->toDateString(),
            'sent_on' => $role === 'social' ? $sentOn->toDateString() : null,
            'received_on' => $role === 'education' ? $sentOn->toDateString() : null,
            'entry_role' => $role,
            'receipt_method' => $method,
            'cutoff_date' => $cutoff->toDateString(),
            'preparation_due' => $due($policy->prepared_day),
            'sending_due' => $due($policy->sent_day),
            'feedback_due' => $due($policy->return_day),
            'expires_on' => $expires->toDateString(),
        ];
    }

    public function csv(string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || str_contains($bytes, "\0")) {
            throw new InvalidArgumentException('Arquivo vazio, inválido ou maior que 1 MB.');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        }
        $lines = preg_split('/\r\n|\r|\n/', $bytes) ?: [];
        $header = array_shift($lines) ?? '';
        if (trim($header) === '') {
            throw new InvalidArgumentException('Cabeçalho CSV ausente.');
        }
        $separator = str_contains($header, ';') ? ';' : ',';
        $columns = array_map(self::header(...), $this->parseLine($header, $separator));
        $required = array_diff(self::COLUMNS, ['nis']);
        if (count($columns) !== count(array_unique($columns)) || array_diff($columns, self::allowedColumns()) !== []
            || array_diff($required, $columns) !== []) {
            throw new InvalidArgumentException('Cabeçalho inválido. Use somente as colunas do modelo, sem dados familiares adicionais.');
        }
        $rows = [];
        $errors = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            if (count($rows) + count($errors) >= self::MAX_ROWS) {
                throw new InvalidArgumentException('O lote aceita até 500 linhas preenchidas.');
            }
            $number = $index + 2;
            try {
                $cells = $this->parseLine($line, $separator);
                if (count($cells) !== count($columns)) {
                    throw new InvalidArgumentException('Quantidade de colunas diferente do cabeçalho.');
                }
                $rows[$number] = array_combine($columns, $cells);
            } catch (InvalidArgumentException $e) {
                $errors[$number] = $e->getMessage();
            }
        }

        return [$rows, $errors];
    }

    private static function header(string $label): string
    {
        $key = Str::slug(trim($label), '_');

        return match ($key) {
            'nome_da_crianca', 'nome_completo_da_crianca', 'nome_completo' => 'nome_crianca',
            'data_de_nascimento', 'nascimento' => 'data_nascimento',
            'responsavel_familiar', 'nome_do_responsavel' => 'responsavel',
            'territorio', 'bairro_territorio' => 'bairro',
            'situacao_a_verificar' => 'situacao',
            'outra', 'descricao_da_outra_situacao' => 'outra_situacao',
            default => $key,
        };
    }

    public static function territoryKey(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', Str::lower(Str::ascii($value, 'pt'))) ?? '');
    }

    public static function territories(object $policy): array
    {
        $values = json_decode($policy->territories ?? '[]', true, 16, JSON_THROW_ON_ERROR);

        return is_array($values) ? $values : [];
    }

    public static function territoryLabel(string $value): string
    {
        return $value === self::OTHER ? 'Outro / não informado' : Str::title($value);
    }

    private function parseLine(string $line, string $separator): array
    {
        $s = preg_quote($separator, '~');
        $field = '(?:"(?:[^"]|"")*"|[^"'.$s.']*)';
        if (strlen($line) > 4096 || preg_match('~\A'.$field.'(?:'.$s.$field.')*\z~D', $line) !== 1) {
            throw new InvalidArgumentException('Linha CSV malformada ou longa demais.');
        }

        return str_getcsv($line, $separator, '"', '');
    }

    public function validateRow(array $input, array $dates, string $municipalityId, array $territories = []): array
    {
        if (array_diff(array_keys($input), self::allowedColumns()) !== []) {
            throw new InvalidArgumentException('Há campos não permitidos.');
        }
        $row = [];
        $labels = ['nome_crianca' => 'nome da criança', 'data_nascimento' => 'nascimento', 'responsavel' => 'responsável', 'telefone' => 'telefone', 'bairro' => 'território', 'endereco' => 'endereço', 'situacao' => 'situação', 'nis' => 'NIS', 'outra_situacao' => 'outra situação'];
        foreach (['nome_crianca' => 180, 'data_nascimento' => 10, 'responsavel' => 180, 'telefone' => 30, 'bairro' => 120, 'endereco' => 300, 'situacao' => 32, 'nis' => 11, 'outra_situacao' => 300] as $key => $limit) {
            $value = $input[$key] ?? '';
            if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value) > $limit || preg_match('/\p{C}/u', $value) === 1) {
                throw new InvalidArgumentException('Confira o campo '.$labels[$key].': valor inválido ou longo demais.');
            }
            $row[$key] = trim($value);
        }
        if (Identity::name($row['nome_crianca']) === '') {
            throw new InvalidArgumentException('Informe o nome da criança.');
        }
        $birth = self::date($row['data_nascimento']);
        $sent = self::date($dates['received_on'] ?? $dates['sent_on']);
        $cutoff = self::date($dates['cutoff_date']);
        if ($birth === null || $birth->gt($sent)) {
            throw new InvalidArgumentException('Data de nascimento inválida ou posterior à data do lote. Use DD/MM/AAAA ou AAAA-MM-DD.');
        }
        $row['data_nascimento'] = $birth->toDateString();
        $territory = self::territoryKey($row['bairro']);
        $row['territory'] = in_array($territory, $territories, true) ? $territory : self::OTHER;
        $age = $birth->gt($cutoff) ? 0 : (int) $birth->diffInYears($cutoff);
        if ($age > 5) {
            throw new InvalidArgumentException('Fora da faixa de 0 a 5 anos na data de corte.');
        }
        if (! isset(self::REASONS[$row['situacao']])) {
            throw new InvalidArgumentException('Selecione uma situação a verificar do modelo.');
        }
        if (($row['situacao'] === 'outra' && $row['outra_situacao'] === '')
            || ($row['situacao'] !== 'outra' && $row['outra_situacao'] !== '')
            || ($row['outra_situacao'] !== '' && ! self::administrativeText($row['outra_situacao'], 300))) {
            throw new InvalidArgumentException('Descreva Outra situação somente quando selecionada, sem dados clínicos ou documentos.');
        }
        if ($row['nis'] !== '' && ! Identity::validNis($row['nis'])) {
            throw new InvalidArgumentException('NIS inválido. Informe 11 dígitos com dígito verificador correto ou deixe vazio.');
        }
        $row['age_band'] = $age < 4 ? 'creche' : 'pre_escola';
        $row['identity_hmac'] = Identity::fingerprint($municipalityId, 'pi:identity:v1', Identity::name($row['nome_crianca']).'|'.$row['data_nascimento']);
        $row['nis_hmac'] = $row['nis'] === '' ? null : Identity::nisHmac($municipalityId, $row['nis']);

        return $row;
    }

    public static function administrativeText(string $text, int $max): bool
    {
        return $text === '' || (TextoPedagogico::motivo($text, $max) === null
            && preg_match('/(?:\d[.\s-]*){11}/u', $text) !== 1);
    }

    public function preview(array $inputs, array $errors, array $dates, string $municipalityId, string $role = 'social', ?array $territories = null, ?string $actor = null): array
    {
        $rows = [];
        $identities = $nis = $duplicates = [];
        $territories ??= self::territories($this->settings());
        $db = DB::connection('tenant');
        foreach ($inputs as $number => $input) {
            try {
                if (! is_array($input)) {
                    throw new InvalidArgumentException('Ficha inválida.');
                }
                $row = $this->validateRow($input, $dates, $municipalityId, $territories);
                if (isset($identities[$row['identity_hmac']]) || ($row['nis_hmac'] !== null && isset($nis[$row['nis_hmac']]))) {
                    throw new InvalidArgumentException('Possível repetição dentro do lote. Confira as fichas.');
                }
                $identities[$row['identity_hmac']] = true;
                if ($row['nis_hmac'] !== null) {
                    $nis[$row['nis_hmac']] = true;
                }
                $previous = $db->table('pi_referrals as r')->join('pi_batches as b', 'b.id', '=', 'r.batch_id')->where(function ($query) use ($row): void {
                    $query->where('identity_hmac', $row['identity_hmac']);
                    if ($row['nis_hmac'] !== null) {
                        $query->orWhere('nis_hmac', $row['nis_hmac']);
                    }
                })->select('r.id', 'r.protocol', 'b.reference_month', 'b.expires_on', 'b.sent_by', 'b.entry_role')
                    ->selectSub($db->table('pi_status_versions')->select('new_status')
                        ->whereColumn('referral_id', 'r.id')->orderByDesc('version')->limit(1), 'status')
                    ->orderBy('r.id')->get();
                if ($previous->isNotEmpty()) {
                    foreach ($previous as $existing) {
                        if ($existing->expires_on <= today('America/Sao_Paulo')->toDateString()) {
                            $duplicates[$number][] = 'Ficha repetida com retenção vencida. Nenhuma nova ficha será criada.';

                            continue;
                        }
                        if ($role === 'social' && ($actor === null || $existing->entry_role !== 'social' || $existing->sent_by !== $actor)) {
                            $duplicates[$number][] = 'Possível encaminhamento anterior. Solicite conferência à Educação. Nenhuma ficha nova será criada.';

                            continue;
                        }
                        $status = $role === 'education'
                            ? (Records::STATUSES[$existing->status] ?? 'Situação não confirmada')
                            : 'Acompanhar pela devolutiva da Educação';
                        $duplicates[$number][] = 'Já encaminhada no protocolo '.$existing->protocol
                            .' (lote '.substr($existing->reference_month, 5, 2).'/'.substr($existing->reference_month, 0, 4).'), situação atual: '.$status.'.';
                    }

                    continue;
                }
                $rows[$number] = $row;
            } catch (InvalidArgumentException $e) {
                $errors[$number] = $e->getMessage();
            }
        }
        if ($rows === [] && $errors === [] && $duplicates === []) {
            $errors[1] = 'O lote não contém nenhuma ficha.';
        }
        ksort($errors);

        return [$rows, $errors, $duplicates];
    }
}
