<?php

namespace App\Alfabetizacao;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;

/** Projeção pura e fronteira web autorizada, sem devolver o universo bruto. */
final class LeituraProtegidaAlfabetizacao
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $universo): array
    {
        $saida = $this->protecao->paraAlfabetizacao($universo);
        if (array_key_exists('versionadas', $universo)) {
            $saida['versionadas'] = $this->protecao->paraAlfabetizacaoVersionada($universo, $saida);
        }

        return $saida;
    }

    /** Escola vem da rota; nenhum filtro de escola da query é aceito. */
    public function consultar(Request $request, ?string $escola = null): array
    {
        $nomes = $this->autorizar($request, $escola);
        $input = $request->validate([
            'ano' => ['nullable', 'uuid'],
            'corte' => ['nullable', 'date_format:Y-m-d'],
            'imprimir' => ['nullable', 'boolean'],
            'escola' => ['prohibited'],
            'escolas' => ['prohibited'],
            'escopo' => ['prohibited'],
        ]);
        $anos = SchoolYear::query()->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date', 'status']);
        $ano = isset($input['ano'])
            ? $anos->firstWhere('id', $input['ano'])
            : SchoolYearReference::select($anos)->year ?? $anos->first();
        abort_if(isset($input['ano']) && $ano === null, 404);
        $corte = $input['corte'] ?? today()->toDateString();
        $imprimir = $request->boolean('imprimir');
        $escopo = $escola === null ? 'rede' : 'escola';
        $consulta = [
            'anos' => $anos->map(fn (SchoolYear $item): array => ['id' => $item->id, 'ano' => $item->year])->all(),
            'ano_id' => $ano?->id,
            'ano' => $ano?->year,
            'corte' => $corte,
            'escopo' => $escopo,
            'titulo_escopo' => $escola === null ? 'Rede municipal' : $nomes[$escola],
            'imprimir' => $imprimir,
            'indicadores' => null,
        ];
        if ($ano === null) {
            abort_if($imprimir, 422);

            return $consulta;
        }

        $interno = app(UniversoAlfabetizacao::class)->para(array_keys($nomes), $ano, $corte);
        $projetada = $this->para($interno);
        $chaves = array_keys($interno['escolas']);
        $esperadas = array_keys($nomes);
        sort($esperadas);
        $recebidas = $chaves;
        sort($recebidas);
        if (($projetada['projetada_para_divulgacao'] ?? false) !== true
            || count($chaves) !== count($projetada['escolas'])
            || ($projetada['disponivel'] ? $recebidas !== $esperadas : $recebidas !== [])) {
            throw new LogicException('Escopo da projeção de alfabetização divergente.');
        }
        // O produtor ordena IDs; a projeção preserva essa ordem. Associar
        // pelas chaves antes de ordenar alfabeticamente pelos nomes autorizados.
        $porEscola = array_combine($chaves, $projetada['escolas']);
        $projetada['escolas'] = [];
        foreach ($nomes as $id => $nome) {
            if (isset($porEscola[$id])) {
                $projetada['escolas'][] = ['nome_escola' => $nome, ...$porEscola[$id]];
            }
        }
        if (isset($projetada['versionadas'])) {
            $versoes = &$projetada['versionadas'];
            if (count($versoes['escolas']) !== count($chaves)) {
                throw new LogicException('Escopo da projeção versionada divergente.');
            }
            $porEscolaVersionada = array_combine($chaves, $versoes['escolas']);
            $versoes['escolas'] = [];
            foreach ($nomes as $id => $nome) {
                if (isset($porEscolaVersionada[$id])) {
                    $versoes['escolas'][] = ['nome_escola' => $nome, ...$porEscolaVersionada[$id]];
                }
            }
            if ($escola !== null) {
                unset($versoes['rede']);
            }
            unset($versoes);
        }
        if ($escola !== null) {
            unset($projetada['rede']);
        }
        $consulta['indicadores'] = $projetada;

        // Fora da transação somente leitura; falha de auditoria impede a
        // entrega. Revalidar 2FA real, tenant, Gate e escopo antes de auditar.
        abort_unless($this->autorizar($request, $escola) === $nomes, 403);
        app(AuditTrail::class)->record('tenant', 'literacy.indicators.viewed', 'literacy_indicators', null, null, [
            'ano' => $ano->year,
            'corte' => $corte,
            'quantidade_escolas' => count($nomes),
            'escopo' => $escopo,
        ], userId: $request->user()->id);

        return $consulta;
    }

    private function autorizar(Request $request, ?string $escola): array
    {
        $municipio = app(TenantContext::class)->current();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $request->attributes->get('astuti.municipality')?->id === $municipio->id
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);
        $gate = Gate::forUser($usuario);
        if ($escola === null) {
            $gate->authorize('viewNetworkPanel', [School::class, $municipio]);

            return School::query()->where('status', 'active')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
        }
        abort_unless(Str::isUuid($escola), 404);
        $unidade = School::query()->where('status', 'active')->findOrFail($escola);
        $gate->authorize('manageStudents', [$unidade, $municipio]);

        return [$unidade->id => $unidade->name];
    }
}
