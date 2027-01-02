<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Educacenso\RetornoDoEducacenso;
use App\Educacenso\Tabelas;
use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Support\Plural;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Retorno do Educacenso: lê o arquivo de exportação, mostra o que será
 * vinculado e só grava depois da confirmação. O arquivo não é guardado;
 * entre a conferência e a confirmação, a sessão guarda códigos,
 * identificadores internos e assinaturas dos critérios de conferência. Exclusivo da gestão municipal, com segundo
 * fator recente.
 */
class EducacensoReturnController extends Controller
{
    private const SESSAO = 'educacenso_retorno';

    private const LIMITE_DA_LISTA = 300;

    public function create(Request $request, string $municipio): Response
    {
        $municipality = $this->authorize($request);
        $request->session()->forget(self::SESSAO);

        return response()->view('census.return-form', [
            'municipality' => $municipality,
            'ano' => Tabelas::anoMaisRecente(),
            'gravados' => InepIdentifier::query()->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, string $municipio): Response|RedirectResponse
    {
        $municipality = $this->authorize($request);
        $request->session()->forget(self::SESSAO);
        $request->validate([
            'arquivo' => ['required', 'file', 'max:'.(RetornoDoEducacenso::TAMANHO_MAXIMO / 1024), 'extensions:txt,zip'],
        ], [
            'arquivo.required' => 'Escolha o arquivo de exportação baixado do Educacenso.',
            'arquivo.max' => 'O arquivo passa de 20 MB.',
            'arquivo.extensions' => 'Envie o .txt ou o .zip baixado do Educacenso.',
        ]);
        $arquivo = $request->file('arquivo');
        $ano = Tabelas::anoMaisRecente();
        try {
            $db = DB::connection('tenant');
            $retorno = $db->transaction(function () use ($db, $arquivo, $ano): RetornoDoEducacenso {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

                return RetornoDoEducacenso::doArquivo((string) $arquivo->getRealPath(), (string) $arquivo->getClientOriginalName(), $ano);
            });
        } catch (QueryException) {
            return redirect()->route('census.return.create', ['municipio' => $municipality->slug])
                ->withErrors(['arquivo' => 'Não foi possível conferir o arquivo. Envie-o novamente.']);
        }

        $token = (string) Str::uuid();
        $plano = $retorno->erros === [] ? $retorno->plano() : [];
        $request->session()->put(self::SESSAO, [
            'token' => $token, 'ano' => $ano, 'sha256' => $retorno->sha256, 'plano' => $plano,
            'contagem' => $retorno->contagem(), 'escolas' => $retorno->escolas, 'fora' => count($retorno->escolasDeFora),
            'valido' => $retorno->erros === [],
            'confirmacao' => $retorno->erros === [] ? $retorno->confirmacao() : null,
            'usuario' => (string) $request->user()->getAuthIdentifier(),
            'municipio' => (string) $municipality->id,
            'expira' => now()->addMinutes((int) config('session.lifetime'))->getTimestamp(),
        ]);

        return response()->view('census.return-preview', [
            'municipality' => $municipality,
            'retorno' => $retorno,
            'contagem' => $retorno->contagem(),
            'porTipo' => collect($plano)->countBy('tipo'),
            'problemas' => $retorno->problemas()->take(self::LIMITE_DA_LISTA),
            'totalProblemas' => $retorno->problemas()->count(),
            'token' => $token,
            'temPlano' => $plano !== [],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $this->authorize($request);
        $sessao = $request->session()->get(self::SESSAO);
        $usuario = (string) $request->user()->getAuthIdentifier();
        $token = $request->input('token');
        $voltar = fn (): RedirectResponse => redirect()->route('census.return.create', ['municipio' => $municipality->slug]);
        if (! is_array($sessao) || ! is_string($token)
            || ! hash_equals((string) ($sessao['token'] ?? ''), $token)
            || ($sessao['usuario'] ?? null) !== $usuario
            || ($sessao['municipio'] ?? null) !== (string) $municipality->id
            || ($sessao['expira'] ?? 0) <= now()->getTimestamp()
            || ! ($sessao['valido'] ?? false) || ! is_array($sessao['confirmacao'] ?? null)) {
            return $voltar()->withErrors(['arquivo' => 'A conferência expirou ou não é válida. Envie o arquivo de novo.']);
        }
        $request->session()->forget(self::SESSAO);

        try {
            // O cache central suporta adição atômica. A chave fica consumida
            // até depois do prazo da prévia, inclusive se a gravação falhar.
            // Esquecer a sessão sozinho não protege duas requisições que já
            // tenham lido o mesmo estado.
            if (! Cache::add('educacenso-retorno:'.hash('sha256', $token), true, (int) config('session.lifetime') * 60 + 60)) {
                return $voltar()->withErrors(['arquivo' => 'Esta conferência já foi utilizada. Envie o arquivo de novo.']);
            }

            $resultado = DB::connection('tenant')->transaction(function () use ($sessao, $usuario): ?array {
                $db = DB::connection('tenant');
                // Serializa confirmações e impede novas linhas/alterações
                // entre a revalidação e o commit, inclusive códigos ainda
                // inexistentes. Apenas durante a confirmação, sem guardar
                // o arquivo. Lock limitado para não bloquear a rede.
                $db->statement("SET LOCAL lock_timeout = '5s'");
                $db->statement('LOCK TABLE inep_identifiers IN SHARE ROW EXCLUSIVE MODE');
                $db->statement('LOCK TABLE schools, school_classes, school_class_census, students, student_enrollments, staff_members, staff_census IN SHARE MODE');

                if ($sessao['ano'] !== Tabelas::anoMaisRecente()) {
                    return null;
                }
                $atual = RetornoDoEducacenso::revalidar($sessao['ano'], $sessao['sha256'], $sessao['confirmacao']);
                if (! hash_equals($sessao['confirmacao']['estado'], $atual->confirmacao()['estado'])
                    || $sessao['plano'] !== $atual->plano() || $sessao['contagem'] !== $atual->contagem()) {
                    return null;
                }

                $gravados = 0;
                $ignorados = $atual->contagem()[RetornoDoEducacenso::IGUAL];
                $porTipo = array_fill_keys(array_keys(InepIdentifier::KINDS), 0);
                foreach ($atual->plano() as $item) {
                    InepIdentifier::query()->create([
                        'id' => (string) Str::uuid(), 'kind' => $item['tipo'], 'entity_id' => $item['entidade'],
                        'inep_code' => $item['codigo'], 'census_year' => $sessao['ano'], 'imported_by' => $usuario,
                    ]);
                    $gravados++;
                    $porTipo[$item['tipo']]++;
                }
                app(AuditTrail::class)->record('tenant', 'educacenso_return.imported', 'educacenso_return', null, null, [
                    'file_sha256' => $sessao['sha256'], 'census_year' => $sessao['ano'], 'schools' => $atual->escolas,
                    'linked' => $gravados, 'skipped' => $ignorados,
                    'students' => $porTipo[InepIdentifier::STUDENT], 'staff' => $porTipo[InepIdentifier::STAFF_MEMBER],
                    'classes' => $porTipo[InepIdentifier::SCHOOL_CLASS], 'enrollments' => $porTipo[InepIdentifier::ENROLLMENT],
                    'conflicts' => $atual->contagem()[RetornoDoEducacenso::CONFLITO],
                    'mismatches' => $atual->contagem()[RetornoDoEducacenso::DIVERGENTE],
                    'not_found' => $atual->contagem()[RetornoDoEducacenso::NAO_ENCONTRADO],
                ]);

                return [$gravados, $ignorados];
            });
        } catch (QueryException) {
            // Nunca encaminhar SQL, bindings ou a exceção original ao log
            // ou à interface: podem conter códigos ou dados de pessoas.
            return $voltar()->withErrors(['arquivo' => 'Não foi possível confirmar o retorno. Nada foi gravado. Envie o arquivo novamente para conferir.']);
        }

        if ($resultado === null) {
            return $voltar()->withErrors(['arquivo' => 'Cadastros ou identificadores mudaram desde a conferência. Nada foi gravado. Envie o arquivo de novo para conferir os problemas.']);
        }

        [$gravados, $ignorados] = $resultado;
        $mensagem = $gravados === 0
            ? 'Retorno do Educacenso conferido: nenhum código novo para gravar.'
            : 'Retorno do Educacenso importado: '.Plural::de($gravados, 'código gravado', 'códigos gravados').'.';
        if ($ignorados > 0) {
            $mensagem .= " {$ignorados} já estavam gravados e foram mantidos.";
        }

        return $voltar()->with('status', $mensagem);
    }

    private function authorize(Request $request): mixed
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);

        return $municipality;
    }
}
