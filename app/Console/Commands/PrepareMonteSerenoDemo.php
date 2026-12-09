<?php

namespace App\Console\Commands;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Audit\AuditActor;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PrepareMonteSerenoDemo extends Command
{
    protected $signature = 'astuti:demo-preparar
        {--renovar-senha : Gera outras senhas para as seis contas ficticias}
        {--trocar-pelo-kit : Arquiva as escolas antigas da demonstracao e cria as do kit Monte Sereno (somente no ensaio isolado 55436)}';

    protected $description = 'Prepara um municipio ficticio de testes, exclusivamente em bancos locais de desenvolvimento.';

    private const EMAIL = 'demo.monte-sereno@astuti.invalid';

    // Trava de sessão exclusiva da preparação CLI, no banco central fictício.
    private const DEMO_LOCK_KEY = 0x44454D4F00000001;

    private const ACCOUNTS = [
        self::EMAIL => ['name' => 'Secretaria Escolar Fictícia', 'role' => 'municipal_manager', 'scoped' => false],
        'cozinha.monte-sereno@astuti.invalid' => ['name' => 'Cozinha Fictícia - Monte Sereno', 'role' => Membership::SCHOOL_KITCHEN, 'scoped' => true],
        'nutricionista.rt@astuti.invalid' => ['name' => 'Nutricionista RT Fictícia - Monte Sereno', 'role' => Membership::PNAE_NUTRITIONIST, 'scoped' => false],
        'nutricionista.qt@astuti.invalid' => ['name' => 'Nutricionista QT Fictícia - Monte Sereno', 'role' => Membership::PNAE_NUTRITIONIST, 'scoped' => false],
        'direcao.monte-sereno@astuti.invalid' => ['name' => 'Direção Fictícia - Monte Sereno', 'role' => 'school_director', 'scoped' => true],
        'coordenacao.monte-sereno@astuti.invalid' => ['name' => 'Coordenação Pedagógica Fictícia - Monte Sereno', 'role' => 'school_coordinator', 'scoped' => true],
    ];

    private const SCHOOL_YEAR_ID = '88888888-8888-4888-8888-888888888888';

    /** Escolas inventadas da primeira demonstracao; so existem em copias antigas. */
    private const LEGACY_SCHOOL_IDS = [
        '44444444-4444-4444-8444-000000000001',
        '44444444-4444-4444-8444-000000000002',
        '44444444-4444-4444-8444-000000000003',
    ];

    private const LEGACY_REASON = 'Troca da demonstracao pelas escolas do kit ficticio Monte Sereno (pedido do Jefferson em 21/11/2026).';

    /** Escolas do kit ficticio Monte Sereno v2 (01_gabarito_dados_limpos/escolas.csv). */
    public const KIT_SCHOOLS = [
        'E01' => ['id' => '45000000-0000-4000-8000-000000000001', 'name' => 'EMEI Profª Aurora Benedita Lemes', 'inep' => '99000101'],
        'E02' => ['id' => '45000000-0000-4000-8000-000000000002', 'name' => 'EMEF Prof. Sebastião Arantes', 'inep' => '99000102'],
        'E03' => ['id' => '45000000-0000-4000-8000-000000000003', 'name' => 'Escola Municipal Rural Bairro das Palmeiras', 'inep' => '99000103'],
    ];

