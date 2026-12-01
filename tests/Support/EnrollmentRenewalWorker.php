<?php

// Processo isolado exclusivamente para o ensaio PostgreSQL descartável.
use App\Academics\EnrollmentRenewal;
use App\Audit\AuditActor;
use App\Models\Platform\Municipality;
use App\Models\Tenant\SchoolClass;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ([$input['tenant']['database'], $input['platform']['database']] as $database) {
    if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $database)) {
        throw new RuntimeException('Banco não descartável.');
    }
}
config()->set('database.connections.platform', $input['platform']);
config()->set('tenancy.connections', [$input['municipality']['db_key'] => $input['tenant']]);
config()->set('tenancy.deployed_db_key', $input['municipality']['db_key']);
$municipality = new Municipality;
$municipality->forceFill($input['municipality']);
$municipality->exists = true;
$app->make(TenantContext::class)->runFor($municipality, function () use ($app, $input): void {
    $app->make(AuditActor::class)->runAs($input['actor'], function () use ($app, $input): void {
        DB::connection('tenant')->select("SELECT set_config('application_name', ?, false)", [$input['label']]);
        DB::connection('tenant')->statement("SET lock_timeout = '15s'");
        echo "ready\n";
        try {
            $summary = $app->make(EnrollmentRenewal::class)->renew(SchoolClass::query()->findOrFail($input['source']),
                [$input['entry'] => $input['destination']], $input['year']);
            echo $summary['renewed'] === 1 ? "accepted\n" : "conflict\n";
        } catch (ValidationException $exception) {
            echo isset($exception->errors()['destinos']) ? "conflict\n" : "invalid\n";
        }
    });
});
