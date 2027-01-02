<?php

namespace App\Accounts;

use App\Academics\GradeAccess;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * E15: administração de contas e papéis pela gestão municipal. Toda troca é
 * auditada; a conta nunca perde o último vínculo de gestão municipal da
 * Prefeitura, e quem administra não tira o próprio acesso de gestão.
 */
final class AdministracaoDeContas
{
    public const VALIDADE_LINK_HORAS = 72;

    /** Papéis que a direção escolar cuida nas próprias escolas (E15, parte 2). */
    public const PAPEIS_DA_DIRECAO = ['school_secretary', 'school_coordinator', 'teacher'];

    public function pode(?User $actor, Municipality $municipality): bool
    {
        return $this->autoridade($actor, $municipality) !== null;
    }

    /**
     * Até onde a conta pode mexer: a gestão municipal, em tudo; a direção, só
     * em secretaria, coordenação e professor das escolas que dirige.
     *
     * @return array{rede: bool, papeis: list<string>, escolas: ?list<string>}|null
     */
    public function autoridade(?User $actor, Municipality $municipality): ?array
    {
        if ($actor === null || $actor->status !== 'active' || $municipality->status !== 'active') {
            return null;
        }
        if (app(GradeAccess::class)->isMunicipalManager($actor, $municipality)) {
            return ['rede' => true, 'papeis' => array_keys(PapeisDeAcesso::ATRIBUIVEIS), 'escolas' => null];
        }
        $escolas = DB::connection('platform')->table('memberships as m')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'm.id')
            ->where('m.user_id', $actor->id)->where('m.municipality_id', $municipality->id)
            ->where('m.status', 'active')->where('m.role', 'school_director')
            ->orderBy('scope.school_id')->pluck('scope.school_id')->unique()->values()->all();