    /** Turmas do kit (turmas.csv): o nome e o codigo que as escolas usam nas planilhas. */
    public const KIT_CLASSES = [
        ['id' => '51000000-0000-4000-8000-000000000001', 'school' => 'E01', 'name' => 'MII-A', 'stage' => 'Creche - Maternal II', 'shift' => 'Integral', 'capacity' => 16],
        ['id' => '51000000-0000-4000-8000-000000000002', 'school' => 'E01', 'name' => 'PI-A', 'stage' => 'Pré-escola - Pré I', 'shift' => 'Manhã', 'capacity' => 20],
        ['id' => '51000000-0000-4000-8000-000000000003', 'school' => 'E01', 'name' => 'PII-A', 'stage' => 'Pré-escola - Pré II', 'shift' => 'Tarde', 'capacity' => 20],
        ['id' => '51000000-0000-4000-8000-000000000004', 'school' => 'E02', 'name' => '1A', 'stage' => 'Fundamental Anos Iniciais - 1º ano', 'shift' => 'Manhã', 'capacity' => 25],
        ['id' => '51000000-0000-4000-8000-000000000005', 'school' => 'E02', 'name' => '2A', 'stage' => 'Fundamental Anos Iniciais - 2º ano', 'shift' => 'Manhã', 'capacity' => 25],
        ['id' => '51000000-0000-4000-8000-000000000006', 'school' => 'E02', 'name' => '3A', 'stage' => 'Fundamental Anos Iniciais - 3º ano', 'shift' => 'Manhã', 'capacity' => 25],
        ['id' => '51000000-0000-4000-8000-000000000007', 'school' => 'E02', 'name' => '4A', 'stage' => 'Fundamental Anos Iniciais - 4º ano', 'shift' => 'Tarde', 'capacity' => 25],
        ['id' => '51000000-0000-4000-8000-000000000008', 'school' => 'E02', 'name' => '5A', 'stage' => 'Fundamental Anos Iniciais - 5º ano', 'shift' => 'Tarde', 'capacity' => 25],
        ['id' => '51000000-0000-4000-8000-000000000009', 'school' => 'E03', 'name' => 'MULTI-1', 'stage' => 'Fundamental Anos Iniciais - 1º, 2º e 3º anos (multisseriada)', 'shift' => 'Manhã', 'capacity' => 15],
        ['id' => '51000000-0000-4000-8000-000000000010', 'school' => 'E03', 'name' => 'MULTI-2', 'stage' => 'Fundamental Anos Iniciais - 4º e 5º anos (multisseriada)', 'shift' => 'Tarde', 'capacity' => 15],
    ];

