<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Models\Platform\Membership;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class TelaAtribuicoesNutricionistasTest extends TwoMunicipalityTestCase
{
    private const URL = '/m/municipio-a/alimentacao/nutricionistas';

    private const TABLE = AtribuicaoNutricionistaService::TABLE;

    private const CRN = 'CRN-FICTICIO-TESTE';

    private const DOCUMENT = 'DQT-FICTICIA-TESTE';

    private const REFERENCE = 'Ato fictício de conferência';

    public function test_designacao_encerramento_prg_projecao_e_recusas(): void
    {
        $manager = $this->account('municipal_manager');
        $professional = $this->account(Membership::PNAE_NUTRITIONIST);
        $this->loginRecent($manager);
        $this->assertSame(0, $this->countAssignments());
        try {
            $this->get(self::URL)->assertOk()->assertSee('Gestão de nutricionistas')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertHeader('Pragma', 'no-cache');
            $payload = $this->payload($professional);
            $this->post(self::URL, $payload)->assertStatus(303)->assertRedirect(self::URL)->assertSessionHasNoErrors();
            $this->assertSame(1, $this->countAssignments());
            $this->assertNoDocumentsInSession();
            $this->post(self::URL, $payload)->assertStatus(303)->assertSessionHasNoErrors();
            $this->assertSame(1, $this->countAssignments());
            $row = app(TenantContext::class)->runFor($this->municipioA, fn () => DB::connection('tenant')->table(self::TABLE)->sole());
            $this->assertSame(self::CRN, $row->crn_number);
            $this->assertSame(self::DOCUMENT, $row->credential_number);

            $page = $this->get(self::URL.'?estado=vigente&tipo=2&page=1')->assertOk()
                ->assertSee('Quadro técnico (QT)')->assertSee('Unidade A')->assertSee('8ª região');
            $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
            $page->assertDontSee(self::CRN)->assertDontSee(self::DOCUMENT)->assertDontSee(self::REFERENCE);
            $this->get(self::URL.'?estado=&tipo=')->assertOk();
            $this->get(self::URL.'?estado=futura')->assertOk()->assertSee('Nenhuma atribuição encontrada.');
            $this->post(self::URL, [...$payload, 'referencia' => 'Outro ato fictício'])->assertStatus(303)
                ->assertSessionHasErrors(['atribuicao' => 'Encerre a atribuição em aberto antes de realizar uma nova designação.']);
            $this->get(self::URL)->assertOk()->assertDontSee('atribuicao_aberta_exige_encerramento');
            $this->assertNoDocumentsInSession();
            $this->post(self::URL, [...$payload, 'regiao' => '99'])->assertStatus(303)->assertSessionHasErrors('atribuicao');
            $this->assertNoDocumentsInSession();

            $close = self::URL.'/'.$row->id.'/encerrar';
            $this->get($close)->assertOk()->assertSee('Confirmar encerramento')
                ->assertSee($professional->name)->assertDontSee(self::CRN)->assertDontSee(self::DOCUMENT)->assertDontSee(self::REFERENCE);
            $this->post($close, ['fim' => today()->toDateString()])->assertStatus(303)->assertSessionHasErrors('atribuicao');
            $this->post($close, ['fim' => today()->subDay()->toDateString(), 'confirmacao' => '1'])
                ->assertStatus(303)->assertSessionHasErrors(['atribuicao' => 'O fim da vigência não pode ser anterior ao início.']);
            $this->post($close, ['fim' => today()->toDateString(), 'confirmacao' => '1'])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->post($close, ['fim' => today()->toDateString(), 'confirmacao' => '1'])
                ->assertStatus(303)->assertSessionHasNoErrors();
            $this->get(self::URL.'?estado=encerrada')->assertOk()->assertSee('Fim registrado');
            app(TenantContext::class)->runFor($this->municipioA, function () use ($row): void {
                $db = DB::connection('tenant');
                $this->assertSame(today()->toDateString(), $db->table(self::TABLE)->where('id', $row->id)->value('valid_until'));
                $this->assertSame(1, $db->table(self::TABLE)->count());
                $logs = $db->table('audit_logs')->where('auditable_type', AtribuicaoNutricionistaService::AUDIT_TYPE)->get();
                $this->assertCount(2, $logs);
                foreach ($logs as $log) {
                    foreach ([self::CRN, self::DOCUMENT, self::REFERENCE] as $forbidden) {
                        $this->assertStringNotContainsString($forbidden, $log->after);
                    }
                }
            });
        } finally {
            $this->cleanAssignments();
        }
    }

    public function test_desafio_recente_e_de_entrada_descartam_documentos_e_nao_repetem_post(): void
    {
        $manager = $this->account('municipal_manager');
        $professional = $this->account(Membership::PNAE_NUTRITIONIST);
        $payload = $this->payload($professional);
        $this->assertSame(0, $this->countAssignments());

        $this->actingAs($manager)->withSession([
            'astuti.two_factor.pending_input' => ['anterior' => 'descartar'],
            '_old_input' => ['anterior' => 'descartar'],
        ])->post(self::URL, $payload)->assertRedirect(route('two-factor.challenge'))
            ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')
            ->assertSessionHas('url.intended', self::URL);
        $this->assertNoDocumentsInSession();
        $this->assertSame(0, $this->countAssignments());
        $this->loginRecent($manager, age: 901);
        $this->post(self::URL, $payload)->assertRedirect(route('two-factor.challenge'))
            ->assertSessionMissing('astuti.two_factor.pending_input')->assertSessionMissing('_old_input')
            ->assertSessionHas('url.intended', self::URL);
        $this->assertNoDocumentsInSession();
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($manager->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect(self::URL)->assertSessionMissing('_old_input');
        $this->get(self::URL)->assertOk()->assertDontSee(self::CRN)->assertDontSee(self::DOCUMENT)->assertDontSee(self::REFERENCE);
        $this->assertSame(0, $this->countAssignments());
    }

    public function test_escopo_e_query_string_fechada_em_todas_as_acoes(): void
    {
        $manager = $this->account('municipal_manager');
        $professional = $this->account(Membership::PNAE_NUTRITIONIST);
        $id = (string) Str::uuid();
        $close = self::URL.'/'.$id.'/encerrar';
        foreach (['teacher', 'school_director', 'school_secretary', 'school_coordinator', Membership::PNAE_NUTRITIONIST, Membership::SCHOOL_KITCHEN] as $role) {
            $this->loginRecent($this->account($role, [self::ESCOLA_A1]));
            $this->get(self::URL)->assertForbidden();
            $this->post(self::URL, $this->payload($professional))->assertForbidden();
            $this->get($close)->assertForbidden();
            $this->post($close, ['fim' => today()->toDateString(), 'confirmacao' => '1'])->assertForbidden();
        }
        $this->loginRecent($manager);
        foreach (['?escola=1', '?estado[]=vigente', '?tipo=4', '?page=0', '?page[]=1', '?imprimir=1'] as $query) {
            $this->get(self::URL.$query)->assertStatus(422);
        }
        $this->post(self::URL.'?tipo=2', $this->payload($professional))->assertStatus(422);
        $this->get($close.'?page=1')->assertStatus(422);
        $this->post($close.'?page=1', ['fim' => today()->toDateString(), 'confirmacao' => '1'])->assertStatus(422);
        $this->get($close)->assertNotFound();
        $this->post($close, ['fim' => today()->toDateString(), 'confirmacao' => '1'])->assertNotFound();
        $this->post(self::URL, [...$this->payload($professional), 'escolas' => [self::ESCOLA_B1]])->assertNotFound();
        $this->assertSame(0, $this->countAssignments());
        $this->assertNoDocumentsInSession();
    }

    private function account(string $role, array $schools = []): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill([
            'two_factor_secret' => app(Totp::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $user;
    }

    private function loginRecent(User $user, int $age = 0): void
    {
        $this->actingAs($user)->withSession([
            'astuti.two_factor' => [
                'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
                'verified_at' => now()->subSeconds($age)->getTimestamp(),
            ],
        ]);
    }

    private function payload(User $professional): array
    {
        return [
            'profissional' => $professional->id, 'tipo' => '2', 'regiao' => '8',
            'crn' => self::CRN, 'documento' => self::DOCUMENT, 'referencia' => self::REFERENCE,
            'validade' => today()->addYear()->toDateString(), 'inicio' => today()->toDateString(),
            'vinculo_direto' => '0', 'escolas' => [self::ESCOLA_A1],
        ];
    }

    private function countAssignments(): int
    {
        return app(TenantContext::class)->runFor($this->municipioA, fn (): int => DB::connection('tenant')->table(self::TABLE)->count());
    }

    private function cleanAssignments(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            // Somente as tabelas inicialmente vazias das bases descartáveis
            // verificadas pelo TwoMunicipalityTestCase, sem CASCADE.
            DB::connection('tenant')->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
        });
    }

    private function assertNoDocumentsInSession(): void
    {
        $snapshot = serialize(session()->all());
        foreach ([self::CRN, self::DOCUMENT, self::REFERENCE] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $snapshot);
        }
    }
}
