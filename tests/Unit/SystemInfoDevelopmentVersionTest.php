<?php

namespace Tests\Unit;

use App\Support\SystemInfo;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SystemInfoDevelopmentVersionTest extends TestCase
{
    public function test_identificacao_local_do_commit_publicado(): void
    {
        $original = storage_path();
        $directory = sys_get_temp_dir().'/astuti-versao-'.Str::uuid();
        File::ensureDirectoryExists($directory.'/app');
        try {
            app()->useStoragePath($directory);
            app()->detectEnvironment(fn () => 'local');
            file_put_contents($directory.'/app/versao.txt', str_repeat('a', 40)."\n");
            $version = SystemInfo::version();
            $this->assertSame('aaaaaaa', $version['commit']);
            $this->assertNotNull($version['updated_at']);
            file_put_contents($directory.'/app/versao.txt', 'texto não permitido');
            $this->assertNotSame('texto n', SystemInfo::version()['commit']);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
            app()->useStoragePath($original);
            File::deleteDirectory($directory);
        }
    }
}
