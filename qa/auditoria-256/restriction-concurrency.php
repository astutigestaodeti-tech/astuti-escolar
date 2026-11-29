<?php
// Ensaio descartável, dois processos, controllers reais, sem HTTP middleware.
use App\Audit\AuditActor;
use App\Http\Controllers\StudentExitController;
use App\Http\Controllers\StudentPickupRestrictionController;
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
use App\Security\TwoFactorSession;
use App\Students\PickupRestriction;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function verify(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }
verify(getenv('GITHUB_ACTIONS') === 'true' && getenv('APP_ENV') === 'testing'
    && getenv('PLATFORM_DB_HOST') === '127.0.0.1' && getenv('PLATFORM_DB_DATABASE') === 'astuti_platform_test'
    && getenv('TENANCY_TEST_DB_A') === 'astuti_tenant_a_test' && getenv('TENANCY_TEST_DB_B') === 'astuti_tenant_b_test', 'Runner descartável obrigatório.');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$municipality = Municipality::query()->where('slug','municipio-a')->sole();
$director = User::query()->where('email','secretaria-qa@example.invalid')->sole();
$teacher = User::query()->where('email','professor-qa@example.invalid')->sole();
$actor = (($argv[1] ?? '') === 'worker' && ($argv[5] ?? '') === 'exit') ? $teacher : $director;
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

function operation(string $student,string $person,string $restriction,string $op): string {
    global $municipality,$school,$session,$actor;
    $payload = $op === 'exit' ? ['pessoa'=>'authorization:'.$person] : ['confirmed'=>'1'];
    if ($op === 'create') $payload['target'] = 'unknown';
    if ($op === 'verify') {
        $candidate = StudentPickupAuthorization::query()->findOrFail($person);
        $payload['target'] = app(PickupRestriction::class)->token($student,$candidate);
    }
    $req = Request::create('/qa-retirada','POST',$payload);
    $req->attributes->set('astuti.municipality',$municipality);
    $req->setLaravelSession($session);
    $req->setUserResolver(fn () => $actor);
    app()->instance('request',$req);
    app('url')->setRequest($req);
    app(TwoFactorSession::class)->markVerified($req,$actor);
    try {
        $ctl = app(StudentPickupRestrictionController::class);
        $res = match($op) {
            'exit'=>app(StudentExitController::class)->store($req,$municipality->slug,$school,$student),
            'create'=>$ctl->store($req,$municipality->slug,$school,$student),
            'clear'=>$ctl->clearCandidates($req,$municipality->slug,$school,$student,$restriction),
            'verify'=>$ctl->verifyCandidate($req,$municipality->slug,$school,$student,$restriction),
            'close'=>$ctl->close($req,$municipality->slug,$school,$student,$restriction),
        };
        verify($res->isRedirection(),'Resposta inesperada.');
        return 'accepted';
    } catch (ValidationException $e) {
        verify($op === 'exit' && isset($e->errors()['pessoa']) && str_contains($e->errors()['pessoa'][0],'não está autorizada'),'Validação inesperada.');
        return 'denied';
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$student,$person,$restriction,$op,$slot,$marker] = array_slice($argv,2);
    $db->statement("SET application_name = 'astuti-restriction-qa-".$slot."'");
    if ($slot==='a') {
        // A barreira observa o SELECT FOR UPDATE real, não cria um lock artificial.
        $seen=false;
        DB::listen(function(QueryExecuted $q) use (&$seen,$db,$marker): void {
            if ($seen || $q->connectionName!=='tenant' || !str_contains(strtolower($q->sql),'from "students"') || !str_contains(strtolower($q->sql),'for update')) return;
            $seen=true;
            verify($db->transactionLevel()>0,'Lock fora da transação.');
            file_put_contents($marker,(string)$db->selectOne('select pg_backend_pid() as pid')->pid);
            $deadline=microtime(true)+25;
            while (!is_file($marker.'.release') && microtime(true)<$deadline) usleep(50000);
            verify(is_file($marker.'.release'),'Barreira não liberada.');
        });
    }
    echo 'worker '.$slot.' '.operation($student,$person,$restriction,$op)."\n";
    exit(0);
}

