<?php
// Ensaio exclusivamente em runner descartável, sem dados ou discos reais.
use App\Audit\AuditActor;
use App\Models\Platform\Municipality;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Photos\IdentificationPhoto;
use App\Photos\PhotoDeletionRecovery;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
check(getenv('GITHUB_ACTIONS') === 'true' && getenv('APP_ENV') === 'testing'
    && getenv('PLATFORM_DB_HOST') === '127.0.0.1'
    && getenv('PLATFORM_DB_DATABASE') === 'astuti_platform_test'
    && getenv('TENANCY_TEST_DB_A') === 'astuti_tenant_a_test'
    && getenv('TENANCY_TEST_DB_B') === 'astuti_tenant_b_test', 'Runner descartável obrigatório.');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$municipality = Municipality::query()->where('slug','municipio-a')->sole();
$actor = User::query()->where('email','secretaria-qa@example.invalid')->sole();
$context = app(TenantContext::class);
$context->enter($municipality);
app(AuditActor::class)->enter($actor->id);
check(DB::connection('tenant')->selectOne('select current_database() as db')->db === 'astuti_tenant_a_test','Banco incorreto.');
$photos = app(IdentificationPhoto::class);
$recovery = app(PhotoDeletionRecovery::class);
$disk = Storage::disk('local');
$state = storage_path('app/private/qa-recovery-state.json');
$mode = $argv[1] ?? '';

function jpeg(): string {
    $img = imagecreatetruecolor(240,320);
    imagefill($img,0,0,imagecolorallocate($img,40,120,180));
    ob_start();
    imagejpeg($img);
    $bytes = ob_get_clean();
    imagedestroy($img);
    return $bytes;
}

if ($mode === 'prepare') {
    check($recovery->pending() === [],'Fila inicial não vazia.');
    check($disk->allFiles('fotos') === [],'Disco inicial não vazio.');
    $discard = $photos->storeContents(jpeg(),'municipio-a/alunos');
    $mock = Mockery::mock(Filesystem::class);
    $mock->shouldReceive('delete')->twice()->with($discard)->andReturnFalse();
    Storage::set('local',$mock);
    try {
        $photos->delete($discard);
        Mockery::close();
    } finally {
        Storage::set('local',$disk);
    }
    check($recovery->pending() === [$discard] && $disk->exists($discard),'Falha não registrada.');
    $archived = Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Aluno Arquivado Fictício QA']);
    $archivedPath = $photos->storeContents(jpeg(),'municipio-a/alunos');
    $archived->forceFill(['photo_path'=>$archivedPath,'photo_updated_at'=>now()])->save();
    $archived->deleteWithReason('Arquivamento fictício para ensaio de recuperação',$actor->id);
    $guardian = Guardian::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Responsável Fictício QA','phone'=>'11987654321']);
    $guardianPath = $photos->storeContents(jpeg(),'municipio-a/responsaveis');
    $guardian->forceFill(['photo_path'=>$guardianPath,'photo_updated_at'=>now()])->save();
    $student = Student::query()->create(['id'=>(string)Str::uuid(),'full_name'=>'Aluno Fictício QA']);
    $authorized = StudentPickupAuthorization::query()->create(['id'=>(string)Str::uuid(),'student_id'=>$student->id,'full_name'=>'Autorizado Fictício QA','phone'=>'11987654321']);
    $authorizedPath = $photos->storeContents(jpeg(),'municipio-a/autorizados');
    $authorized->forceFill(['photo_path'=>$authorizedPath,'photo_updated_at'=>now()])->save();
    $unmarked = $photos->storeContents(jpeg(),'municipio-a/alunos');
    $other = $photos->storeContents(jpeg(),'municipio-b/alunos');
    foreach ([$archivedPath,$guardianPath,$authorizedPath,$other] as $p) $recovery->remember($p);
    $protected = [$archivedPath,$guardianPath,$authorizedPath];
    check(count($recovery->pending()) === 4,'Fila deveria conter descartada e três referências protegidas.');
    check(file_put_contents($state,json_encode(compact('discard','protected','unmarked','other'),JSON_THROW_ON_ERROR)) !== false,'Estado fictício não gravado.');
    echo "OK falha real simulada no adaptador: marcador privado persistido; três referências protegidas e dois arquivos fora da fila.\n";
    exit(0);
}

$data = json_decode(file_get_contents($state),true,512,JSON_THROW_ON_ERROR);
$discard = $data['discard'];
$protected = $data['protected'];
$expected = [...$protected,$discard];
sort($expected);
if ($mode === 'unavailable') {
    check($recovery->pending() === $expected,'Marcador não persistiu entre processos.');
    $mock = Mockery::mock(Filesystem::class);
    $mock->shouldReceive('delete')->once()->with($discard)->andReturnFalse();
    Storage::set('local',$mock);
    $context->leave();
    try {
        check(Artisan::call('astuti:fotos-recuperar-exclusoes',['municipio'=>'municipio-a','--confirmar'=>'RECUPERAR-EXCLUSOES']) === 1,'Falha persistente não sinalizada.');
        Mockery::close();
    } finally {
        Storage::set('local',$disk);
        $context->enter($municipality);
    }
    check($recovery->pending() === $expected,'Marcador perdido na nova falha.');
    foreach ([$discard,...$protected,$data['unmarked'],$data['other']] as $p) check($disk->exists($p),'Arquivo removido indevidamente.');
    echo "OK processo independente: falha persistente preserva marcador e arquivos; nenhuma tentativa em referência protegida.\n";
    exit(0);
}

check($mode === 'verify','Modo inválido.');
sort($protected);
check(!$disk->exists($discard),'Exclusão descartada não recuperada.');
check($recovery->pending() === $protected,'Marcador recuperado não foi removido ou referência protegida perdida.');
foreach ([...$protected,$data['unmarked'],$data['other']] as $p) check($disk->exists($p),'Arquivo fora do escopo removido.');
check(Student::onlyTrashed()->where('photo_path',$data['protected'][0])->exists(),'Referência arquivada alterada.');
check(Guardian::query()->where('photo_path',$data['protected'][1])->exists(),'Referência responsável alterada.');
check(StudentPickupAuthorization::query()->where('photo_path',$data['protected'][2])->exists(),'Referência autorizado alterada.');
$context->leave();
check(Artisan::call('astuti:fotos-recuperar-exclusoes',['municipio'=>'municipio-a','--confirmar'=>'RECUPERAR-EXCLUSOES']) === 1,'Referências pendentes não sinalizadas.');
$context->enter($municipality);
check($recovery->pending() === $protected && !$disk->exists($discard),'Reprocessamento não idempotente.');
foreach ([...$protected,$data['unmarked'],$data['other']] as $p) check($disk->exists($p),'Reprocessamento apagou arquivo protegido.');
echo "OK recuperação após reinício: descartada excluída, marcador removido, aluno arquivado/guardião/autorizado preservados, arquivos fora da fila intactos, reprocessamento idempotente.\n";
