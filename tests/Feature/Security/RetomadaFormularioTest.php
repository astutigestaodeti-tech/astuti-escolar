<?php

namespace Tests\Feature\Security;

use App\Models\User;
use App\Security\RetomadaFormulario;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Tests\TestCase;

final class RetomadaFormularioTest extends TestCase
{
    public function test_rotas_protegidas_mantem_desafio_sem_conteudo(): void
    {
        $uuid = Str::uuid()->toString();
        $url = route('school.students.plans.draft', ['municipio' => 'municipio-a', 'escola' => $uuid,
            'aluno' => $uuid, 'matricula' => $uuid, 'tipo' => 'pei'], absolute: false);
        $request = Request::create($url, 'POST', ['texto' => 'Texto sensível fictício', 'password' => 'senha fictícia']);
        $session = app('session.store');
        $request->setLaravelSession($session);
        $request->setRouteResolver(fn () => app(Router::class)->getRoutes()->match($request));
        $request->setUserResolver(fn () => new User(['id' => $uuid]));
        $session->put('_old_input', ['texto' => 'anterior']);
        // Rotas LGPD sem autorização expressa seguem o desafio homologado.
        $this->assertNull(app(RetomadaFormulario::class)->recusar($request));
        $this->assertFalse($session->has(RetomadaFormulario::FLASH));
        $this->assertStringNotContainsString('Texto sensível fictício', serialize($session->all()));
    }

    public function test_remove_campos_sensiveis_em_qualquer_nivel(): void
    {
        $safe = app(RetomadaFormulario::class)->sanitize([
            'peso' => '2', '_token' => 'csrf-ficticio', 'password' => 'senha-ficticia',
            'nested' => ['grade' => '8', 'code' => '123456', 'arquivo' => 'arquivo-ficticio', 'access_token' => 'token-ficticio'],
        ]);
        $this->assertSame(['peso' => '2', 'nested' => ['grade' => '8']], $safe);
    }
}
