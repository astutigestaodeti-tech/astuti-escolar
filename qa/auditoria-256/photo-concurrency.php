<?php
// Ensaio de controller real e PostgreSQL, exclusivamente runner descartável.
use App\Audit\AuditActor;
use App\Http\Controllers\IdentificationPhotoController;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Photos\IdentificationPhoto;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function verify(bool $ok, string $why): void {
    if (! $ok) throw new RuntimeException($why);
}
verify(getenv('GITHUB_ACTIONS') === 'true' && getenv('APP_ENV') === 'testing'
    && getenv('PLATFORM_DB_HOST') === '127.0.0.1'
    && getenv('PLATFORM_DB_DATABASE') === 'astuti_platform_test'
    && getenv('TENANCY_TEST_DB_A') === 'astuti_tenant_a_test'
    && getenv('TENANCY_TEST_DB_B') === 'astuti_tenant_b_test', 'Runner descartável obrigatório.');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$municipality = Municipality::query()->where('slug', 'municipio-a')->sole();
$actor = User::query()->where('email', 'secretaria-qa@example.invalid')->sole();
app(TenantContext::class)->enter($municipality);
app(AuditActor::class)->enter($actor->id);
Auth::setUser($actor);
$db = DB::connection('tenant');
verify($db->selectOne('select current_database() as db')->db === 'astuti_tenant_a_test', 'Base incorreta.');
$db->statement("SET statement_timeout = '35s'");
$school = '11111111-1111-4111-8111-111111111111';
$models = ['aluno'=>Student::class, 'responsavel'=>Guardian::class, 'autorizado'=>StudentPickupAuthorization::class];
$controller = app(IdentificationPhotoController::class);
$photos = app(IdentificationPhoto::class);
$session = app('session')->driver('array');
$session->start();
app('redirect')->setSession($session);

function operation(string $type, string $id, string $op, int $color = 60): void {
    global $controller, $photos, $municipality, $school, $session, $actor;
    $file = null;
    try {
        $files = [];
        if ($op === 'update') {
            $file = tempnam(sys_get_temp_dir(), 'qa-photo-');
            $img = imagecreatetruecolor(240, 320);
            imagefill($img, 0, 0, imagecolorallocate($img, $color, 100, 150));
            imagejpeg($img, $file);
            imagedestroy($img);
            $files = ['foto'=>new UploadedFile($file, 'ficticia.jpg', 'image/jpeg', null, true)];
        }
        $req = Request::create('/qa-fotos', 'POST', [], [], $files);
        $req->attributes->set('astuti.municipality', $municipality);
        $req->setLaravelSession($session);
        $req->setUserResolver(fn () => $actor);
        app()->instance('request', $req);
        app('url')->setRequest($req);
        $response = $op === 'update'
            ? $controller->update($req, $municipality->slug, $school, $type, $id, $photos)
            : $controller->destroy($req, $municipality->slug, $school, $type, $id, $photos);
        verify($response->isRedirection(), 'Operação não redirecionou.');
    } finally {
        if ($file !== null) unlink($file);
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$type, $id, $op, $slot, $marker] = array_slice($argv, 2);
    $model = $models[$type];
    $db->statement("SET application_name = 'astuti-photo-qa-".$slot."'");
    \Illuminate\Support\Carbon::setTestNow(now()->addSeconds($slot === 'a' ? 5 : 10));
    if ($slot === 'a') {
        $model::updated(function ($record) use ($id, $marker, $db): void {
            if ($record->getKey() !== $id || ! $record->wasChanged('photo_path')) return;
            verify($db->transactionLevel() > 0, 'Sem transação no ponto de barreira.');
            file_put_contents($marker, (string) $db->selectOne('select pg_backend_pid() as pid')->pid);
            $deadline = microtime(true) + 25;
            while (! is_file($marker.'.release') && microtime(true) < $deadline) usleep(50000);
            verify(is_file($marker.'.release'), 'Barreira não liberada.');
        });
    }
    operation($type, $id, $op, $slot === 'a' ? 90 : 180);
    echo "worker {$slot} OK\n";
    exit(0);
}

