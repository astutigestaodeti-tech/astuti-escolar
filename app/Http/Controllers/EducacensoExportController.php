<?php

namespace App\Http\Controllers;

use App\Academics\CensusAgeGradeUniverse;
use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\Educacenso\SerializadorDeArquivo;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class EducacensoExportController extends Controller
{
    // O serializador atual usa exclusivamente a V6 de 2026.
    private const EDICAO = 2026;

    private const SESSAO = 'educacenso_export_manifest';

    public function create(Request $request, string $municipio): Response
    {
        [$municipality, $rede, $escolas] = $this->contexto($request);
        $escolhida = $request->query('escola');
        if ($escolhida !== null) {
            abort_unless(is_string($escolhida) && $escolas->has($escolhida), 403);
        }

        return $this->tela($municipality, $rede, $escolas, $escolhida ?? ($rede ? 'rede' : $escolas->keys()->first()));
    }

    public function generate(Request $request, string $municipio, SerializadorDeArquivo $serializador): Response
    {
        [$municipality, $rede, $escolas] = $this->contexto($request);
        $abrangencia = $request->input('abrangencia');
        $selecionadas = $this->selecionar($escolas, $rede, $abrangencia);
        $data = $this->referencia();
        abort_unless(in_array($request->input('ano'), [self::EDICAO, (string) self::EDICAO], true)
            && $request->input('data_referencia') === $data, 422, 'Confirme o ano letivo e a data de referência do leiaute disponível.');
        $ano = SchoolYear::query()->where('year', self::EDICAO)->first();
        abort_unless($ano !== null, 422, 'Cadastre o ano letivo da edição disponível antes de gerar o arquivo.');

        $request->session()->forget(self::SESSAO);
        $resultado = $serializador->para($selecionadas, $ano, $data);
        $resumo = $resultado['resumo'];
        $manifesto = [];
        foreach ($resumo['lotes'] as $lote) {
            if ($lote['situacao'] === 'aceito_localmente') {
                $manifesto[$lote['nome']] = $lote['sha256'];
            }
        }

        // Nunca guardar nem entregar o conteúdo junto com o HTML.
        unset($resultado);
        $token = Str::random(64);
        $this->auditar('generated', $abrangencia, $ano, $data, $resumo);
        $request->session()->put(self::SESSAO, [
            'token' => $token,
            'usuario' => (string) $request->user()->id,
            'municipio' => (string) $municipality->id,
            'abrangencia' => $abrangencia,
            'ano_id' => $ano->id,
            'ano' => $ano->year,
            'data_referencia' => $data,
            'lotes' => $manifesto,
        ]);

        return $this->tela($municipality, $rede, $escolas, $abrangencia, $resumo, $token);
    }

    public function download(Request $request, string $municipio, SerializadorDeArquivo $serializador): Response
    {
        [$municipality, $rede, $escolas] = $this->contexto($request);
        $manifesto = $request->session()->get(self::SESSAO);
        $token = $request->input('token');
        $nome = $request->input('lote');
        abort_unless(is_array($manifesto) && is_string($token) && is_string($nome)
            && ($manifesto['usuario'] ?? null) === (string) $request->user()->id
            && ($manifesto['municipio'] ?? null) === (string) $municipality->id
            && hash_equals($manifesto['token'], $token)
            && isset($manifesto['lotes'][$nome]), 403);

        // O escopo vem do manifesto do servidor, nunca de um campo do
        // formulário de download. Revalidar também eventual revogação.
        $abrangencia = $manifesto['abrangencia'];
        $selecionadas = $this->selecionar($escolas, $rede, $abrangencia);
        $ano = SchoolYear::query()->where('year', self::EDICAO)->first();
        $data = $this->referencia();
        if ($ano === null || $ano->id !== $manifesto['ano_id']
            || $ano->year !== $manifesto['ano'] || $data !== $manifesto['data_referencia']) {
            $request->session()->forget(self::SESSAO);

            return $this->tela($municipality, $rede, $escolas, $abrangencia,
                erro: 'A referência mudou. Gere o resumo novamente antes de baixar.')->setStatusCode(409);
        }

        $resultado = $serializador->para($selecionadas, $ano, $data);
        $lote = collect($resultado['lotes'])->firstWhere('nome', $nome);
        if ($lote === null || ! hash_equals($manifesto['lotes'][$nome], hash('sha256', $lote['conteudo']))) {
            $request->session()->forget(self::SESSAO);

            // A página de erro 409 é genérica; a própria tela orienta a gerar de novo.
            return $this->tela($municipality, $rede, $escolas, $abrangencia,
                erro: 'Os dados mudaram desde a geração. Gere o resumo novamente antes de baixar.')->setStatusCode(409);
        }

        $resumo = $resultado['resumo'];
        $this->auditar('downloaded', $abrangencia, $ano, $data, $resumo, $nome);

        return response($lote['conteudo'], 200, [
            'Content-Type' => 'text/plain; charset=ISO-8859-1',
            'Content-Disposition' => 'attachment; filename="'.$lote['nome'].'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{Municipality, bool, Collection} */
    private function contexto(Request $request): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $user = $request->user()?->fresh();
        abort_unless($user !== null, 403);
        $ids = app(SchoolAccess::class)->educacensoExportSchoolIds($user, $municipality);
        abort_if($ids === [], 403);
        abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403,
            'Confirme novamente o segundo fator antes de gerar ou baixar o arquivo.');

        $escolas = School::query()->where('status', 'active')
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')->orderBy('id')->get()->keyBy('id');
        abort_if($ids !== null && $escolas->isEmpty(), 403);

        return [$municipality, $ids === null, $escolas];
    }

    private function selecionar(Collection $escolas, bool $rede, mixed $abrangencia): Collection
    {
        abort_unless(is_string($abrangencia), 403);
        if ($abrangencia === 'rede') {
            abort_unless($rede, 403);

            return $escolas->values();
        }
        abort_unless($escolas->has($abrangencia), 403);

        return collect([$escolas->get($abrangencia)]);
    }

    private function referencia(): string
    {
        return CensusAgeGradeUniverse::dataReferenciaCenso(self::EDICAO)->toDateString();
    }

    private function tela(Municipality $municipality, bool $rede, Collection $escolas, string $abrangencia,
        ?array $resumo = null, ?string $token = null, ?string $erro = null): Response
    {
        return response()->view('census.export', [
            'municipality' => $municipality,
            'rede' => $rede,
            'escolas' => $escolas,
            'abrangencia' => $abrangencia,
            'ano' => self::EDICAO,
            'anoDisponivel' => SchoolYear::query()->where('year', self::EDICAO)->exists(),
            'dataReferencia' => $this->referencia(),
            'resumo' => $resumo,
            'token' => $token,
            'erro' => $erro,
        ])->header('Cache-Control', 'private, no-store');
    }

    /** Metadados explícitos, sem repassar arrays de registros ou a resposta completa à auditoria. */
    private function auditar(string $acao, string $abrangencia, SchoolYear $ano, string $data, array $resumo, ?string $nome = null): void
    {
        $lotes = [];
        foreach ($resumo['lotes'] as $lote) {
            if ($nome !== null && $lote['nome'] !== $nome) {
                continue;
            }
            $lotes[] = [
                'nome' => $lote['nome'], 'sha256' => $lote['sha256'], 'escolas' => $lote['escolas'],
                'recusas' => $lote['recusas_total'], 'avisos' => $lote['avisos_total'],
                'situacao' => $lote['situacao'],
            ];
        }
        app(AuditTrail::class)->record('tenant', 'educacenso_export.'.$acao, 'educacenso_export',
            $abrangencia === 'rede' ? null : $abrangencia, null, [
                'scope' => $abrangencia === 'rede' ? 'rede' : 'escola',
                'school_id' => $abrangencia === 'rede' ? null : $abrangencia,
                'census_year' => $ano->year, 'reference_date' => $data,
                'schools' => $resumo['total_escolas'], 'included' => $resumo['total_incluidas'],
                'excluded' => $resumo['total_excluidas'], 'lot_count' => count($lotes),
                // AuditTrail mascara arrays; JSON contém apenas estes campos fixos.
                'lots_manifest' => json_encode($lotes, JSON_THROW_ON_ERROR),
            ]);
    }
}
