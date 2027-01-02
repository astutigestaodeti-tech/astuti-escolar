{{-- AU-044: um caminho claro por papel para fechar os bimestres e publicar o boletim. --}}
@php
    $acessoNotas = app(\App\Academics\GradeAccess::class);
    $gestaoRede = $acessoNotas->isMunicipalManager(auth()->user(), $municipality);
    $direcao = $acessoNotas->isSchoolDirector(auth()->user(), $municipality, $school);
    $periodosTurma = $class->school_year_id ? \App\Models\Tenant\AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->orderBy('number')->get() : collect();
    $publicadas = \App\Models\Tenant\ReportCardPublication::query()->where('school_class_id', $class->id)->whereNotNull('sealed_at')
        ->get(['academic_period_id', 'version'])->groupBy('academic_period_id')->map(fn ($v) => $v->max('version'));
@endphp
@if ($periodosTurma->isNotEmpty() && $acessoNotas->isElementary($class) && ($gestaoRede || $direcao))
    <section class="folha" aria-labelledby="titulo-bimestres-turma">
        <div class="folha-cabecalho"><div>
            <h2 id="titulo-bimestres-turma">Bimestres da turma</h2>
            <p>A Secretaria de Educação fecha cada bimestre para toda a rede. Depois do fechamento, só a gestão da escola corrige notas, sempre com motivo. A direção publica o boletim da turma.</p>
        </div></div>
        <div class="folha-corpo">
            <div class="rolagem">
                <table class="tabela">
                    <thead><tr><th scope="col">Período</th><th scope="col">Situação</th><th scope="col">Boletim</th></tr></thead>
                    <tbody>
                        @foreach ($periodosTurma as $periodoTurma)
                            <tr>
                                <th scope="row">{{ $periodoTurma->number }}º {{ $periodoTurma->kind }}</th>
                                <td>{{ $periodoTurma->closed_at ? 'Fechado em '.$periodoTurma->closed_at->timezone('America/Sao_Paulo')->format('d/m/Y') : 'Aberto' }}</td>
                                <td>{{ $publicadas->has($periodoTurma->id) ? 'Publicado, versão '.$publicadas[$periodoTurma->id] : 'Não publicado' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="formulario-acoes">
                @if ($gestaoRede)
                    <a class="botao secundario" href="{{ route('academic.periods.index', ['municipio' => $municipality->slug, 'ano' => $class->school_year_id]) }}">Fechar bimestres da rede</a>
                @else
                    <p class="texto-ajuda">Para fechar um bimestre, fale com a Secretaria de Educação.</p>
                @endif
                @if ($direcao)
                    <a class="botao secundario" href="{{ route('school.classes.report-publications.index', $parametrosTurma) }}">Publicar boletim da turma</a>
                @else
                    <p class="texto-ajuda">A publicação do boletim fica com a direção da escola.</p>
                @endif
            </div>
        </div>
    </section>
@endif
