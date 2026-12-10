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
    public function test_rotas_protegidas_nao_guardam_conteudo(): void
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
        $response = app(RetomadaFormulario::class)->recusar($request);
        $this->assertNotNull($response);
        $this->assertSame(303, $response->getStatusCode());
        $this->assertFalse($session->has('_old_input'));
        $this->assertFalse($session->get(RetomadaFormulario::FLASH)['retry']);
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