    public function handle(TenantConnectionManager $connections, TenantContext $context): int
    {
        if ($context->hasActive() || ! $this->safeDevelopmentDatabases()) {
            $this->error('A demonstracao e permitida somente desenvolvimento em bancos locais autorizados. Nenhuma alteracao foi feita.');

            return self::FAILURE;
        }

        $swap = (bool) $this->option('trocar-pelo-kit');

        // Verificar as DUAS conexoes antes de executar qualquer migracao.
        try {
            DB::connection('platform')->getPdo();
            $connections->activate(new Municipality(['db_key' => 'monte_sereno']));
            foreach (['platform', 'tenant'] as $connection) {
                $db = DB::connection($connection);
                if ($db->selectOne('SELECT current_database() AS name')->name !== $db->getDatabaseName()) {
                    throw new RuntimeException('Banco de demonstração divergente.');
                }
            }
            if ($swap && ! $this->isolatedRehearsal()) {
                $this->error('A troca pelo kit so e permitida no ensaio isolado da porta 55436. Nenhuma alteracao foi feita.');

                return self::FAILURE;
            }
        } catch (Throwable) {
            $this->error('Nao foi possivel conectar as duas bases locais ja existentes. Nenhuma migracao foi iniciada.');

            return self::FAILURE;
        } finally {
            $connections->reset();
        }

        $platform = DB::connection('platform');
        $locked = false;
        try {
            $locked = (int) $platform->selectOne('SELECT CAST(pg_try_advisory_lock(CAST(? AS bigint)) AS integer) AS acquired', [self::DEMO_LOCK_KEY])->acquired === 1;
            if (! $locked) {
                $this->error('Outra preparação fictícia está em andamento.');

                return self::FAILURE;
            }
            // Em instalações existentes, recusar identidade conflitante antes
            // mesmo de migrar. Em instalações novas, repetir após o migrate.
            if (Schema::connection('platform')->hasTable('municipalities')) {
                $existing = $this->demoMunicipality();
                if (Schema::connection('platform')->hasTable('users')
                    && Schema::connection('platform')->hasTable('memberships')
                    && Schema::connection('platform')->hasTable('school_scopes')) {
                    $this->existingAccounts($existing);
                }
            }

            $exitCode = Artisan::call('migrate', [
                '--database' => 'platform',
                '--path' => database_path('migrations/platform'),
                '--realpath' => true,
                '--force' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                $this->error('Nao foi possivel atualizar o esquema central de desenvolvimento.');

                return self::FAILURE;
            }

            $municipality = $this->demoMunicipality();
            $accounts = $this->existingAccounts($municipality);
            $user = $accounts[self::EMAIL];

            if ($swap && $user === null) {
                $this->error('A troca pelo kit so vale para uma demonstracao ja existente. Nenhuma alteracao foi feita.');

                return self::FAILURE;
            }

            $municipality ??= Municipality::query()->create([
                'id' => (string) Str::uuid(),
                'slug' => 'monte-sereno',
                'legal_name' => 'Prefeitura Municipal de Monte Sereno',
                'db_key' => 'monte_sereno',
                'status' => 'provisioning',
            ]);

            if (Artisan::call('astuti:municipio-provisionar', ['slug' => 'monte-sereno']) !== self::SUCCESS) {
                $this->error('Nao foi possivel preparar o banco municipal ficticio.');

                return self::FAILURE;
            }

            $municipality->refresh();
            // Reservamos a identidade antes de semear, mas criamos a conta só
            // depois de a transação municipal concluir. Assim uma falha não
            // deixa usuário sem vínculo nem auditoria com autoria desconhecida.
            $demoActorId = $user?->id ?? (string) Str::uuid();
            $legacy = $context->runFor($municipality, fn (): bool => School::query()->whereIn('id', self::LEGACY_SCHOOL_IDS)->exists());
            if ($legacy && ! $swap) {
                $this->error('Esta copia ainda tem as escolas antigas da demonstracao. Use a troca pelo kit no ensaio isolado. Nenhuma alteracao foi feita.');

                return self::FAILURE;
            }

            $context->runFor($municipality, function () use ($demoActorId, $swap): void {
                app(AuditActor::class)->runAs($demoActorId, function () use ($demoActorId, $swap): void {
                    DB::connection('tenant')->transaction(function () use ($demoActorId, $swap): void {
                        if ($swap) {
                            $this->archiveLegacySchools($demoActorId);
                        }
                        $this->createSyntheticSchoolRecords();
                        $this->createInstitutionProfile($demoActorId);
                    });
                });
            });

            // O catálogo e as orientações não são tocados. Verificar as
            // atribuições antes de alterar qualquer senha ou membership.
            $context->runFor($municipality, fn () => $this->prepareNutritionists($municipality, $accounts, $demoActorId, false));
            $passwords = [];
            $accounts = $platform->transaction(function () use ($municipality, $demoActorId, &$passwords): array {
                $accounts = $this->existingAccounts($municipality, true);
                foreach (self::ACCOUNTS as $email => $definition) {
                    $account = $accounts[$email];
                    $password = $account === null || $this->option('renovar-senha') ? Str::random(24) : null;
                    if ($account === null) {
                        $account = User::query()->create([
                            'id' => $email === self::EMAIL ? $demoActorId : (string) Str::uuid(),
                            'name' => $definition['name'],
                            'email' => $email,
                            'status' => 'active',
                            'password' => Hash::make($password),
                        ]);
                        $membership = Membership::query()->create([
                            'id' => (string) Str::uuid(),
                            'user_id' => $account->id,
                            'municipality_id' => $municipality->id,
                            'role' => $definition['role'],
                            'status' => 'active',
                        ]);
                        if ($definition['scoped']) {
                            DB::connection('platform')->table('school_scopes')->insert([
                                'membership_id' => $membership->id,
                                'school_id' => self::KIT_SCHOOLS['E02']['id'],
                            ]);
                        }
                    } elseif ($password !== null) {
                        $account->password = Hash::make($password);
                        $account->save();
                    }
                    $accounts[$email] = $account;
                    $passwords[$email] = $password;
                }

                return $accounts;
            });

            $context->runFor($municipality, fn () => $this->prepareNutritionists($municipality, $accounts, $demoActorId, true));

            $this->info('Monte Sereno pronto: 3 escolas e 10 turmas do kit ficticio, ano letivo 2027. Os alunos entram pelo importador.');
            $this->line('Acesse: http://127.0.0.1:8001/login');
            // A gestão continua primeiro. Segredos só na saída do comando,
            // depois das duas transações; nunca em auditoria ou arquivos.
            foreach ($passwords as $email => $password) {
                $this->line('Usuario de teste: '.$email);
                if ($password !== null) {
                    $this->line('Senha de teste: '.$password);
                    $this->warn('Guarde a senha no seu notebook; nao compartilhe prints com ela.');
                } else {
                    $this->info('Senha preservada. Use --renovar-senha somente se precisar de uma nova.');
                }
            }

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('A preparacao ficticia nao foi concluida. Os registros existentes nao foram apagados.');

            return self::FAILURE;
        } finally {
            try {
                if ($locked) {
                    $platform->selectOne('SELECT pg_advisory_unlock(CAST(? AS bigint))', [self::DEMO_LOCK_KEY]);
                }
            } finally {
                $connections->reset();
            }
        }
    }

    private function demoMunicipality(): ?Municipality
    {
        $municipality = Municipality::query()->where('slug', 'monte-sereno')->first();
        if (($municipality !== null && ($municipality->db_key !== 'monte_sereno'
                || $municipality->legal_name !== 'Prefeitura Municipal de Monte Sereno'))
            || Municipality::query()->where('db_key', 'monte_sereno')->where('slug', '!=', 'monte-sereno')->exists()) {
            throw new RuntimeException('Cadastro municipal fictício conflitante.');
        }
        if ($municipality !== null && ! in_array($municipality->status, ['active', 'failed', 'provisioning'], true)) {
            throw new RuntimeException('Monte Sereno desativado ou indisponível.');
        }

        return $municipality;
    }

    /** Verifica todos os vínculos, inclusive inativos; não corrige escopos. */
    private function existingAccounts(?Municipality $municipality, bool $lock = false): array
    {
        $accounts = [];
        foreach (self::ACCOUNTS as $email => $definition) {
            $query = User::query()->where('email', $email);
            $account = ($lock ? $query->lockForUpdate() : $query)->first();
            $accounts[$email] = $account;
            if ($account === null) {
                continue;
            }
            $memberships = Membership::query()->where('user_id', $account->id)->orderBy('id');
            $rows = ($lock ? $memberships->lockForUpdate() : $memberships)->get();
            $only = $rows->first();
            if ($account->status !== 'active' || ($email !== self::EMAIL && $account->name !== $definition['name'])
                || $municipality === null || $rows->count() !== 1 || $only->municipality_id !== $municipality->id
                || $only->role !== $definition['role'] || $only->status !== 'active') {
                throw new RuntimeException('Conta fictícia reservada conflitante ou inativa.');
            }
            $scopes = DB::connection('platform')->table('school_scopes')->where('membership_id', $only->id)->orderBy('school_id');
            $ids = ($lock ? $scopes->lockForUpdate() : $scopes)->pluck('school_id')->all();
            if ($ids !== ($definition['scoped'] ? [self::KIT_SCHOOLS['E02']['id']] : [])) {
                throw new RuntimeException('Escopo de conta fictícia conflitante.');
            }
        }

        return $accounts;
    }

    private function prepareNutritionists(Municipality $municipality, array $accounts, string $actorId, bool $write): void
    {
        if (! $this->safeDevelopmentDatabases() || $municipality->slug !== 'monte-sereno'
            || $municipality->db_key !== 'monte_sereno' || $municipality->status !== 'active'
            || app(TenantContext::class)->current()?->id !== $municipality->id) {
            throw new RuntimeException('Designações fictícias fora do ambiente autorizado.');
        }
        $db = DB::connection('tenant');
        $db->transaction(function () use ($db, $municipality, $accounts, $actorId, $write): void {
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
            $schoolId = self::KIT_SCHOOLS['E02']['id'];
            $school = School::query()->whereKey($schoolId)->where('status', 'active')->sharedLock()->first();
            $year = SchoolYear::query()->where('year', 2027)->where('status', 'active')->sharedLock()->first();
            $today = today('America/Sao_Paulo')->toDateString();
            if ($school === null || $school->inep_code !== self::KIT_SCHOOLS['E02']['inep']
                || $year === null || $year->end_date === null || $year->end_date->toDateString() < $today) {
                throw new RuntimeException('Escola ou ano letivo fictício indisponível.');
            }
            $expiry = $year->end_date->toDateString();
            $definitions = [
                'nutricionista.rt@astuti.invalid' => [1, 'FICTICIO-RT-MS-001', 'ART-FICTICIA-MS-001', 'DEMO-FICTICIO-RT-001', []],
                'nutricionista.qt@astuti.invalid' => [2, 'FICTICIO-QT-MS-001', 'DQT-FICTICIA-MS-001', 'DEMO-FICTICIO-QT-001', [$schoolId]],
            ];
            // Revalidar vínculos da plataforma sob a trava PNAE. O CLI não
            // fabrica sessão HTTP, TOTP nem altera a autorização do serviço.
            $current = $this->demoMunicipality();
            if ($current?->id !== $municipality->id || $current->status !== 'active') {
                throw new RuntimeException('Município fictício alterado.');
            }
            $fresh = $this->existingAccounts($current);
            foreach ($accounts as $email => $account) {
                if ($account?->id !== $fresh[$email]?->id) {
                    throw new RuntimeException('Conta fictícia alterada durante a preparação.');
                }
            }
            if ($write && $fresh[self::EMAIL]?->id !== $actorId) {
                throw new RuntimeException('Autor fictício indisponível.');
            }
            $ids = array_values(array_filter(array_map(fn ($email) => $fresh[$email]?->id, array_keys($definitions))));
            $rows = $db->table(AtribuicaoNutricionistaService::TABLE)
                ->where(fn ($query) => $query->where('assignment_type', 1)->orWhereIn('user_id', $ids))
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($definitions as $email => [$type, $crn, $document, $reference, $schools]) {
                $userId = $fresh[$email]?->id;
                $own = $rows->filter(fn ($row) => $userId !== null && $row->user_id === $userId);
                if ($type === 1 && $rows->contains(fn ($row) => (int) $row->assignment_type === 1
                    && $row->user_id !== $userId && ($row->valid_until === null || $row->valid_until > $today))) {
                    throw new RuntimeException('Outra RT conflita com a preparação fictícia.');
                }
                if ($own->isNotEmpty()) {
                    $row = $own->first();
                    $scope = $db->table(AtribuicaoNutricionistaService::SCHOOLS)->where('assignment_id', $row->id)
                        ->orderBy('school_id')->pluck('school_id')->all();
                    if ($own->count() !== 1 || (int) $row->assignment_type !== $type || (int) $row->crn_region !== 3
                        || $row->crn_number !== $crn || $row->credential_number !== $document
                        || $row->designation_reference !== $reference || ! $row->direct_individual_employment
                        || $row->credential_valid_until !== $expiry || $row->valid_from > $today
                        || $row->valid_until !== null || $row->recorded_by !== $actorId || $scope !== $schools) {
                        throw new RuntimeException('Atribuição fictícia divergente, encerrada ou expirada.');
                    }

                    continue;
                }
                if (! $write) {
                    continue;
                }
                if ($userId === null) {
                    throw new RuntimeException('Nutricionista fictícia indisponível.');
                }
                $id = (string) Str::uuid();
                $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
                    'id' => $id, 'user_id' => $userId, 'assignment_type' => $type, 'crn_region' => 3,
                    'crn_number' => $crn, 'credential_number' => $document, 'credential_valid_until' => $expiry,
                    'designation_reference' => $reference, 'direct_individual_employment' => true,
                    'valid_from' => $today, 'recorded_by' => $actorId,
                ]);
                if ($schools !== []) {
                    $db->table(AtribuicaoNutricionistaService::SCHOOLS)->insert([
                        'assignment_id' => $id, 'school_id' => $schoolId,
                    ]);
                }
                app(AuditTrail::class)->record('tenant', AtribuicaoNutricionistaService::AUDIT_TYPE.'.demo_registered',
                    AtribuicaoNutricionistaService::AUDIT_TYPE, $id, null, [
                        'id' => $id, 'user_id' => $userId, 'municipality_id' => $municipality->id,
                        'assignment_type' => $type, 'crn_region' => 3, 'credential_valid_until' => $expiry,
                        'valid_from' => $today, 'valid_until' => null, 'school_count' => count($schools),
                    ], userId: $actorId);
            }
        }, 3);
    }

    private function safeDevelopmentDatabases(): bool
    {
        $local = app()->environment('local') && config('app.env') === 'local';
        $testing = app()->environment('testing') && config('app.env') === 'testing' && getenv('TENANCY_INTEGRATION') === '1';

        if (! $local && ! $testing) {
            return false;
        }

        $platform = config('database.connections.platform', []);
        $tenant = config('tenancy.connections.monte_sereno');

        if (! is_array($platform) || ! is_array($tenant)
            || ($platform['driver'] ?? null) !== 'pgsql'
            || ($tenant['driver'] ?? null) !== 'pgsql'
            || ! empty($platform['url']) || ! empty($tenant['url'])
            || ! in_array(strtolower((string) ($platform['host'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)
            || ! in_array(strtolower((string) ($tenant['host'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }

        $platformDb = (string) ($platform['database'] ?? '');
        $tenantDb = (string) ($tenant['database'] ?? '');

        if ($platformDb === $tenantDb) {
            return false;
        }

        if ($local) {
            return $platformDb === 'astuti_platform_dev' && $tenantDb === 'astuti_monte_sereno_dev';
        }

        return preg_match('/\A[a-z0-9_]+_test\z/D', $platformDb) === 1
            && preg_match('/\A[a-z0-9_]+_test\z/D', $tenantDb) === 1;
    }

    /**
     * Ensaio isolado: as duas conexoes efetivas na porta 55436, nunca no
     * PostgreSQL principal. Nos testes de integracao, as bases *_test.
     */
    private function isolatedRehearsal(): bool
    {
        if (app()->environment('testing')) {
            return getenv('TENANCY_INTEGRATION') === '1';
        }

        foreach (['platform', 'tenant'] as $connection) {
            $port = (int) DB::connection($connection)->selectOne('SELECT inet_server_port() AS porta')->porta;
            if ($port !== 55436) {
                return false;
            }
        }

        return true;
    }

    /**
     * Exclusao logica, com motivo e autoria, de tudo o que pertence as escolas
     * inventadas: matriculas, alunos sem outra matricula, turmas e escolas.
     * Nada e apagado fisicamente; a auditoria registra cada passo.
     */
    private function archiveLegacySchools(string $actorId): void
    {
        $enrollments = StudentEnrollment::query()->whereIn('school_id', self::LEGACY_SCHOOL_IDS)->orderBy('id')->get();
        foreach ($enrollments as $enrollment) {
            $enrollment->deleteWithReason(self::LEGACY_REASON, $actorId);
        }

        $students = Student::query()
            ->whereIn('id', $enrollments->pluck('student_id')->unique()->all())
            ->whereDoesntHave('enrollments')
            ->orderBy('id')
            ->get();
        foreach ($students as $student) {
            $student->deleteWithReason(self::LEGACY_REASON, $actorId);
        }

        foreach (SchoolClass::query()->whereIn('school_id', self::LEGACY_SCHOOL_IDS)->orderBy('id')->get() as $class) {
            $class->deleteWithReason(self::LEGACY_REASON, $actorId);
        }

        foreach (School::query()->whereIn('id', self::LEGACY_SCHOOL_IDS)->orderBy('id')->get() as $school) {
            $school->deleteWithReason(self::LEGACY_REASON, $actorId);
        }
    }

    /**
     * Timbre fictício de Monte Sereno: CNPJ com dígitos válidos mas inventado, telefone que não
     * existe (prefixo 0000) e domínio .invalid. Só cria se ainda não houver: não apaga o que a
     * pessoa digitar na tela "Dados da Prefeitura".
     */
    private function createInstitutionProfile(string $actorId): void
    {
        if (InstitutionProfile::query()->whereKey(1)->exists()) {
            return;
        }
        InstitutionProfile::query()->create([
            'id' => 1,
            'department_name' => 'Secretaria Municipal de Educação',
            'cnpj' => '99999999000191',
            'phone' => '1100000000',
            'email' => 'educacao@monte-sereno.invalid',
            'website' => 'https://www.monte-sereno.invalid',
            'postal_code' => '00000-000',
            'address_street' => 'Praça da Matriz',
            'address_number' => '100',
            'address_complement' => 'Paço Municipal, 2º andar',
            'address_district' => 'Centro',
            'address_city' => 'Monte Sereno',
            'address_state' => 'SP',
            'secretary_name' => 'Helena Duarte Fictícia',
            'secretary_title' => 'Secretária Municipal de Educação',
            'updated_by' => $actorId,
        ]);
    }

    private function createSyntheticSchoolRecords(): void
    {
        $year = SchoolYear::query()->firstOrCreate(['year' => 2027], [
            'id' => self::SCHOOL_YEAR_ID,
            'start_date' => '2027-02-08',
            'end_date' => '2027-12-17',
            'status' => 'active',
        ]);

        foreach (self::KIT_SCHOOLS as $schoolData) {
            School::query()->firstOrCreate(['id' => $schoolData['id']], [
                'name' => $schoolData['name'],
                'inep_code' => $schoolData['inep'],
                'status' => 'active',
            ]);
        }

        foreach (self::KIT_CLASSES as $classData) {
            SchoolClass::query()->firstOrCreate(['id' => $classData['id']], [
                'school_id' => self::KIT_SCHOOLS[$classData['school']]['id'],
                'school_year_id' => $year->id,
                'name' => $classData['name'],
                'stage' => $classData['stage'],
                'modality' => 'Regular',
                'shift' => $classData['shift'],
                'capacity' => $classData['capacity'],
                'status' => 'active',
            ]);
        }
    }
}
