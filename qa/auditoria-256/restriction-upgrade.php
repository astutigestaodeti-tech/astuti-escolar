<?php
// Somente bancos de teste do runner. Sem reversão destrutiva ou dados reais.
use App\Audit\AuditActor;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentExit;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function verify(bool $ok,string $message): void {if(!$ok) throw new RuntimeException($message);}
verify(getenv('GITHUB_ACTIONS')==='true' && getenv('APP_ENV')==='testing'
    && getenv('PLATFORM_DB_HOST')==='127.0.0.1' && getenv('PLATFORM_DB_DATABASE')==='astuti_platform_test'
    && getenv('TENANCY_TEST_DB_A')==='astuti_tenant_a_test' && getenv('TENANCY_TEST_DB_B')==='astuti_tenant_b_test','Bancos descartáveis obrigatórios.');
require getcwd().'/vendor/autoload.php';
$app=require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$municipality=Municipality::query()->where('slug','municipio-a')->sole();
$actor=User::query()->where('email','secretaria-qa@example.invalid')->sole();
app(TenantContext::class)->enter($municipality);
app(AuditActor::class)->enter($actor->id);
Auth::setUser($actor);
$db=DB::connection('tenant');
verify($db->selectOne('select current_database() as db')->db==='astuti_tenant_a_test','Banco incorreto.');
$state=dirname(getcwd()).'/upgrade-qa-state.json';
$table='student_pickup_restrictions';
function snapshot(): array {
    $result=[];
    foreach (['students','student_enrollments','guardians','student_guardians','student_pickup_authorizations','student_exits','audit_logs'] as $table) {
        $row=DB::connection('tenant')->selectOne('select count(*) as total, md5(coalesce(jsonb_agg(to_jsonb(t) order by t.id)::text, \'[]\')) as digest from '.$table.' t');
        $result[$table]=['total'=>(int)$row->total,'digest'=>$row->digest];
    }
    return $result;
}
$mode=$argv[1]??'';
if($mode==='seed'){
    verify(!Schema::connection('tenant')->hasTable($table),'Versão anterior já tem tabela nova.');
    $school='11111111-1111-4111-8111-111111111111';
    $student=Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Aluno Fictício Atualização QA']);
    StudentEnrollment::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'school_id'=>$school,'school_year_id'=>SchoolYear::query()->sole()->id,'status'=>'active']);
    $g=Guardian::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Responsável Fictício QA','phone'=>'11987654321']);
    StudentGuardian::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'guardian_id'=>$g->id,'relationship'=>'mother','is_legal_guardian'=>true]);
    StudentPickupAuthorization::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'full_name'=>'Pessoa Fictícia QA','phone'=>'11955554444']);
    $exit=StudentExit::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'school_id'=>$school,'person_type'=>'guardian','person_id'=>$g->id,'person_name'=>$g->full_name,'person_relationship'=>'Mãe','recorded_by'=>$actor->id,'exited_at'=>now()]);
    app(AuditTrail::class)->record('tenant','student_exit.recorded',StudentExit::class,$exit->id,null,$exit->only(['id','student_id','school_id','person_type','person_id','person_name','person_relationship','exited_at']));
    $before=snapshot();
    foreach($before as $row) verify($row['total']>0,'Fixture incompleto.');
    verify(file_put_contents($state,json_encode($before,JSON_THROW_ON_ERROR))!==false,'Snapshot falhou.');
    echo "OK versão anterior: sete tabelas existentes com registros sintéticos, contagens e hashes preservados para comparação.\n";
    exit(0);
}
$before=json_decode(file_get_contents($state),true,flags:JSON_THROW_ON_ERROR);
verify(snapshot()===$before,'Dados anteriores divergem.');
if($mode==='upgrade'){
    verify(!Schema::connection('tenant')->hasTable($table),'Migração já aplicada antes do ensaio.');
    $path=database_path('migrations/tenant/2026_11_28_000062_create_student_pickup_restrictions.php');
    verify(is_file($path),'Migration ausente.');
    $args=['--database'=>'tenant','--path'=>$path,'--realpath'=>true,'--force'=>true];
    verify(Artisan::call('migrate',$args)===0,'Migração falhou.');
    verify(Schema::connection('tenant')->hasTable($table),'Tabela não criada.');
    verify($db->table($table)->count()===0,'Migração não deveria inventar restrições.');
    verify(snapshot()===$before,'Migração alterou cadastros ou auditoria preexistente.');
    verify(Artisan::call('migrate',$args)===0,'Reexecução falhou.');
    verify($db->table('migrations')->where('migration','2026_11_28_000062_create_student_pickup_restrictions')->count()===1,'Registro de migration duplicado.');
    verify(snapshot()===$before,'Reexecução alterou dados anteriores.');
    echo "OK atualização aditiva: tabela vazia, sete tabelas preexistentes intactas, reexecução idempotente.\n";
    exit(0);
}
verify($mode==='verify','Modo inválido.');
verify(Schema::connection('tenant')->hasTable($table)&&$db->table($table)->count()===0,'Estado não persistiu.');
verify($db->table('migrations')->where('migration','2026_11_28_000062_create_student_pickup_restrictions')->count()===1,'Migration ausente.');
verify(snapshot()===$before,'Dados divergentes após reinício.');
echo "OK processo independente: migração persistida, cadastro, vínculos, autorizações, saídas e auditoria preservados.\n";
