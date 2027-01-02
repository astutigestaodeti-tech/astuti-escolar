<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;
use RuntimeException;
use Throwable;

class ProvisionPostgresProductionRoles extends Command
{
    protected $signature = 'astuti:permissoes-pg {--confirmar= : Informe PERMISSOES-PG para autorizar o provisionamento}';

    protected $description = 'Configura as contas PostgreSQL de migracao e aplicacao, com auditoria somente de insercao.';

    private const MIGRATION_ROLE = 'astuti_migracao';

    private const APPLICATION_ROLE = 'astuti_aplicacao';

    public function handle(): int
    {
        if ($this->option('confirmar') !== 'PERMISSOES-PG') {
            $this->error('Confirmacao obrigatoria: --confirmar=PERMISSOES-PG.');

            return self::FAILURE;
        }

        $isIntegration = app()->environment('testing') && getenv('ASTUTI_PG_ROLE_INTEGRATION') === '1';
        if (! app()->environment('production') && ! $isIntegration) {
            $this->error('Comando exclusivo de producao ou do ensaio PostgreSQL descartavel de CI.');

            return self::FAILURE;
        }

        try {
            [$host, $port, $platform, $tenant] = $this->targets($isIntegration);
            $adminUser = getenv('ASTUTI_PG_ADMIN_USER');
            $adminPassword = getenv('ASTUTI_PG_ADMIN_PASSWORD');

            // O segredo administrativo so e fornecido ao processo CLI de deploy.
            // Nunca o gravar no .env consumido pelo PHP-FPM ou no config:cache.
            if (! is_string($adminUser) || $adminUser === '' || ! is_string($adminPassword) || $adminPassword === '') {
                throw new RuntimeException('Informe as credenciais administrativas exclusivamente no processo de provisionamento.');
            }

            $maintenance = $this->connect($host, $port, 'postgres', $adminUser, $adminPassword);
            $version = (int) $maintenance->query('SHOW server_version_num')->fetchColumn();
            if ($version < 170000) {
                throw new RuntimeException('O provisionamento exige PostgreSQL 17 ou superior.');
            }

            if ((int) $maintenance->query('SELECT CASE WHEN rolsuper THEN 1 ELSE 0 END FROM pg_roles WHERE rolname = current_user')->fetchColumn() !== 1) {
                throw new RuntimeException('A etapa inicial requer uma conta administrativa PostgreSQL superusuaria, nunca a conta web.');
            }

            $this->createRestrictedRole($maintenance, self::MIGRATION_ROLE);
            $this->createRestrictedRole($maintenance, self::APPLICATION_ROLE);

            $membership = $maintenance->prepare('SELECT 1 FROM pg_auth_members JOIN pg_roles ON pg_roles.oid = pg_auth_members.member WHERE pg_roles.rolname = ? LIMIT 1');
            $membership->execute([self::APPLICATION_ROLE]);
            if ($membership->fetchColumn()) {
                throw new RuntimeException('A conta web nao pode pertencer a outros papeis PostgreSQL.');
            }

            foreach ([[$platform, 'platform_audit_logs'], [$tenant, 'audit_logs']] as [$database, $auditTable]) {
                $this->provisionDatabase($maintenance, $host, $port, $adminUser, $adminPassword, $database, $auditTable);
            }

            $this->info('Papeis configurados nas duas bases. Reexecute este comando apos cada migracao, antes de reabrir a aplicacao.');
            $this->info('Senhas existentes preservadas; para contas novas, defina-as interativamente com psql \\password.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Nao incluir SQL, DSN nem credenciais administrativas nos logs.
            $this->error('Provisionamento interrompido (codigo '.(string) $exception->getCode().'): confira destinos, versao e direitos do administrador PostgreSQL.');

            return self::FAILURE;
        }
    }

    /** @return array{string, string, string, string} */
    private function targets(bool $isIntegration): array
    {
        $platform = config('database.connections.platform', []);
        $configuredTenants = config('tenancy.connections', []);
        $configuredTenant = is_array($configuredTenants) && count($configuredTenants) === 1
            ? reset($configuredTenants)
            : null;

        $host = (string) ($platform['host'] ?? '');
        $port = (string) ($platform['port'] ?? '');
        $platformDb = (string) ($platform['database'] ?? '');
        $tenantDb = (string) (is_array($configuredTenant)
            ? ($configuredTenant['database'] ?? '')
            : (getenv('TENANT_DB_DATABASE') ?: ''));

        if (! $isIntegration && (! is_array($configuredTenants) || count($configuredTenants) !== 1)) {
            throw new RuntimeException('Em producao, configure exatamente um municipio no VPS.');
        }

        if (($platform['driver'] ?? null) !== 'pgsql' || ! empty($platform['url'])
            || ! in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)
            || ! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535
            || ! $this->validDatabase($platformDb) || ! $this->validDatabase($tenantDb)
            || $platformDb === $tenantDb
            || ! in_array(strtolower((string) getenv('ASTUTI_PG_ADMIN_HOST')), [$host, '127.0.0.1', 'localhost', '::1'], true)
            || (string) getenv('ASTUTI_PG_ADMIN_PORT') !== $port) {
            throw new RuntimeException('Destinos PostgreSQL locais invalidos ou coincidentes.');
        }

        if (is_array($configuredTenant) && (
            ($configuredTenant['driver'] ?? null) !== 'pgsql'
            || (string) ($configuredTenant['host'] ?? '') !== $host
            || (string) ($configuredTenant['port'] ?? '') !== $port
        )) {
            throw new RuntimeException('Os dois bancos devem pertencer ao mesmo PostgreSQL local.');
        }

        if ($isIntegration && (! str_ends_with($platformDb, '_test') || ! str_ends_with($tenantDb, '_test'))) {
            throw new RuntimeException('O ensaio so pode usar bancos de teste descartaveis.');
        }

        return [$host, $port, $platformDb, $tenantDb];
    }