$year = SchoolYear::query()->sole();
$disk = Storage::disk('local');
verify($disk->allFiles('fotos') === [], 'Disco de ensaio não vazio.');
foreach ($models as $type => $model) {
    foreach ([['update','update'], ['update','remove'], ['remove','update']] as [$first,$second]) {
        $student = Student::query()->create(['id'=>(string) Str::uuid(),'full_name'=>'Aluno Fictício QA']);
        StudentEnrollment::query()->create(['id'=>(string) Str::uuid(),'student_id'=>$student->id,'school_id'=>$school,'school_year_id'=>$year->id,'status'=>'active']);
        $entity = $student;
        if ($type === 'responsavel') {
            $entity = Guardian::query()->create(['id'=>(string) Str::uuid(),'full_name'=>'Responsável Fictício QA','phone'=>'11987654321']);
            StudentGuardian::query()->create(['id'=>(string) Str::uuid(),'student_id'=>$student->id,'guardian_id'=>$entity->id,'relationship'=>'mother','is_primary_contact'=>true]);
        } elseif ($type === 'autorizado') {
            $entity = StudentPickupAuthorization::query()->create(['id'=>(string) Str::uuid(),'student_id'=>$student->id,'full_name'=>'Autorizado Fictício QA','phone'=>'11987654321']);
        }
        $id = $entity->id;
        operation($type,$id,'update');
        $old = $model::query()->findOrFail($id)->photo_path;
        verify($disk->exists($old), 'Foto inicial ausente.');
        $baseline = AuditLog::query()->where('auditable_id',$id)->count();
        $marker = tempnam(sys_get_temp_dir(), 'qa-photo-barrier-');
        unlink($marker);
        $processes = [];
        $logs = [];
        try {
            foreach (['a'=>$first,'b'=>$second] as $slot=>$op) {
                $log = $marker.'.'.$slot.'.log';
                $logs[] = $log;
                $process = proc_open([PHP_BINARY,__FILE__,'worker',$type,$id,$op,$slot,$marker], [0=>['file','/dev/null','r'],1=>['file',$log,'w'],2=>['file',$log,'a']], $pipes);
                verify(is_resource($process), 'Worker não iniciou.');
                $processes[$slot] = $process;
                if ($slot === 'a') {
                    $deadline = microtime(true)+12;
                    while (!is_file($marker) && microtime(true)<$deadline) usleep(50000);
                    verify(is_file($marker), 'Worker A não alcançou lock: '.substr((string) file_get_contents($log),-1200));
                }
            }
            $pid = (int) file_get_contents($marker);
            verify($pid > 0, 'PID inválido.');
            $blocked = false;
            $deadline = microtime(true)+12;
            do {
                $db->selectOne('select pg_stat_clear_snapshot()');
                $waiting = $db->selectOne("select count(*) as total from pg_stat_activity where datname=current_database() and application_name='astuti-photo-qa-b' and ?::integer=any(pg_blocking_pids(pid))",[$pid]);
                if ((int)$waiting->total === 1) { $blocked = true; break; }
                usleep(50000);
            } while(microtime(true)<$deadline);
            verify($blocked,'Bloqueio PostgreSQL real não observado.');
            touch($marker.'.release');
            foreach ($processes as $slot=>$process) {
                $exit = proc_close($process);
                unset($processes[$slot]);
                $output = (string)file_get_contents($marker.'.'.$slot.'.log');
                verify($exit===0 && str_contains($output,"worker {$slot} OK"), 'Worker falhou: '.substr($output,-1200));
            }
            $last = $model::query()->findOrFail($id)->photo_path;
            verify(!$disk->exists($old),'Foto anterior órfã.');
            verify($second==='remove' ? $last===null && $disk->allFiles('fotos')===[] : $last!==null && $disk->allFiles('fotos')===[$last], 'Referência/disco divergentes.');
            $events = AuditLog::query()->where('auditable_id',$id)->get();
            verify($events->count()===$baseline+2,'Contagem de auditoria divergente.');
            foreach ($events as $event) {
                verify(!array_key_exists('photo_path',$event->after??[]) && !array_key_exists('photo_path',$event->before??[]), 'Caminho exposto em auditoria.');
            }
            $req = Request::create('/qa-fotos','GET');
            $req->attributes->set('astuti.municipality',$municipality);
            try {
                $response = $controller->show($req,$municipality->slug,$school,$type,$id);
                verify($last!==null && $response->getStatusCode()===200 && $response->headers->hasCacheControlDirective('private') && $response->headers->hasCacheControlDirective('no-store'), 'Consulta final incorreta.');
                verify(array_slice(getimagesizefromstring($response->getContent()),0,2)===[360,480], 'Dimensões incorretas.');
            } catch (NotFoundHttpException $e) {
                verify($last===null,'Foto final deveria existir.');
            }
            if ($last!==null) operation($type,$id,'remove');
            verify($disk->allFiles('fotos')===[],'Limpeza final incompleta.');
            echo "OK {$type} {$first}/{$second}: bloqueio real, referência final, disco sem órfãos, auditoria e consulta privada.\n";
        } finally {
            touch($marker.'.release');
            foreach ($processes as $process) {
                if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            }
            foreach ([$marker,$marker.'.release',...$logs] as $f) if(is_file($f)) unlink($f);
        }
    }
}
