<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Accounts\PapeisDeAcesso;
use App\Audit\AuditTrail;
use App\Audit\DescricaoDaAuditoria;
use App\Models\Platform\Membership;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * E16: consulta da auditoria pela gestão municipal, com filtros, descrição
 * em palavras, detalhe do que mudou, impressão A4 e exportação em planilha.
 * Só leitura: a trilha continua imutável no banco.
 */
final class AuditConsultationController extends Controller
{
    private const POR_PAGINA = 50;

    private const LIMITE_EXPORTACAO = 20000;

    public function index(Request $request): Response
    {
        [$municipality, $actor, $filtros] = $this->preparar($request);
        $imprimir = (bool) ($filtros['imprimir'] ?? false);
        $consulta = $this->consulta($municipality, $filtros);
        $pagina = $imprimir ? null : (clone $consulta)->paginate(self::POR_PAGINA)->withQueryString();
        $linhas = $imprimir ? (clone $consulta)->limit(2000)->get() : collect($pagina->items());
        $total = $imprimir ? (clone $consulta)->count() : $pagina->total();
        app(AuditTrail::class)->record('platform', 'audit.viewed', User::class, $actor->id, null,
            ['origem' => $filtros['origem'], 'de' => $filtros['de'], 'ate' => $filtros['ate'], 'total' => $total], userId: $actor->id);

        $response = response()->view('audit.index', [
            'municipality' => $municipality, 'filtros' => $filtros, 'pagina' => $pagina, 'total' => $total, 'imprimir' => $imprimir,
            'linhas' => $this->descrever($linhas), 'usuarios' => $this->usuarios($municipality), 'modulos' => DescricaoDaAuditoria::modulos(),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function export(Request $request): StreamedResponse
    {
        [$municipality, $actor, $filtros] = $this->preparar($request);
        // Lê tudo antes de começar a enviar: a conexão da Prefeitura só vale durante a requisição.
        $linhas = $this->descrever($this->consulta($municipality, $filtros)->limit(self::LIMITE_EXPORTACAO)->get());
        app(AuditTrail::class)->record('platform', 'audit.exported', User::class, $actor->id, null,
            ['origem' => $filtros['origem'], 'de' => $filtros['de'], 'ate' => $filtros['ate'], 'total' => $linhas->count()], userId: $actor->id);
        $nome = 'auditoria-'.$filtros['de'].'-a-'.$filtros['ate'].'.csv';

        return response()->streamDownload(function () use ($linhas): void {
            $saida = fopen('php://output', 'wb');
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, ['Data e hora', 'Usuário', 'Papel', 'O que foi feito', 'Módulo', 'Registro', 'Campos alterados', 'IP', 'Código da ação'], ';');
            foreach ($linhas as $linha) {
                fputcsv($saida, [$linha->quando, $linha->usuario, $linha->papel, $linha->frase, $linha->modulo, $linha->registro,
                    collect($linha->campos)->map(fn (array $c): string => $c['campo'].': '.$c['antes'].' -> '.$c['depois'])->implode(' | '),
                    $linha->ip, $linha->acao], ';');
            }
            fclose($saida);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** @return array{0: mixed, 1: User, 2: array} */
    private function preparar(Request $request): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $actor = $request->user();
        abort_unless($actor !== null && app(GradeAccess::class)->isMunicipalManager($actor, $municipality), 403);
        $filtros = $request->validate([
            'origem' => ['nullable', Rule::in(['prefeitura', 'acesso'])],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
            'usuario' => ['nullable', 'uuid'],
            'modulo' => ['nullable', 'string', Rule::in(array_keys(DescricaoDaAuditoria::modulos()))],
            'busca' => ['nullable', 'string', 'max:120'],
            'imprimir' => ['nullable', 'boolean'],
        ]);
        $filtros['origem'] ??= 'prefeitura';
        $filtros['ate'] ??= today('America/Sao_Paulo')->toDateString();
        $filtros['de'] ??= Carbon::parse($filtros['ate'])->subDays(6)->toDateString();
        abort_if(Carbon::parse($filtros['de'])->diffInDays(Carbon::parse($filtros['ate'])) > 366, 422, 'Consulte no máximo um ano por vez.');

        return [$municipality, $actor, $filtros];
    }

    private function consulta(mixed $municipality, array $filtros): Builder
    {
        $prefeitura = $filtros['origem'] === 'prefeitura';
        // A data é a de Brasília; o banco guarda o horário local da instalação.
        $q = DB::connection($prefeitura ? 'tenant' : 'platform')->table($prefeitura ? 'audit_logs' : 'platform_audit_logs')
            ->where('occurred_at', '>=', $filtros['de'].' 00:00:00')
            ->where('occurred_at', '<', Carbon::parse($filtros['ate'])->addDay()->toDateString().' 00:00:00')
            ->select(['id', 'occurred_at', 'user_id', 'role', 'action', 'auditable_type', 'auditable_id', 'before', 'after', 'ip'])
            ->orderByDesc('occurred_at')->orderByDesc('id');
        if (! $prefeitura) {
            // Entradas e contas ficam na base central: só as pessoas desta Prefeitura.
            $q->whereIn('user_id', Membership::query()->where('municipality_id', $municipality->id)->pluck('user_id')->unique()->values()->all() ?: ['00000000-0000-0000-0000-000000000000']);
        }
        if (isset($filtros['usuario'])) {
            $q->where('user_id', $filtros['usuario']);
        }
        if (isset($filtros['modulo'])) {
            $q->where('action', 'like', str_replace(['%', '_'], ['\%', '\_'], $filtros['modulo']).'.%');
        }
        if (($filtros['busca'] ?? '') !== '') {
            // A busca procura no código da ação e no registro; a frase em palavras vem da tradução.
            $termo = '%'.str_replace(['%', '_'], ['\%', '\_'], Str::lower(Str::ascii(trim($filtros['busca'])))).'%';
            $acoes = collect(DB::connection($prefeitura ? 'tenant' : 'platform')->table($prefeitura ? 'audit_logs' : 'platform_audit_logs')->distinct()->pluck('action'))
                ->filter(fn (string $a): bool => str_contains(Str::lower(Str::ascii(DescricaoDaAuditoria::frase($a).' '.DescricaoDaAuditoria::modulo($a))), trim($termo, '%')))->values()->all();
            $q->where(fn (Builder $w) => $w->whereRaw('LOWER(action) LIKE ?', [$termo])->orWhereRaw('LOWER(auditable_id) LIKE ?', [$termo])
                ->when($acoes !== [], fn (Builder $x) => $x->orWhereIn('action', $acoes)));
        }

        return $q;
    }

    private function descrever(Collection $linhas): Collection
    {
        $nomes = User::query()->whereIn('id', $linhas->pluck('user_id')->filter()->unique()->values()->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->pluck('name', 'id');

        return $linhas->map(function (object $l) use ($nomes): object {
            $antes = is_string($l->before) ? (json_decode($l->before, true) ?: []) : [];
            $depois = is_string($l->after) ? (json_decode($l->after, true) ?: []) : [];
            $campos = [];
            foreach (array_unique([...array_keys($antes), ...array_keys($depois)]) as $campo) {
                $a = $this->valor($antes[$campo] ?? null);
                $d = $this->valor($depois[$campo] ?? null);
                if ($a !== $d) {
                    $campos[] = ['campo' => str_replace('_', ' ', (string) $campo), 'antes' => $a, 'depois' => $d];
                }
            }

            return (object) [
                'id' => $l->id,
                'quando' => Carbon::parse($l->occurred_at)->format('d/m/Y H:i:s'),
                'usuario' => $l->user_id ? ($nomes[$l->user_id] ?? 'Conta removida') : 'Sistema',
                'papel' => collect(explode(',', (string) $l->role))->filter()->map(fn (string $p) => PapeisDeAcesso::rotulo(trim($p)))->implode(', '),
                'acao' => $l->action,
                'frase' => DescricaoDaAuditoria::frase($l->action),
                'modulo' => DescricaoDaAuditoria::modulo($l->action),
                'registro' => trim((DescricaoDaAuditoria::tipo($l->auditable_type) ?? '').' '.($l->auditable_id ? substr($l->auditable_id, 0, 8) : '')),
                'campos' => array_slice($campos, 0, 30),
                'ip' => $l->ip,
            ];
        });
    }

    private function valor(mixed $v): string
    {
        return match (true) {
            $v === null => '-',
            is_bool($v) => $v ? 'sim' : 'não',
            is_array($v) => Str::limit(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 120),
            default => Str::limit((string) $v, 120),
        };
    }

    private function usuarios(mixed $municipality): Collection
    {
        return User::query()->whereIn('id', Membership::query()->where('municipality_id', $municipality->id)->pluck('user_id')->unique()->values()->all() ?: ['00000000-0000-0000-0000-000000000000'])
            ->orderBy('name')->get(['id', 'name']);
    }
}