    private function validDatabase(string $name): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,62}\z/D', $name) === 1
            && ! in_array($name, ['postgres', 'template0', 'template1'], true);
    }

    private function connect(string $host, string $port, string $db, string $user, string $password): PDO
    {
        return new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    private function createRestrictedRole(PDO $admin, string $name): void
    {
        $lookup = $admin->prepare('SELECT 1 FROM pg_roles WHERE rolname = ?');
        $lookup->execute([$name]);

        if (! $lookup->fetchColumn()) {
            $admin->exec('CREATE ROLE '.$this->ident($name).' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION PASSWORD NULL');
        } else {
            // Reaplicacao nao revoga nem troca a senha que o operador definiu.
            $admin->exec('ALTER ROLE '.$this->ident($name).' LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION');
        }
    }

    private function provisionDatabase(PDO $maintenance, string $host, string $port, string $adminUser, string $adminPassword, string $database, string $auditTable): void
    {
        $migration = $this->ident(self::MIGRATION_ROLE);
        $application = $this->ident(self::APPLICATION_ROLE);
        $dbName = $this->ident($database);

        $maintenance->exec("ALTER DATABASE {$dbName} OWNER TO {$migration}");
        $maintenance->exec("REVOKE CREATE, TEMPORARY ON DATABASE {$dbName} FROM PUBLIC, {$application}");
        $maintenance->exec("GRANT CONNECT ON DATABASE {$dbName} TO {$migration}, {$application}");

        $db = $this->connect($host, $port, $database, $adminUser, $adminPassword);
        $db->beginTransaction();

        try {
            $db->exec("ALTER SCHEMA public OWNER TO {$migration}");
            $db->exec('REVOKE ALL ON SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON SCHEMA public FROM {$application}");
            $db->exec("GRANT USAGE ON SCHEMA public TO {$application}");

            // Objetos antigos criados pela conta DBA tambem passam a pertencer
            // ao papel de deploy. Nao tocar em membros internos de extensoes.
            $relations = $db->query(<<<'SQL'
                SELECT c.relname, c.relkind
                FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i') AND d.refclassid = 'pg_class'::regclass)
                ORDER BY c.relkind, c.relname
                SQL)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($relations as $relation) {
                $object = $this->ident($relation['relname']);
                $type = match ($relation['relkind']) {
                    'S' => 'SEQUENCE',
                    'v' => 'VIEW',
                    'm' => 'MATERIALIZED VIEW',
                    default => 'TABLE',
                };
                $db->exec("ALTER {$type} public.{$object} OWNER TO {$migration}");
            }

            $functions = $db->query(<<<'SQL'
                SELECT p.proname, pg_get_function_identity_arguments(p.oid) AS args
                FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
                WHERE n.nspname = 'public' AND p.prokind = 'f'
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
                SQL)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($functions as $function) {
                $name = $this->ident($function['proname']);
                $db->exec("ALTER FUNCTION public.{$name}({$function['args']}) OWNER TO {$migration}");
            }

            $db->exec('REVOKE ALL ON ALL TABLES IN SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON ALL TABLES IN SCHEMA public FROM {$application}");
            $db->exec("GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO {$application}");

            $check = $db->prepare('SELECT to_regclass(?)');
            $check->execute(['public.'.$auditTable]);
            if ($check->fetchColumn() !== null) {
                $audit = $this->ident($auditTable);
                $db->exec("REVOKE ALL ON TABLE public.{$audit} FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.{$audit} TO {$application}");
            }

            $check->execute(['public.pnae_nutritionist_assignments']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.pnae_nutritionist_assignments FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, user_id, assignment_type, crn_region, crn_number, credential_number, credential_valid_until, designation_reference, direct_individual_employment, valid_from, valid_until, recorded_by, recorded_at, creation_xact, creation_transaction_at) ON TABLE public.pnae_nutritionist_assignments FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.pnae_nutritionist_assignments TO {$application}");
            }

            $check->execute(['public.pnae_nutritionist_assignment_schools']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.pnae_nutritionist_assignment_schools FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (assignment_id, school_id) ON TABLE public.pnae_nutritionist_assignment_schools FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.pnae_nutritionist_assignment_schools TO {$application}");
            }

            $check->execute(['public.student_special_education_state_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_special_education_state_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, domain_code, state_code, source_code, valid_from, valid_until, recorded_by, recorded_at) ON TABLE public.student_special_education_state_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.student_special_education_state_versions TO {$application}");
            }

            $check->execute(['public.enrollment_class_allocations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.enrollment_class_allocations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, school_class_id, inep_stage_code, class_inep_stage_code, class_type, valid_from, valid_until, recorded_by, recorded_at, source, reason) ON TABLE public.enrollment_class_allocations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.enrollment_class_allocations TO {$application}");
            }

            $check->execute(['public.enrollment_additional_participations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.enrollment_additional_participations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, offering_school_id, school_year_id, school_class_id, class_type, valid_from, valid_until, recorded_by, recorded_at) ON TABLE public.enrollment_additional_participations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.enrollment_additional_participations TO {$application}");
            }

            $check->execute(['public.school_class_schedule_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.school_class_schedule_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, school_class_id, school_id, school_year_id, mediation, alternance, valid_from, valid_until, recorded_by, recorded_at, reason, creation_xact, creation_transaction_at) ON TABLE public.school_class_schedule_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (valid_until) ON TABLE public.school_class_schedule_versions TO {$application}");
            }

            $check->execute(['public.school_class_schedule_intervals']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.school_class_schedule_intervals FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (version_id, school_class_id, weekday, start_minute, end_minute) ON TABLE public.school_class_schedule_intervals FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.school_class_schedule_intervals TO {$application}");
            }

            $check->execute(['public.meal_orientation_catalog']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                $db->exec("REVOKE INSERT (catalog_version, code, action_kind), UPDATE (catalog_version, code, action_kind) ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT ON TABLE public.meal_orientation_catalog TO {$application}");
                $columns = $db->query("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'meal_orientation_catalog' AND column_name = 'operational_label'");
                if ((int) $columns->fetchColumn() === 1) {
                    $db->exec("REVOKE INSERT (operational_label), UPDATE (operational_label) ON TABLE public.meal_orientation_catalog FROM {$application}, PUBLIC");
                    $db->exec("GRANT INSERT (catalog_version, code, action_kind, operational_label) ON TABLE public.meal_orientation_catalog TO {$application}");
                }
            }

            $check->execute(['public.meal_orientation_catalog_versions']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.meal_orientation_catalog_versions FROM {$application}, PUBLIC");
                $db->exec("REVOKE INSERT (catalog_version, status, created_by, created_at, published_by, published_at), UPDATE (catalog_version, status, created_by, created_at, published_by, published_at) ON TABLE public.meal_orientation_catalog_versions FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT (catalog_version, created_by), UPDATE (status, published_by) ON TABLE public.meal_orientation_catalog_versions TO {$application}");
            }

            $check->execute(['public.student_meal_orientations']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (id, enrollment_id, school_id, school_year_id, status, valid_from, valid_until, recorded_by, recorded_at, reason_code, confirmed_by, confirmed_at, creation_xact, creation_transaction_at) ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT, UPDATE (status, valid_until, confirmed_by, confirmed_at) ON TABLE public.student_meal_orientations TO {$application}");
                // O comando também precisa funcionar antes da 000085.
                $columns = $db->query("SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'student_meal_orientations' AND column_name IN ('confirmation_basis', 'confirmation_document_date')");
                if ((int) $columns->fetchColumn() === 2) {
                    $db->exec("REVOKE UPDATE (confirmation_basis, confirmation_document_date) ON TABLE public.student_meal_orientations FROM {$application}, PUBLIC");
                    $db->exec("GRANT UPDATE (confirmation_basis, confirmation_document_date) ON TABLE public.student_meal_orientations TO {$application}");
                }
            }

            $check->execute(['public.student_meal_orientation_items']);
            if ($auditTable === 'audit_logs' && $check->fetchColumn() !== null) {
                $db->exec("REVOKE ALL ON TABLE public.student_meal_orientation_items FROM {$application}, PUBLIC");
                $db->exec("REVOKE UPDATE (orientation_id, enrollment_id, school_id, school_year_id, catalog_version, code) ON TABLE public.student_meal_orientation_items FROM {$application}, PUBLIC");
                $db->exec("GRANT SELECT, INSERT ON TABLE public.student_meal_orientation_items TO {$application}");
            }

            if ($auditTable === 'audit_logs') {
                $literacyTables = [
                    'literacy_rubric_versions' => [
                        'columns' => 'id, version, status, created_by, created_at, published_by, published_at',
                        'insert' => 'id, version, created_by',
                        'update' => 'status, published_by',
                    ],
                    'literacy_rubric_levels' => [
                        'columns' => 'rubric_version_id, domain_code, level_code, label, description',
                        'insert' => 'rubric_version_id, domain_code, level_code, label, description',
                        'update' => null,
                    ],
                    'literacy_observation_versions' => [
                        'columns' => 'id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, period_kind, rubric_version_id, observed_on, writing_level_code, reading_level_code, writing_domain_code, reading_domain_code, revision_reason_code, recorded_by, recorded_at',
                        'insert' => 'id, observation_id, revision, previous_version_id, enrollment_id, school_id, school_year_id, school_class_id, academic_period_id, term, rubric_version_id, observed_on, writing_level_code, reading_level_code, revision_reason_code, recorded_by',
                        'update' => null,
                    ],
                ];
                $literacyTables['special_education_pedagogical_versions'] = [
                    'columns' => 'id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by, recorded_at',
                    'insert' => 'id, enrollment_id, school_id, school_year_id, kind, revision, previous_version_id, status, valid_from, review_due_on, review_interval_days, barriers, accessibility_resources, objectives, strategies, aee_teacher_participated, regular_teacher_participated, coordination_participated, family_informed, closed_on, recorded_by',
                    'update' => null,
                ];
                foreach ($literacyTables as $table => $permissions) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $permissions['columns'];
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$permissions['insert']}) ON TABLE public.{$object} TO {$application}");
                    if ($permissions['update'] !== null) {
                        $db->exec("GRANT UPDATE ({$permissions['update']}) ON TABLE public.{$object} TO {$application}");
                    }
                }
            }

            if ($auditTable === 'audit_logs') {
                $check->execute(['public.active_search_episode_events']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('active_search_episode_events');
                    $insert = 'id, episode_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, event_code, event_on, responsible_user_id, next_action_code, due_on, closure_code, recorded_by';
                    $columns = $insert.', return_evidence, recorded_at';
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
                $menuTables = [
                    'pnae_food_genres' => 'id, name, recorded_by',
                    'pnae_recipe_versions' => 'id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by',
                    'pnae_menu_versions' => 'id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by',
                    'pnae_menu_exceptions' => 'id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by',
                    'pnae_menu_served_versions' => 'id, school_id, menu_version_id, service_on, meal_code, recorded_by',
                    'assessment_launch_windows' => 'id, school_year_id, academic_period_id, school_id, stage_group, revision, previous_version_id, opens_on, closes_on, recorded_by, reason',
                    'pnae_meal_execution_versions' => 'id, school_id, menu_version_id, service_on, meal_code, revision, previous_version_id, status, planned_portions, produced_portions, served_portions, leftover_portions, served_version_id, reason_code, revision_reason_code, recorded_by',
                ];
                foreach ($menuTables as $table => $insert) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $insert.', recorded_at'.($table === 'pnae_menu_served_versions' ? ', served_recipes' : '')
                        .($table === 'assessment_launch_windows' ? ', year_starts_on, year_ends_on' : '');
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
                $supportTables = [
                    'aee_offer_versions' => 'id, offer_id, enrollment_id, school_id, school_year_id, revision, previous_version_id, active, staff_member_id, function_code, space_code, weekday, start_minute, end_minute, valid_from, valid_until, recorded_by',
                    'aee_session_versions' => 'id, offer_version_id, offer_id, session_on, revision, previous_version_id, outcome_code, cancellation_code, presence_code, pedagogical_note, recorded_by',
                    'school_support_needs' => 'id, enrollment_id, school_id, school_year_id, function_code, valid_from, valid_until, recorded_by',
                    'school_support_decisions' => 'id, need_id, revision, previous_version_id, decision_code, effective_on, recorded_by',
                    'school_support_assignments' => 'id, need_id, decision_id, revision, previous_version_id, staff_member_id, valid_from, valid_until, recorded_by',
                    'school_support_absences' => 'id, assignment_id, staff_member_id, school_id, absent_on, recorded_by',
                    'school_support_substitutions' => 'id, assignment_id, absence_id, substitute_staff_member_id, service_on, revision, previous_version_id, recorded_by',
                ];
                foreach ($supportTables as $table => $insert) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() === null) {
                        continue;
                    }
                    $object = $this->ident($table);
                    $columns = $insert.', recorded_at';
                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
            }

            if ($auditTable === 'audit_logs') {
                $archiveTables = [
                    'archive_documents' => 'id, school_id, student_id, custody_enrollment_id, school_year_id, series, source_type, status, recorded_by, recorded_at, origin_year_from, origin_year_until',
                    'archive_originals' => 'id, document_id, school_id, student_id, storage_key, mime_type, size_bytes, sha256, received_at, status',
                    'archive_document_versions' => 'id, document_id, school_id, student_id, original_id, version_number, previous_version_number, received_at, received_by, source_type, document_date, digitized_on, reason_code, status',
                ];
                foreach ($archiveTables as $table => $columns) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() !== null) {
                        $object = $this->ident($table);
                        $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                        $db->exec("REVOKE UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                        $db->exec("GRANT SELECT, INSERT, UPDATE (status) ON TABLE public.{$object} TO {$application}");
                    }
                }
            }

            // Apenas a base central mantem as tabelas efemeras do Laravel.
            // Logout, limpeza de sessoes, cache e filas precisam de DELETE,
            // mas isso nunca se estende a usuarios, matriculas ou auditoria.
            if ($auditTable === 'audit_logs') {
                $check->execute(['public.student_merges']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("REVOKE ALL ON TABLE public.student_merges FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT, UPDATE (reverted_by, reverted_at, revert_reason) ON TABLE public.student_merges TO {$application}");
                }
                $check->execute(['public.student_merge_moves']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("REVOKE ALL ON TABLE public.student_merge_moves FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ON TABLE public.student_merge_moves TO {$application}");
                }

                // PI01: somente inserções nas fichas e versões. Configuração e
                // anonimização definitiva pertencem à conta administrativa.
                foreach ([
                    'pi_settings' => 'SELECT',
                    'pi_batches' => 'SELECT, INSERT',
                    'pi_referrals' => 'SELECT, INSERT',
                    'pi_match_suggestions' => 'SELECT, INSERT',
                    'pi_status_versions' => 'SELECT, INSERT',
                    'pi_anonymous_totals' => 'SELECT',
                    'pi_contacts' => 'SELECT, INSERT',
                    'pi_waitlist_links' => 'SELECT, INSERT',
                    'pi_feedback_versions' => 'SELECT, INSERT',
                    'pi_events' => 'SELECT, INSERT',
                ] as $table => $permission) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() !== null) {
                        $object = $this->ident($table);
                        $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                        $db->exec("GRANT {$permission} ON TABLE public.{$object} TO {$application}");
                    }
                }
                $check->execute(['public.pi_referrals']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("REVOKE ALL ON FUNCTION public.pi_anonymize_expired() FROM {$application}, PUBLIC");
                }

                // BOLSA02: cadastro social individual.
                // A aplicação não pode excluir registros, mudar a
                // identidade do estudante ou conceder designações.
                $check->execute(['public.student_social_benefits']);

                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('student_social_benefits');

                    $columns = 'student_id, nis, beneficiary, revision, updated_by, updated_at';

                    $mutable = 'nis, beneficiary, revision, updated_by, updated_at';

                    $db->exec(
                        "REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "GRANT SELECT, INSERT ({$columns}), UPDATE ({$mutable}) ON TABLE public.{$object} TO {$application}"
                    );
                }

                // Designação municipal administrada fora da conta web.
                $check->execute([
                    'public.social_benefit_operator_assignments',
                ]);

                if ($check->fetchColumn() !== null) {
                    $object = $this->ident(
                        'social_benefit_operator_assignments'
                    );

                    $columns = 'membership_id, designated_by, designated_at, revoked_at';

                    $db->exec(
                        "REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC"
                    );

                    $db->exec(
                        "GRANT SELECT ON TABLE public.{$object} TO {$application}"
                    );
                }
                // EJA02: a política municipal é configurada por autoridade
                // administrativa, nunca pela conta web.
                $check->execute(['public.eja_completion_policies']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('eja_completion_policies');
                    $columns = 'id, version, inep_stage_code, required_minutes, confirmation_role, normative_reference, curricular_requirements, recorded_by, recorded_at';

                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT ON TABLE public.{$object} TO {$application}");
                }

                // EJA02: decisões acadêmicas imutáveis, sem UPDATE, DELETE
                // ou TRUNCATE. A confirmação temporal pertence ao banco.
                $check->execute(['public.student_eja_completion_versions']);
                if ($check->fetchColumn() !== null) {
                    $object = $this->ident('student_eja_completion_versions');
                    $insert = 'id, student_id, school_id, school_year_id, student_enrollment_id, policy_id, inep_stage_code, version, previous_version_id, decision, required_minutes, recognized_minutes, completed_on, recognized_units, evidence_sha256, reason_code, confirmed_by';
                    $columns = $insert.', previous_version_number, confirmed_at';

                    $db->exec("REVOKE ALL ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("REVOKE INSERT ({$columns}), UPDATE ({$columns}) ON TABLE public.{$object} FROM {$application}, PUBLIC");
                    $db->exec("GRANT SELECT, INSERT ({$insert}) ON TABLE public.{$object} TO {$application}");
                }
            }
            if ($auditTable === 'platform_audit_logs') {
                foreach (['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens'] as $table) {
                    $check->execute(['public.'.$table]);
                    if ($check->fetchColumn() !== null) {
                        $db->exec('GRANT DELETE ON TABLE public.'.$this->ident($table)." TO {$application}");
                    }
                }
                // E15: tirar uma escola do vínculo apaga só a linha de escopo;
                // o vínculo e a conta seguem sem DELETE, e a troca é auditada.
                $check->execute(['public.school_scopes']);
                if ($check->fetchColumn() !== null) {
                    $db->exec("GRANT DELETE ON TABLE public.school_scopes TO {$application}");
                }
            }

            $db->exec('REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM PUBLIC');
            $db->exec("REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM {$application}");
            $db->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$application}");

            // Futuras tabelas, inclusive novas tabelas de auditoria, nao
            // recebem UPDATE por padrao. Depois de migrar, rode novamente
            // para liberar UPDATE somente nas tabelas operacionais existentes.
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} REVOKE ALL ON TABLES FROM {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public REVOKE ALL ON TABLES FROM {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public GRANT SELECT, INSERT ON TABLES TO {$application}");
            $db->exec("ALTER DEFAULT PRIVILEGES FOR ROLE {$migration} IN SCHEMA public GRANT USAGE, SELECT ON SEQUENCES TO {$application}");

            $db->commit();
        } catch (Throwable $exception) {
            $db->rollBack();

            throw $exception;
        }
    }

    private function ident(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }
}
