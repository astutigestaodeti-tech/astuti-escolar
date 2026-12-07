<?php

namespace App\Http\Controllers;

use App\Academics\CensusAgeGradeUniverse;
use App\Auth\SchoolAccess;
use App\Educacenso\ModoGeracao;
use App\Educacenso\MontagemDaEscola;
use App\Educacenso\Tabelas;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class EducacensoSchoolController extends Controller
{
    public function show(Request $request, string $municipio, string $escola, MontagemDaEscola $montagem): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $school = School::query()->where('status', 'active')->findOrFail($escola);

        return $this->conference($municipality, $school, $montagem, false);
    }

    public function showForExport(Request $request, string $municipio, string $escola, MontagemDaEscola $montagem): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $ids = app(SchoolAccess::class)->educacensoExportSchoolIds($request->user(), $municipality);
        abort_unless($ids === null || in_array($escola, $ids, true), 403);
        $school = School::query()->where('status', 'active')->find($escola);
        abort_unless($school !== null, 403);
        $user = $request->user()?->fresh();
        abort_unless($user !== null && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403,
            'Confirme novamente o segundo fator para conferir o arquivo.');

        $anoEscolhido = $request->query('ano');
        abort_unless($anoEscolhido === null || (is_string($anoEscolhido) && preg_match('/\A20[0-9]{2}\z/D', $anoEscolhido) === 1), 422);
        $anoEscolhido = $anoEscolhido === null ? ModoGeracao::EDICAO : (int) $anoEscolhido;
        $ensaio = $request->query('ensaio') === '1';
        abort_unless(ModoGeracao::para($anoEscolhido) === ($ensaio ? 'ensaio' : 'normal'), 422);
        abort_if($ensaio && ! SchoolYear::query()->where('year', $anoEscolhido)->exists(), 422);

        return $this->conference($municipality, $school, $montagem, true, $anoEscolhido, $ensaio);
    }

    private function conference(Municipality $municipality, School $school, MontagemDaEscola $montagem, bool $fromExport, ?int $anoEscolhido = null, bool $ensaio = false): Response
    {
        $edicao = Tabelas::anoMaisRecente();
        $ano = SchoolYear::query()->where('year', $anoEscolhido ?? $edicao)->first();
        $dataReferencia = CensusAgeGradeUniverse::dataReferenciaCenso($ano?->year ?? $edicao)->toDateString();
        $resultado = $montagem->para($school, $ano, $dataReferencia, $ensaio);
        $parametros = ['municipio' => $municipality->slug, 'escola' => $school->id];
        $grupos = collect($resultado['pendencias'])->map(function (array $item) use ($parametros): array {
            $p = $item['pendencia'];
            $origem = $item['origem'];
            $url = match ($origem['tipo']) {
                'infraestrutura' => route('school.census.infrastructure.edit', $parametros),
                'turma' => in_array($item['regra'], ['26', '27', '50.7.7'], true)
                    ? route('school.classes.show', [...$parametros, 'turma' => $origem['id']])
                    : route('school.census.classes.edit', [...$parametros, 'turma' => $origem['id']]),
                'lista_turmas' => route('school.census.classes.index', $parametros),
                'lista_alunos' => route('school.census.students.index', $parametros),
                'lista_servidores' => route('school.census.staff.index', $parametros),
                'aluno' => match (true) {
                    $p->registro === '30' && $p->campo !== null && $p->campo >= 17 && $p->campo <= 49,
                    $p->registro === '60' && $p->campo !== null && $p->campo >= 10 && $p->campo <= 20 => route('school.students.special-education.edit', [...$parametros, 'aluno' => $origem['id']]),
                    $p->registro === '60' && $p->campo === 5 => route('school.students.show', [...$parametros, 'aluno' => $origem['id']]),
                    default => route('school.students.census.edit', [...$parametros, 'aluno' => $origem['id']]),
                },
                'servidor' => route('school.staff.census.edit', [...$parametros, 'servidor' => $origem['id']]),
                'atribuicao' => route('school.classes.teachers.census.edit', [...$parametros, 'turma' => $origem['turma'], 'atribuicao' => $origem['id']]),
                default => route('school.census.school.edit', $parametros),
            };
            // Nunca envia os valores de registros à view. Suprime detalhes
            // de saúde e caracteres do dado pessoal nas mensagens.
            $mensagem = $p->mensagem;
            if (($p->registro === '30' && $p->campo !== null && $p->campo >= 17 && $p->campo <= 49)
                || str_contains($mensagem, 'tem caractere não aceito')) {
                $mensagem = 'Confira o preenchimento do campo na tela de origem.';
            }

            return ['registro' => $p->registro, 'campo' => $p->campo, 'recusa' => $p->recusa(), 'mensagem' => $mensagem,
                'regra' => $p->regra ?? $item['regra'], 'nome' => $origem['nome'] ?? 'Escola', 'url' => $url];
        })->groupBy('registro')->sortKeys();

        return response()->view('census.educacenso-school', [
            'municipality' => $municipality, 'school' => $school, 'edicao' => $edicao,
            'contagens' => $resultado['contagens'], 'recusas' => $resultado['recusas'],
            'pronta' => $resultado['pronta'], 'grupos' => $grupos, 'fromExport' => $fromExport, 'ensaio' => $ensaio, 'anoLetivo' => $ano?->year ?? $edicao,
        ])->header('Cache-Control', 'private, no-store');
    }
}
