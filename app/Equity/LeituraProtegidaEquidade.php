<?php

namespace App\Equity;

use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;

/** Fronteira de leitura autorizada: o chamador nunca recebe os agregados internos. */
final class LeituraProtegidaEquidade
{
    public function __construct(
        private readonly TenantContext $contexto,
        private readonly TwoFactorSession $segundoFator,
        private readonly UniversoTemporalEquidade $universo,
        private readonly FrequenciaMensalEquidade $frequencia,
        private readonly DesempenhoEquidade $desempenho,
        private readonly CoberturaAtributosEquidade $cobertura,
        private readonly ProtecaoDeDivulgacao $protecao,
        private readonly AuditTrail $auditoria,
    ) {}

    /** Referência ISO Y-m-d, ou mês inteiro para frequência. Null de escola significa rede. */
    public function para(Request $request, string $indicador, int $ano, string|int $referencia, ?string $escola = null, bool $nomesDasEscolas = false): array
    {
        $municipio = $this->contexto->current();
        $usuario = $request->user()?->fresh();
        abort_unless($municipio !== null && $usuario !== null
            && $this->segundoFator->isRecentlyVerifiedWithoutBypass($request, $usuario), 403);

        // Não aceitar lista de escolas nem município do chamador. Resolver
        // o escopo no tenant ativo e aplicar os Gates antes dos cálculos.
        $gate = Gate::forUser($usuario);
        if ($escola === null) {
            $gate->authorize('viewNetworkPanel', [School::class, $municipio]);
            $nomes = School::query()->where('status', 'active')->orderBy('name')->orderBy('id')->pluck('name', 'id')->all();
            $escolas = array_keys($nomes);
        } else {
            abort_unless(Str::isUuid($escola), 404);
            $unidade = School::query()->where('status', 'active')->findOrFail($escola);
            $gate->authorize('viewEquity', [$unidade, $municipio]);
            $escolas = [$unidade->id];
            $nomes = [$unidade->id => $unidade->name];
        }

        abort_unless(in_array($indicador, ['universo', 'frequencia', 'desempenho', 'cobertura'], true), 422);
        if ($indicador === 'frequencia') {
            abort_unless(is_int($referencia) && $referencia >= 1 && $referencia <= 12, 422);
        } else {
            abort_unless(is_string($referencia) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $referencia) === 1, 422);
            $data = DateTimeImmutable::createFromFormat('!Y-m-d', $referencia);
            abort_unless($data !== false && $data->format('Y-m-d') === $referencia, 422);
        }
        $anoLetivo = SchoolYear::query()->where('year', $ano)->firstOrFail();

        $interno = match ($indicador) {
            'universo' => $this->universo->para($escolas, $anoLetivo, $referencia),
            'frequencia' => $this->frequencia->para($escolas, $anoLetivo, $referencia),
            'desempenho' => $this->desempenho->para($escolas, $anoLetivo, $referencia),
            'cobertura' => $this->cobertura->para($escolas, $anoLetivo, $referencia),
        };
        $projetada = $this->protecao->para($interno);
        if (($projetada['projetada_para_divulgacao'] ?? false) !== true) {
            throw new LogicException('Leitura de equidade sem projeção de divulgação.');
        }
        if ($nomesDasEscolas) {
            // A projeção preserva a ordem de entrada das unidades, não a
            // ordem da consulta de escolas. Associar pela chave de origem
            // antes de ordenar por nome; nunca devolver as chaves internas.
            $chaves = array_keys($interno['escolas']);
            if (count($chaves) !== count($projetada['escolas']) || array_diff($chaves, $escolas) !== []) {
                throw new LogicException('Escopo da projeção de equidade divergente.');
            }
            $porEscola = array_combine($chaves, $projetada['escolas']);
            $projetada['escolas'] = [];
            foreach ($nomes as $id => $nome) {
                if (isset($porEscola[$id])) {
                    $projetada['escolas'][] = ['nome_escola' => $nome, ...$porEscola[$id]];
                }
            }
        }
        $escopo = $escola === null ? 'rede' : 'escola';
        if ($escola !== null) {
            // A projeção de uma única unidade não representa a rede inteira.
            unset($projetada['rede']);
        }
        $projetada['escopo'] = $escopo;

        // A auditoria acontece depois da projeção e fora das transações de
        // leitura dos produtores. Falha de auditoria impede devolver a saída.
        $this->auditoria->record('tenant', 'equity.indicators.viewed', 'equity_indicators', $escola, null, [
            'escopo' => $escopo,
            'ano' => $anoLetivo->year,
            ...($indicador === 'frequencia' ? ['mes' => $referencia] : ['referencia' => $referencia]),
            'indicador' => $indicador,
            'celulas_suprimidas' => $this->contarSuprimidas($projetada),
        ], userId: $usuario->id);

        return $projetada;
    }

    private function contarSuprimidas(array $no): int
    {
        // Ausência de base ou pendência não equivale a supressão de privacidade.
        $total = (int) (array_key_exists('valor', $no) && $no['valor'] === null
            && in_array($no['motivo'] ?? null, ['grupo_pequeno', 'supressao_complementar'], true));
        foreach ($no as $valor) {
            if (is_array($valor)) {
                $total += $this->contarSuprimidas($valor);
            }
        }

        return $total;
    }
}
