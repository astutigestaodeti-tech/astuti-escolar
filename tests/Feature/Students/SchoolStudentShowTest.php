<?php

namespace Tests\Feature\Students;

use App\Models\Platform\Municipality;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Students\StudentNavigation;
use App\Students\StudentSelection;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolStudentShowTest extends TwoMunicipalityTestCase
{
    public function test_navegacao_respeita_filtros_ordem_e_limites_da_escola(): void
    {
        $user = $this->criarUsuario('navegacao@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $first = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Ana Fictícia');
        $last = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Zélia Fictícia');
        $other = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Bruno Exemplo');
        $outside = $this->matricularAluno($this->municipioA, self::ESCOLA_A2, 'Beatriz Fictícia');
        $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Célia Fictícia', 'completed');
        $this->matricularAluno($this->municipioB, self::ESCOLA_B1, 'Dora Fictícia');
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos';

        $this->actingAs($user)->get($base.'?busca=ficticia')
            ->assertOk()->assertSee($base.'/'.$first.'?busca=ficticia', false);

        $response = $this->get($base.'/'.$first.'?busca=ficticia')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['position'] === 1 && $nav['total'] === 2
                && $nav['first'] === null && $nav['previous'] === null && $nav['next'] === $last && $nav['last'] === $last)
            ->assertSee('1 de 2')->assertSee('id="registro-nav-busca"', false)->assertSee('type="search"', false)->assertSee('Pesquisar')->assertSee('Novo aluno')->assertSee('Editar dados')->assertDontSee($outside);
        $this->assertStringContainsString('busca=ficticia', $response->viewData('studentListUrl'));

        $this->get($base.'/'.$last.'?busca=ficticia')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['position'] === 2 && $nav['first'] === $first
                && $nav['previous'] === $first && $nav['next'] === null && $nav['last'] === null);
        $this->get($base.'/'.$other.'?busca=ficticia')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['position'] === null && $nav['first'] === null && $nav['next'] === null)
            ->assertSee('Fora da seleção');
        $this->get($base.'/'.$first.'?busca=inexistente')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['total'] === 0 && $nav['position'] === null);
        $this->get($base.'/'.$first.'?busca=Ana')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['total'] === 1 && $nav['position'] === 1 && $nav['next'] === null);
        $this->get($base.'/'.$first)->assertOk()->assertViewHas('navigation', fn ($nav) => $nav['total'] === 3);
        $this->getJson($base.'/'.$first.'?transporte=invalido')->assertUnprocessable();
        $this->getJson($base.'/'.$first.'?busca[]=Ana')->assertUnprocessable();
        $this->get($base.'/'.$outside)->assertNotFound();
        $this->get('/m/municipio-b/escolas/'.self::ESCOLA_B1.'/alunos/'.$first)->assertForbidden();
    }

    public function test_navegacao_desempata_homonimos_e_ultrapassa_paginacao(): void
    {
        $user = $this->criarUsuario('navegacao-paginas@example.invalid');
        $this->vincular($user, $this->municipioA, 'teacher', [self::ESCOLA_A1]);
        // 26 nomes iguais: a chave UUID desempata sem carregar toda a lista na ficha.
        $ids = [];
        foreach (range(1, 26) as $n) {
            $ids[] = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluno Homônimo');
        }
        sort($ids);
        $this->atribuirTurmasDaEscola($user, self::ESCOLA_A1);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($ids): void {
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $student = Student::query()->findOrFail($ids[12]);
            $selection = StudentSelection::query($school);
            $db = DB::connection('tenant');
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $navigation = app(StudentNavigation::class)->forSelection($selection, $student);
                $this->assertSame(13, $navigation['position']);
                $this->assertLessThanOrEqual(7, count($db->getQueryLog()));
            } finally {
                $db->disableQueryLog();
            }
        });
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos';
        $this->actingAs($user)->get($base.'/'.$ids[24])->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['position'] === 25 && $nav['total'] === 26 && $nav['next'] === $ids[25]
                && $nav['previous'] === $ids[23])
            ->assertDontSee('Novo aluno')->assertDontSee('Editar dados')->assertDontSee($ids[5]);
        $response = $this->get($base.'/'.$ids[25])->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['position'] === 26 && $nav['previous'] === $ids[24] && $nav['next'] === null);
        $this->assertStringContainsString('page=2', $response->viewData('studentListUrl'));
    }

    public function test_navegacao_conserva_filtro_de_transporte_e_busca(): void
    {
        $user = $this->criarUsuario('navegacao-transporte@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $first = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Ana da Serra');
        $last = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Zélia da Serra');
        $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Bruno da Serra');
        app(TenantContext::class)->runFor($this->municipioA, function () use ($first, $last): void {
            StudentEnrollment::query()->whereIn('student_id', [$first, $last])->get()->each(function (StudentEnrollment $entry): void {
                $entry->forceFill(['transport_status' => 'active'])->save();
            });
        });
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos';
        $response = $this->actingAs($user)->get($base.'/'.$first.'?busca=Serra&transporte=usa')->assertOk()
            ->assertViewHas('navigation', fn ($nav) => $nav['total'] === 2 && $nav['next'] === $last);
        $response->assertSee('name="transporte" value="usa"', false)->assertSee('name="busca" value="Serra"', false);
        $this->assertSame(['transporte' => 'usa'], $response->viewData('studentSearchFilters'));
        $this->assertStringContainsString('transporte=usa', $response->viewData('studentNavigationLinks')['next']);
        $this->assertStringContainsString('busca=Serra', $response->viewData('studentListUrl'));
    }

    public function test_secretaria_abre_ficha_do_aluno_com_vinculo_ativo_na_escola(): void
    {
        $user = $this->criarUsuario('ficha-autorizada@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Maria da Unidade A', 'active', '2017-04-02');

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertOk()
            ->assertSee('Maria da Unidade A')
            ->assertSee('02/04/2017')
            ->assertSee('2027')
            ->assertSee('Unidade A')
            ->assertSee('Editar dados');

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_ficha_mostra_uma_idade_so_e_cita_a_data_de_corte_apenas_quando_difere(): void
    {
        $user = $this->criarUsuario('ficha-idade@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        // Aniversário em 02/04: hoje (22/11/2026) tem 9 anos e em 31/03/2027 ainda terá 9.
        $igual = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluna da Mesma Idade', 'active', '2017-04-02');
        // Aniversário em 10/01: hoje tem 9 anos e em 31/03/2027 terá 10.
        $diferente = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluno de Idade Diferente', 'active', '2017-01-10');

        Carbon::setTestNow('2026-11-22 10:00:00');
        try {
            $ficha = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/';
            $this->actingAs($user)->get($ficha.$igual)
                ->assertOk()
                ->assertSeeInOrder(['Data de nascimento', '02/04/2017', '9 anos'])
                ->assertDontSee('data de corte')
                ->assertDontSee('Ano de nascimento');

            $this->actingAs($user)->get($ficha.$diferente)
                ->assertOk()
                ->assertSee('9 anos; <abbr title="Idade em 31/03/2027, que define a etapa e a série do ano letivo">10 na data de corte</abbr>', false);

            $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos')
                ->assertOk()
                ->assertSee('Data de nascimento')
                ->assertSee('02/04/2017');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_ficha_exibe_historico_da_mesma_escola_sem_revelar_vinculos_de_outra(): void
    {
        $user = $this->criarUsuario('ficha-historico@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluna com histórico');

        app(TenantContext::class)->runFor($this->municipioA, function () use ($studentId): void {
            $year2026 = SchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'year' => 2026,
                'start_date' => '2026-02-01',
                'end_date' => '2026-12-18',
                'status' => 'completed',
            ]);
            $year2025 = SchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'year' => 2025,
                'start_date' => '2025-02-01',
                'end_date' => '2025-12-18',
                'status' => 'completed',
            ]);

            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $studentId,
                'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year2026->id,
                'status' => 'completed',
                'started_at' => '2026-02-03',
                'ended_at' => '2026-12-12',
            ]);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $studentId,
                'school_id' => self::ESCOLA_A2,
                'school_year_id' => $year2025->id,
                'status' => 'completed',
            ]);
        });

        $response = $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertOk()
            ->assertSee('Histórico de matrículas nesta escola')
            ->assertSee('Ano letivo 2027')
            ->assertSee('Ano letivo 2026')
            ->assertSee('Concluído')
            ->assertSee('03/02/2026')
            ->assertSee('12/12/2026')
            ->assertDontSee('Ano letivo 2025');

        $this->assertMatchesRegularExpression(
            '/<div class="vinculo-datas">\\s*<small>Início: 03\\/02\\/2026<\\/small>\\s*<small>Encerramento: 12\\/12\\/2026<\\/small>\\s*<\\/div>/',
            $response->getContent(),
            'As datas do histórico devem ocupar um bloco abaixo das etiquetas, dentro do cartão.',
        );

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_ficha_nao_expoe_aluno_de_outra_escola_ou_sem_vinculo_ativo(): void
    {
        $user = $this->criarUsuario('ficha-escopo@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);

        $studentOther = $this->matricularAluno($this->municipioA, self::ESCOLA_A2, 'Aluno da Outra Escola');
        $studentInactive = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluno Desvinculado', 'completed');

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentOther)
            ->assertNotFound();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentInactive)
            ->assertNotFound();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$studentOther)
            ->assertForbidden();
        $this->get('/m/municipio-b/escolas/'.self::ESCOLA_B1.'/alunos/'.$studentOther)
            ->assertForbidden();

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_visitante_nao_pode_abrir_ficha_de_aluno(): void
    {
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.Str::uuid())
            ->assertRedirect('/login');
    }

    public function test_nome_malicioso_e_escapado_e_lista_aponta_para_ficha(): void
    {
        $user = $this->criarUsuario('ficha-html@example.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, '<script>alert(1)</script>', 'active', null);

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos')
            ->assertOk()
            ->assertSee('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId, false);

        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertSee('Não informado');
    }

    public function test_consulta_autorizada_registra_autoria_sem_dados_pessoais_na_trilha_municipal(): void
    {
        $user = $this->criarUsuario('ficha-auditada@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluno com consulta auditada');

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertOk();

        $events = app(TenantContext::class)->runFor($this->municipioA, fn () => AuditLog::query()
            ->where('action', 'student.viewed')
            ->where('auditable_id', $studentId)
            ->get());

        $this->assertCount(1, $events);
        $this->assertSame($user->id, $events->first()->user_id);
        $this->assertSame(Student::class, $events->first()->auditable_type);
        $this->assertNull($events->first()->before);
        $this->assertNull($events->first()->after);

        $eventsOther = app(TenantContext::class)->runFor($this->municipioB, fn () => AuditLog::query()
            ->where('action', 'student.viewed')
            ->where('auditable_id', $studentId)
            ->count());
        $this->assertSame(0, $eventsOther);
    }

    public function test_ficha_negada_nao_registra_consulta_de_aluno(): void
    {
        $user = $this->criarUsuario('ficha-auditoria-negada@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A2, 'Aluno de acesso proibido');

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertNotFound();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$studentId)
            ->assertForbidden();

        $audits = app(TenantContext::class)->runFor($this->municipioA, fn () => AuditLog::query()
            ->where('action', 'student.viewed')
            ->where('auditable_id', $studentId)
            ->count());
        $this->assertSame(0, $audits);
    }

    public function test_segundo_fator_pendente_nao_grava_auditoria_de_ficha(): void
    {
        $user = $this->criarUsuario('ficha-auditoria-totp@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $studentId = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluno para TOTP');
        $user->forceFill([
            'two_factor_secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ',
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user)->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$studentId)
            ->assertRedirect(route('two-factor.challenge'));

        $audits = app(TenantContext::class)->runFor($this->municipioA, fn () => AuditLog::query()
            ->where('action', 'student.viewed')
            ->where('auditable_id', $studentId)
            ->count());
        $this->assertSame(0, $audits);
    }

    public function test_ficha_volta_a_pagina_de_origem_com_filtros_preservados(): void
    {
        $user = $this->criarUsuario('voltar-ficha-filtros@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $aluno = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluna para retorno');

        $origem = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/matriculas?busca=Aluna&ano_letivo=2027&page=2';
        $this->actingAs($user)
            ->withHeader('referer', 'http://localhost:8000'.$origem)
            ->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$aluno)
            ->assertOk()
            ->assertSee('Voltar à tela anterior')
            ->assertSee('href="http://localhost:8000'.str_replace('&', '&amp;', $origem).'"', false);

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_voltar_rejeita_origem_externa_e_de_outra_prefeitura(): void
    {
        $user = $this->criarUsuario('voltar-isolamento@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $aluno = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluna com retorno seguro');

        $destino = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$aluno;
        $fallback = route('school.students.index', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
        $this->actingAs($user)
            ->withHeader('referer', 'https://outro-site.invalid/externo')
            ->get($destino)
            ->assertOk()
            ->assertSee('href="'.$fallback.'"', false)
            ->assertDontSee('https://outro-site.invalid/externo', false);

        $this->withHeader('referer', 'http://localhost:8000/m/municipio-b/escolas/'.self::ESCOLA_B1)
            ->get($destino)
            ->assertOk()
            ->assertSee('href="'.$fallback.'"', false)
            ->assertDontSee('href="http://localhost:8000/m/municipio-b/', false);

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_lista_de_escolas_so_tem_voltar_quando_ha_outra_rede_para_escolher(): void
    {
        $user = $this->criarUsuario('voltar-lista-escolas@example.invalid');
        $this->vincular($user, $this->municipioA, 'municipal_manager');

        // Uma Prefeitura so (o caso do VPS): nao ha tela anterior a esta.
        $this->actingAs($user)->get('/m/municipio-a/escolas')
            ->assertOk()
            ->assertDontSee('Voltar à tela anterior');

        $this->vincular($user, $this->municipioB, 'municipal_manager');
        $this->actingAs($user)->get('/m/municipio-a/escolas')
            ->assertOk()
            ->assertSee('Voltar à tela anterior')
            ->assertSee('href="'.route('home').'"', false);

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    public function test_voltar_rejeita_tentativas_de_escapar_do_prefixo_da_prefeitura(): void
    {
        $user = $this->criarUsuario('voltar-travessia@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $aluno = $this->matricularAluno($this->municipioA, self::ESCOLA_A1, 'Aluna com retorno isolado');

        $destino = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$aluno;
        $fallback = route('school.students.index', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);

        foreach (['..', '%2e%2e'] as $escapada) {
            $origem = 'http://localhost:8000/m/municipio-a/'.$escapada.'/municipio-b/escolas/'.self::ESCOLA_B1;

            $this->actingAs($user)
                ->withHeader('referer', $origem)
                ->get($destino)
                ->assertOk()
                ->assertSee('href="'.$fallback.'"', false)
                ->assertDontSee('href="'.$origem.'"', false);
        }

        $this->assertFalse(app(TenantContext::class)->hasActive());
    }

    private function matricularAluno(
        Municipality $municipio,
        string $escola,
        string $nome,
        string $status = 'active',
        ?string $nascimento = null,
    ): string {
        $id = (string) Str::uuid();

        app(TenantContext::class)->runFor($municipio, function () use ($id, $escola, $nome, $status, $nascimento): void {
            $year = SchoolYear::query()->firstOrCreate(
                ['year' => 2027],
                [
                    'id' => (string) Str::uuid(),
                    'start_date' => '2027-02-01',
                    'end_date' => '2027-12-18',
                    'status' => 'active',
                ],
            );

            Student::query()->create([
                'id' => $id,
                'full_name' => $nome,
                'birth_date' => $nascimento,
            ]);

            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $id,
                'school_id' => $escola,
                'school_year_id' => $year->id,
                'status' => $status,
            ]);
        });

        return $id;
    }
}
