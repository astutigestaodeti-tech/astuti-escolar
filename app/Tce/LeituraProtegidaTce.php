<?php

namespace App\Tce;

use App\Academics\SchoolYearReference;
use App\Audit\AuditTrail;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Projeção pura e fronteira web exclusiva da rede. */
final class LeituraProtegidaTce
{
    public function __construct(private readonly ProtecaoDeDivulgacao $protecao) {}

    public function para(array $diagnostico): array
    {
        return $this->protecao->paraTce($diagnostico);
    }

    public function consultar(Request $request): array
    {
        $nomes = $this->autorizar($request);
        foreach (['escola', 'escolas', 'escopo'] as $campo) {
            if ($request->query->has($campo)) {
                throw ValidationException::withMessages([$campo => 'O escopo é definido pelo servidor.']);
            }
        }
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
        // Sem data escolhida: hoje, ou o último dia do ano letivo quando ele já terminou,
        // para o relatório abrir com números em vez de "indisponível".
        $corte = $input['corte'] ?? (($ano?->end_date !== null && $ano->end_date->toDateString() < today()->toDateString())
            ? $ano->end_date->toDateString() : today()->toDateString());
        $imprimir = $request->boolean('imprimir');
        $consulta = [
            'anos' => $anos->map(fn (SchoolYear $item): array => ['id' => $item->id, 'ano' => $item->year])->all(),
            'ano_id' => $ano?->id,
            'ano' => $ano?->year,
            'corte' => $corte,
            'inicio_ano' => $ano?->start_date?->toDateString(),
            'fim_ano' => $ano?->end_date?->toDateString(),
            'escopo' => 'rede',
            'titulo_escopo' => 'Rede municipal',
            'imprimir' => $imprimir,
            'indicadores' => null,
        ];
        if ($ano === null) {
            abort_if($imprimir, 422);

            return $consulta;
        }

        $interno = app(DiagnosticoTce::class)->para(array_keys($nomes), $ano, $corte);
        $projetada = $this->para($interno);
        // O produtor entrega um mapa por ID; a projeção preserva a ordem,
        // mas remove as chaves. Associar antes de ordenar pelos nomes.
        $chaves = array_keys($interno['escolas']);
        $esperadas = array_keys($nomes);
        sort($esperadas);
        $recebidas = $chaves;
        sort($recebidas);
        if (($projetada['projetada_para_divulgacao'] ?? false) !== true
            || count($chaves) !== count($projetada['escolas'])
            || ($projetada['disponivel'] ? $recebidas !== $esperadas : $recebidas !== [])) {
            throw new LogicException('Escopo da projeção TCE divergente.');
        }
        $porEscola = array_combine($chaves, $projetada['escolas']);
        $projetada['escolas'] = [];
        foreach ($nomes as $id => $nome) {
            if (isset($porEscola[$id])) {
                $projetada['escolas'][] = ['nome_escola' => $nome, ...$porEscola[$id]];
            }
        }
        $consulta['indicadores'] = $projetada;

        // Fora da transação de leitura; falha da auditoria impede a entrega.
        abort_unless($this->autorizar($request) === $nomes, 403);
        app(AuditTrail::class)->record('tenant', 'tce.indicators.viewed', 'tce_indicators', null, null, [
            'ano' => $ano->year,
            'corte' => $corte,
            'quantidade_escolas' => count($nomes),
            'escopo' => 'rede',
        ], userId: $request->user()->id);

        return $consulta;
    }

    private function autorizar(Request $request): array
    {
        $municipio = app(TenantContext::class)->current();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $request->attributes->get('astuti.municipality')?->id === $municipio->id
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);
        Gate::forUser($usuario)->authorize('viewNetworkPanel', [School::class, $municipio]);

        return School::query()->where('status', 'active')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
    }
}
