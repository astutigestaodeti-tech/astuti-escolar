<?php

// Processo isolado: somente bancos descartáveis, parâmetros pelo stdin.
use App\Models\Platform\Municipality;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\StudentMergeService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ([$input['tenant']['database'], $input['platform']['database']] as $database) {
    if (! preg_match('/\A[a-z0-9_]+_test\z/D', $database)) {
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
    DB::connection('tenant')->statement("SET lock_timeout = '20s'");
    $actor = User::query()->findOrFail($input['actor']);
    $request = Request::create('/teste-unificacao', 'POST');
    $session = new Store('unificacao-concorrente', new ArraySessionHandler(120));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $actor);
    $app->make(TwoFactorSession::class)->markVerified($request, $actor);
    echo "ready\n";
    flush();
    try {
        $app->make(StudentMergeService::class)->merge(
            $request, $input['kept'], $input['merged'], $input['sha'], 'Conferência concorrente fictícia', true,
        );
        echo "accepted\n";
    } catch (ValidationException $exception) {
        echo isset($exception->errors()['unificacao']) ? "conflict\n" : "invalid\n";
    }
});