        return $escolas === [] ? null : ['rede' => false, 'papeis' => self::PAPEIS_DA_DIRECAO, 'escolas' => $escolas];
    }

    /** A conta aparece para quem administra: tudo para a rede; para a direção, quem tem papel nas escolas dela. */
    public function visivel(object $linha, array $autoridade): bool
    {
        return $autoridade['rede'] || collect($linha->papeis)->contains(fn (array $p): bool => in_array($p['papel'], $autoridade['papeis'], true)
            && array_intersect($p['escolas'], $autoridade['escolas']) !== []);
    }

    /** Só a gestão municipal, ou a direção quando todos os papéis ativos da conta estão sob ela. */
    public function cuidaDaConta(object $linha, array $autoridade): bool
    {
        return $autoridade['rede'] || collect($linha->papeis)->where('ativo', true)->every(fn (array $p): bool => in_array($p['papel'], $autoridade['papeis'], true)
            && array_diff($p['escolas'], $autoridade['escolas']) === []);
    }

    /** @return Collection<int, object> uma linha por conta com vínculo nesta Prefeitura */
    public function contas(Municipality $municipality): Collection
    {
        $vinculos = Membership::query()->where('municipality_id', $municipality->id)
            ->orderBy('role')->get(['id', 'user_id', 'role', 'status']);
        $escopos = DB::connection('platform')->table('school_scopes')
            ->whereIn('membership_id', $vinculos->pluck('id')->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->get()->groupBy('membership_id');
        $usuarios = User::query()->whereIn('id', $vinculos->pluck('user_id')->unique()->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->get(['id', 'name', 'email', 'status', 'two_factor_confirmed_at'])->keyBy('id');

        return $vinculos->groupBy('user_id')->map(function (Collection $lista, string $userId) use ($usuarios, $escopos): ?object {
            $user = $usuarios->get($userId);
            if ($user === null) {
                return null;
            }

            return (object) [
                'user' => $user,
                'papeis' => $lista->map(fn (Membership $m): array => [
                    'id' => $m->id, 'papel' => $m->role, 'rotulo' => PapeisDeAcesso::rotulo($m->role), 'ativo' => $m->status === 'active',
                    'escolas' => $escopos->get($m->id, collect())->pluck('school_id')->all(),
                ])->values()->all(),
            ];
        })->filter()->sortBy(fn (object $linha): string => Str::of($linha->user->name)->ascii()->lower()->value())->values();
    }

    /** Conta sem vínculo ativo em outra Prefeitura desta instalação: só então o nome e a senha mudam por aqui. */
    public function exclusiva(User $user, Municipality $municipality): bool
    {
        return ! Membership::query()->where('user_id', $user->id)->where('municipality_id', '!=', $municipality->id)
            ->where('status', 'active')->exists();
    }

    public function criar(User $actor, Municipality $municipality, string $nome, string $email): User
    {
        return DB::connection('platform')->transaction(function () use ($actor, $municipality, $nome, $email): User {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if ($user !== null) {
                if (Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)->exists()) {
                    throw ValidationException::withMessages(['email' => 'Este e-mail já tem conta nesta Prefeitura. Abra a conta na lista para mudar os papéis.']);
                }

                return $user;
            }
            // A senha inicial é aleatória e ninguém a conhece: a pessoa cria a
            // dela pelo link de primeiro acesso.
            $user = User::query()->create([
                'id' => (string) Str::uuid(), 'name' => $nome, 'email' => $email,
                'status' => 'active', 'password' => Hash::make(Str::random(64)),
            ]);
            app(AuditTrail::class)->record('platform', 'accounts.user.created', User::class, $user->id, null,
                ['municipality_id' => $municipality->id], userId: $actor->id);

            return $user;
        });
    }

    /**
     * @param  array<string, array{ativo: bool, escolas: list<string>}>  $desejado  papel => situação e escolas
     * @param  list<string>  $escolasValidas
     * @param  array{rede: bool, papeis: list<string>, escolas: ?list<string>}|null  $autoridade
     */
    public function salvarPapeis(User $actor, Municipality $municipality, User $user, array $desejado, array $escolasValidas, ?array $autoridade = null): int
    {
        $autoridade ??= ['rede' => true, 'papeis' => array_keys(PapeisDeAcesso::ATRIBUIVEIS), 'escolas' => null];

        return DB::connection('platform')->transaction(function () use ($actor, $municipality, $user, $desejado, $escolasValidas, $autoridade): int {
            // Trava a Prefeitura para que duas gestões não tirem juntas o último acesso municipal.
            Municipality::query()->whereKey($municipality->id)->lockForUpdate()->first();
            $atuais = Membership::query()->where('user_id', $user->id)->where('municipality_id', $municipality->id)
                ->lockForUpdate()->get()->keyBy('role');
            $mudancas = 0;
            foreach (PapeisDeAcesso::ATRIBUIVEIS as $papel => $definicao) {
                if (! in_array($papel, $autoridade['papeis'], true)) {
                    continue;
                }
                $quer = $desejado[$papel] ?? ['ativo' => false, 'escolas' => []];
                $vinculo = $atuais->get($papel);
                $escolas = PapeisDeAcesso::porEscola($papel) ? array_values(array_unique(array_intersect($quer['escolas'], $escolasValidas))) : [];
                if ($autoridade['escolas'] !== null) {
                    // A direção só mexe nas escolas dela; as outras escolas do vínculo ficam como estão.
                    $fora = $vinculo === null ? [] : array_values(array_diff($this->escolas($vinculo->id), $autoridade['escolas']));
                    $minhas = $quer['ativo'] ? array_values(array_intersect($escolas, $autoridade['escolas'])) : [];
                    if ($vinculo !== null && $vinculo->status !== 'active') {
                        if ($fora !== [] && $minhas !== []) {
                            throw ValidationException::withMessages(["papeis.$papel.ativo" => 'Este papel inativo também tem outras escolas. Peça à Secretaria de Educação para reativar.']);
                        }
                        $escolas = $minhas;
                    } else {
                        $escolas = array_values(array_unique([...$fora, ...$minhas]));
                    }
                    $quer['ativo'] = $escolas !== [];
                }
                if ($quer['ativo'] && PapeisDeAcesso::porEscola($papel) && $escolas === []) {
                    throw ValidationException::withMessages(["papeis.$papel.escolas" => 'Escolha ao menos uma escola para '.$definicao[0].'.']);
                }
                if ($vinculo === null && ! $quer['ativo']) {
                    continue;
                }
                if ($papel === 'municipal_manager' && ! $quer['ativo'] && $vinculo?->status === 'active') {
                    if ($user->id === $actor->id) {
                        throw ValidationException::withMessages(['papeis.municipal_manager.ativo' => 'Você não pode tirar a sua própria gestão municipal. Peça a outra pessoa da gestão.']);
                    }
                    $outras = Membership::query()->where('municipality_id', $municipality->id)->where('role', 'municipal_manager')
                        ->where('status', 'active')->where('user_id', '!=', $user->id)->count();
                    if ($outras === 0) {
                        throw ValidationException::withMessages(['papeis.municipal_manager.ativo' => 'A Prefeitura precisa de pelo menos uma conta ativa de gestão municipal.']);
                    }
                }
                if ($vinculo === null) {
                    $vinculo = Membership::query()->create(['id' => (string) Str::uuid(), 'user_id' => $user->id,
                        'municipality_id' => $municipality->id, 'role' => $papel, 'status' => 'active']);
                    $antes = null;
                } else {
                    $antes = ['status' => $vinculo->status, 'escolas' => $this->escolas($vinculo->id)];
                    $vinculo->forceFill(['status' => $quer['ativo'] ? 'active' : 'inactive'])->save();
                }
                if ($quer['ativo']) {
                    $this->trocarEscolas($vinculo->id, $escolas);
                }
                $depois = ['status' => $vinculo->status, 'escolas' => $this->escolas($vinculo->id)];
                if ($antes !== $depois) {
                    $mudancas++;
                    app(AuditTrail::class)->record('platform', 'accounts.membership.changed', Membership::class, $vinculo->id,
                        $antes, $depois + ['role' => $papel, 'user_id' => $user->id], userId: $actor->id);
                }
            }

            return $mudancas;
        });
    }

    public function renomear(User $actor, Municipality $municipality, User $user, string $nome): void
    {
        if ($user->name === $nome) {
            return;
        }
        if (! $this->exclusiva($user, $municipality)) {
            throw ValidationException::withMessages(['nome' => 'Esta conta também é usada em outra Prefeitura. O nome é trocado pela equipe técnica.']);
        }
        $antes = $user->name;
        $user->forceFill(['name' => $nome])->save();
        app(AuditTrail::class)->record('platform', 'accounts.user.renamed', User::class, $user->id, ['name' => $antes], ['name' => $nome], userId: $actor->id);
    }

    /** Gera o link de primeiro acesso ou de nova senha e devolve o código, que não fica guardado. */
    public function gerarLink(User $actor, Municipality $municipality, User $user): string
    {
        if ($user->id === $actor->id) {
            throw ValidationException::withMessages(['link' => 'Para trocar a sua própria senha, use o link gerado por outra pessoa da gestão.']);
        }
        if (! $this->exclusiva($user, $municipality) || $user->status !== 'active') {
            throw ValidationException::withMessages(['link' => 'Esta conta não pode receber link por aqui. Fale com a equipe técnica.']);
        }
        $codigo = Str::random(48);
        DB::connection('platform')->transaction(function () use ($actor, $municipality, $user, $codigo): void {
            $primeiro = ! DB::connection('platform')->table('account_access_links')->where('user_id', $user->id)->whereNotNull('used_at')->exists();
            DB::connection('platform')->table('account_access_links')->where('user_id', $user->id)
                ->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            $id = (string) Str::uuid();
            DB::connection('platform')->table('account_access_links')->insert([
                'id' => $id, 'user_id' => $user->id, 'municipality_id' => $municipality->id,
                'token_hash' => hash('sha256', $codigo), 'purpose' => $primeiro ? 'first_access' : 'reset',
                'created_by' => $actor->id, 'expires_at' => now()->addHours(self::VALIDADE_LINK_HORAS),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(AuditTrail::class)->record('platform', 'accounts.access_link.created', User::class, $user->id, null,
                ['link_id' => $id, 'purpose' => $primeiro ? 'first_access' : 'reset'], userId: $actor->id);
        });

        return $codigo;
    }

    /** @return list<string> */
    private function escolas(string $membershipId): array
    {
        return DB::connection('platform')->table('school_scopes')->where('membership_id', $membershipId)
            ->orderBy('school_id')->pluck('school_id')->all();
    }

    /** @param  list<string>  $escolas */
    private function trocarEscolas(string $membershipId, array $escolas): void
    {
        $atuais = $this->escolas($membershipId);
        $sair = array_diff($atuais, $escolas);
        if ($sair !== []) {
            DB::connection('platform')->table('school_scopes')->where('membership_id', $membershipId)->whereIn('school_id', $sair)->delete();
        }
        foreach (array_diff($escolas, $atuais) as $escola) {
            DB::connection('platform')->table('school_scopes')->insert(['membership_id' => $membershipId, 'school_id' => $escola]);
        }
    }
}