$year=SchoolYear::query()->sole();
foreach (['create','clear','verify','close'] as $change) {
    foreach ([[$change,'exit'],['exit',$change]] as [$first,$second]) {
        $student=Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Aluno Fictício Restrição QA']);
        StudentEnrollment::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'school_id'=>$school,'school_year_id'=>$year->id,'status'=>'active']);
        $g=Guardian::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Responsável Fictício QA','phone'=>'11987654321']);
        StudentGuardian::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'guardian_id'=>$g->id,'relationship'=>'mother','is_legal_guardian'=>true]);
        $p=StudentPickupAuthorization::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'full_name'=>'Pessoa Fictícia QA','phone'=>'11987654321','document'=>'DOC-FICTICIO-QA','expires_at'=>today()]);
        $rid=(string)Str::uuid();
        if ($change!=='create') {
            $verified=$change==='clear'?[app(PickupRestriction::class)->fingerprint($student->id,$p)]:[];
            $db->table('student_pickup_restrictions')->insert(['id'=>$rid,'student_id'=>$student->id,'blocked_type'=>'guardian','blocked_id'=>$g->id,'recorded_by'=>$director->id,'recorded_at'=>now(),'verified_candidates'=>json_encode($verified,JSON_THROW_ON_ERROR)]);
        }
        $marker=tempnam(sys_get_temp_dir(),'qa-restriction-barrier-'); unlink($marker);
        $processes=[];$logs=[];
        $allowedBefore=in_array($change,['create','clear'],true);
        $allowed=$first==='exit'?$allowedBefore:!$allowedBefore;
        try {
            foreach (['a'=>$first,'b'=>$second] as $slot=>$op) {
                $log=$marker.'.'.$slot.'.log';$logs[]=$log;
                $proc=proc_open([PHP_BINARY,__FILE__,'worker',$student->id,$p->id,$rid,$op,$slot,$marker],[0=>['file','/dev/null','r'],1=>['file',$log,'w'],2=>['file',$log,'a']],$pipes);
                verify(is_resource($proc),'Worker não iniciou.');$processes[$slot]=$proc;
                if ($slot==='a') {
                    $deadline=microtime(true)+12;
                    while (!is_file($marker) && microtime(true)<$deadline) usleep(50000);
                    verify(is_file($marker),'Worker A não atingiu barreira: '.substr((string)file_get_contents($log),-1200));
                }
            }
            $pid=(int)file_get_contents($marker);verify($pid>0,'PID inválido.');
            $deadline=microtime(true)+12;$blocked=false;
            do {
                $db->selectOne('select pg_stat_clear_snapshot()');
                $waiting=$db->selectOne("select count(*) as total from pg_stat_activity where datname=current_database() and application_name='astuti-restriction-qa-b' and ?::integer=any(pg_blocking_pids(pid))",[$pid]);
                if ((int)$waiting->total===1) {$blocked=true;break;}
                usleep(50000);
            } while(microtime(true)<$deadline);
            verify($blocked,'Bloqueio real não observado.');
            touch($marker.'.release');
            foreach ($processes as $slot=>$proc) {
                $code=proc_close($proc);unset($processes[$slot]);
                $op=$slot==='a'?$first:$second;
                $expect=$op==='exit'&&!$allowed?'denied':'accepted';
                verify($code===0 && str_contains((string)file_get_contents($marker.'.'.$slot.'.log'),'worker '.$slot.' '.$expect),'Worker falhou: '.substr((string)file_get_contents($marker.'.'.$slot.'.log'),-1200));
            }
            $record=$db->table('student_pickup_restrictions')->where('student_id',$student->id)->sole();
            verify(($record->closed_at!==null)===($change==='close'),'Estado de encerramento incorreto.');
            verify(count(json_decode($record->verified_candidates,true,flags:JSON_THROW_ON_ERROR))===($change==='verify'?1:0),'Conferências incoerentes.');
            verify($change!=='close'||$record->closed_by===$director->id,'Autoria do encerramento incorreta.');
            $action=match($change){'create'=>'created','clear'=>'candidates_cleared','verify'=>'candidate_verified','close'=>'closed'};
            $event=AuditLog::query()->where('auditable_id',$record->id)->where('action','pickup_restriction.'.$action)->sole();
            verify($event->user_id===$director->id && $event->role==='school_director','Autoria de restrição incorreta.');
            verify(!array_key_exists('verified_candidates',$event->after)&&!array_key_exists('document',$event->after),'Auditoria expôs dados privados.');
            $exits=StudentExit::query()->where('student_id',$student->id)->get();
            verify($exits->count()===($allowed?1:0),'Quantidade de saídas indevida.');
            if($allowed){
                $exit=$exits->sole();
                verify($exit->recorded_by===$teacher->id&&$exit->person_id===$p->id,'Autoria de saída incorreta.');
                $audit=AuditLog::query()->where('auditable_id',$exit->id)->where('action','student_exit.recorded')->sole();
                verify($audit->user_id===$teacher->id&&$audit->role==='teacher','Auditoria de saída incorreta.');
            }
            verify(AuditLog::query()->where('action','student_exit.recorded')->where('after->student_id',$student->id)->count()===$exits->count(),'Auditoria de saída sem registro correspondente.');
            verify(StudentGuardian::query()->where('student_id',$student->id)->where('guardian_id',$g->id)->exists(),'Vínculo familiar alterado.');
            echo "OK {$first}/{$second}: bloqueio real PostgreSQL, saída ".($allowed?'permitida':'recusada').", autoria e auditoria coerentes.\n";
        } finally {
            touch($marker.'.release');
            foreach ($processes as $proc) if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
            foreach ([$marker,$marker.'.release',...$logs] as $file) if(is_file($file)) unlink($file);
        }
    }
}
