<?php
// Controllers reais, duas sessões PostgreSQL, runner descartável.
use App\Audit\AuditActor;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\StudentExitController;
use App\Http\Controllers\StudentPickupAuthorizationController;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentExit;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Photos\IdentificationPhoto;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function verify(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
verify(getenv('GITHUB_ACTIONS') === 'true' && getenv('APP_ENV') === 'testing'
    && getenv('PLATFORM_DB_HOST') === '127.0.0.1'
    && getenv('PLATFORM_DB_DATABASE') === 'astuti_platform_test'
    && getenv('TENANCY_TEST_DB_A') === 'astuti_tenant_a_test'
    && getenv('TENANCY_TEST_DB_B') === 'astuti_tenant_b_test', 'Runner descartável obrigatório.');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$municipality = Municipality::query()->where('slug','municipio-a')->sole();
$secretary = User::query()->where('email','secretaria-qa@example.invalid')->sole();
$teacher = User::query()->where('email','professor-qa@example.invalid')->sole();
$actor = (($argv[1] ?? '') === 'worker' && ($argv[5] ?? '') === 'exit') ? $teacher : $secretary;
app(TenantContext::class)->enter($municipality);
app(AuditActor::class)->enter($actor->id);
Auth::setUser($actor);
$db = DB::connection('tenant');
verify($db->selectOne('select current_database() as db')->db === 'astuti_tenant_a_test','Banco incorreto.');
$db->statement("SET statement_timeout = '35s'");
$school = '11111111-1111-4111-8111-111111111111';
$session = app('session')->driver('array');
$session->start();
app('redirect')->setSession($session);

function operation(string $type,string $student,string $person,string $link,string $op): string {
    global $municipality,$school,$session,$actor;
    $req = Request::create('/qa-retirada','POST',$op === 'exit' ? ['pessoa'=>$type.':'.$person] : ['motivo'=>'Revogação fictícia para ensaio de concorrência.']);
    $req->attributes->set('astuti.municipality',$municipality);
    $req->setLaravelSession($session);
    $req->setUserResolver(fn () => $actor);
    app()->instance('request',$req);
    app('url')->setRequest($req);
    try {
        $res = $op === 'exit'
            ? app(StudentExitController::class)->store($req,$municipality->slug,$school,$student)
            : ($type === 'guardian'
                ? app(GuardianController::class)->unlink($req,$municipality->slug,$school,$student,$link,app(IdentificationPhoto::class))
                : app(StudentPickupAuthorizationController::class)->remove($req,$municipality->slug,$school,$student,$link,app(IdentificationPhoto::class)));
        verify($res->isRedirection(),'Resposta inesperada.');
        return 'accepted';
    } catch (ValidationException $e) {
        verify($op === 'exit' && isset($e->errors()['pessoa']) && str_contains($e->errors()['pessoa'][0],'não está autorizada'),'Validação inesperada.');
        return 'denied';
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$type,$student,$person,$op,$link,$slot,$marker] = array_slice($argv,2);
    $db->statement("SET application_name = 'astuti-exit-qa-".$slot."'");
    if ($slot === 'a') {
        AuditLog::creating(function (AuditLog $event) use ($op,$link,$marker,$db): void {
            if ($op === 'exit' ? $event->action !== 'student_exit.recorded' : ($event->action !== 'deleted' || $event->auditable_id !== $link)) return;
            verify($db->transactionLevel()>0,'Auditoria fora da transação.');
            file_put_contents($marker,(string)$db->selectOne('select pg_backend_pid() as pid')->pid);
            $deadline=microtime(true)+25;
            while (!is_file($marker.'.release') && microtime(true)<$deadline) usleep(50000);
            verify(is_file($marker.'.release'),'Barreira não liberada.');
        });
    }
    echo 'worker '.$slot.' '.operation($type,$student,$person,$link,$op)."\n";
    exit(0);
}

$year=SchoolYear::query()->sole();
foreach (['guardian','authorization'] as $type) {
    foreach ([['revoke','exit'],['exit','revoke']] as [$first,$second]) {
        $student=Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Aluno Fictício Retirada QA']);
        StudentEnrollment::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'school_id'=>$school,'school_year_id'=>$year->id,'status'=>'active']);
        $sibling=null;
        if ($type==='guardian') {
            $p=Guardian::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Responsável Fictício QA','phone'=>'11987654321']);
            $l=StudentGuardian::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'guardian_id'=>$p->id,'relationship'=>'mother','is_legal_guardian'=>true]);
            $sibling=Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Irmão Fictício QA']);
            StudentEnrollment::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$sibling->id,'school_id'=>$school,'school_year_id'=>$year->id,'status'=>'active']);
            StudentGuardian::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$sibling->id,'guardian_id'=>$p->id,'relationship'=>'mother','is_legal_guardian'=>true]);
            $link=$l->id;
        } else {
            $p=StudentPickupAuthorization::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'full_name'=>'Autorizado Fictício QA','phone'=>'11987654321','document'=>'DOC-FICTICIO-QA','notes'=>'OBS-FICTICIA-QA','expires_at'=>today()]);
            $link=$p->id;
        }
        $marker=tempnam(sys_get_temp_dir(),'qa-exit-barrier-');
        unlink($marker);
        $processes=[];$logs=[];
        try {
            foreach (['a'=>$first,'b'=>$second] as $slot=>$op) {
                $log=$marker.'.'.$slot.'.log';$logs[]=$log;
                $proc=proc_open([PHP_BINARY,__FILE__,'worker',$type,$student->id,$p->id,$op,$link,$slot,$marker],[0=>['file','/dev/null','r'],1=>['file',$log,'w'],2=>['file',$log,'a']],$pipes);
                verify(is_resource($proc),'Worker não iniciou.');$processes[$slot]=$proc;
                if ($slot==='a') {
                    $deadline=microtime(true)+12;
                    while (!is_file($marker) && microtime(true)<$deadline) usleep(50000);
                    verify(is_file($marker),'Worker A não atingiu barreira: '.substr((string)file_get_contents($log),-1200));
                }
            }
            $pid=(int)file_get_contents($marker);
            verify($pid>0,'PID inválido.');
            $deadline=microtime(true)+12;$blocked=false;
            do {
                $db->selectOne('select pg_stat_clear_snapshot()');
                $waiting=$db->selectOne("select count(*) as total from pg_stat_activity where datname=current_database() and application_name='astuti-exit-qa-b' and ?::integer=any(pg_blocking_pids(pid))",[$pid]);
                if ((int)$waiting->total===1) {$blocked=true;break;}
                usleep(50000);
            } while(microtime(true)<$deadline);
            verify($blocked,'Bloqueio real não observado.');
            touch($marker.'.release');
            foreach ($processes as $slot=>$proc) {
                $code=proc_close($proc);unset($processes[$slot]);
                $output=(string)file_get_contents($marker.'.'.$slot.'.log');
                $expect=$slot==='b' && $first==='revoke' ? 'denied' : 'accepted';
                verify($code===0 && str_contains($output,'worker '.$slot.' '.$expect),'Worker falhou: '.substr($output,-1200));
            }
            $exits=StudentExit::query()->where('student_id',$student->id)->get();
            verify($exits->count()===($first==='exit'?1:0),'Quantidade de saídas indevida.');
            if ($first==='exit') {
                $exit=$exits->sole();
                verify($exit->recorded_by===$teacher->id && $exit->person_id===$p->id,'Autoria ou pessoa incorreta.');
                $event=AuditLog::query()->where('action','student_exit.recorded')->where('auditable_id',$exit->id)->sole();
                verify($event->user_id===$teacher->id && $event->role==='teacher' && !array_key_exists('phone',$event->after) && !array_key_exists('document',$event->after) && !array_key_exists('notes',$event->after),'Auditoria de saída incorreta.');
            }
            $model=$type==='guardian'?StudentGuardian::class:StudentPickupAuthorization::class;
            verify(!$model::query()->whereKey($link)->exists(),'Revogação não efetivada.');
            $event=AuditLog::query()->where('action','deleted')->where('auditable_id',$link)->sole();
            verify($event->user_id===$secretary->id && $event->role==='school_secretary','Autoria da revogação incorreta.');
            if ($type==='authorization') {
                foreach (['phone','document','notes'] as $field) verify(($event->before[$field]??null)==='[REDACTED]','Campo privado não mascarado.');
            }
            if ($sibling!==null) verify(StudentGuardian::query()->where('student_id',$sibling->id)->where('guardian_id',$p->id)->exists(),'Vínculo do irmão removido.');
            $exitAudit=AuditLog::query()->where('action','student_exit.recorded')->where('after->student_id',$student->id)->count();
            verify($exitAudit===$exits->count(),'Auditoria de saída sem registro correspondente.');
            echo "OK {$type} {$first}/{$second}: bloqueio PostgreSQL real, autorização revalidada, saída e auditoria coerentes, autoria preservada.\n";
        } finally {
            touch($marker.'.release');
            foreach ($processes as $proc) if (is_resource($proc)) {proc_terminate($proc);proc_close($proc);}
            foreach ([$marker,$marker.'.release',...$logs] as $f) if(is_file($f)) unlink($f);
        }
    }
}
