<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#13243b">
    <title>@yield('title', 'Escolas') | Astuti Gestão Escolar</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="preload" href="{{ asset('fonts/atkinson-hyperlegible-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('fonts/source-serif-4-latin-wght-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="{{ asset('css/astuti.css') }}?v={{ filemtime(public_path('css/astuti.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/documento-oficial.css') }}?v={{ filemtime(public_path('css/documento-oficial.css')) }}">
    @include('navigation.assets')
    <link rel="stylesheet" href="{{ asset('css/barra-superior.css') }}?v={{ filemtime(public_path('css/barra-superior.css')) }}">
    <script src="{{ asset('js/barra-superior.js') }}?v={{ filemtime(public_path('js/barra-superior.js')) }}" defer></script>
    @stack('head')
    <link rel="stylesheet" href="{{ asset('css/impressao-municipal.css') }}?v={{ filemtime(public_path('css/impressao-municipal.css')) }}" media="print">
</head>
<body class="@yield('body-class') @unless(View::hasSection('timbre-proprio')) impressao-municipal-comum @endunless">
@php
    // Brasão próprio do município, quando existir em public/images/brasao-{slug}.webp.
    $brasao = 'images/brasao-'.$municipality->slug.'.webp';
    $temBrasao = preg_match('/\A[a-z0-9-]+\z/', (string) $municipality->slug) === 1 && is_file(public_path($brasao));
    $nomeCurto = trim(preg_replace('/^Prefeitura Municipal de\s+/iu', '', (string) $municipality->legal_name));
    $partes = preg_split('/\s+/u', $nomeCurto) ?: [];
    $monograma = mb_strtoupper(mb_substr($partes[0] ?? '', 0, 1).mb_substr($partes[count($partes) - 1] ?? '', 0, 1));
    $usuario = auth()->user();
    $nomesPapeis = ['municipal_manager' => 'Gestão municipal', 'school_director' => 'Direção escolar', 'school_secretary' => 'Secretaria escolar', 'teacher' => 'Professor(a)', 'psicologo' => 'Psicologia', 'assistente_social' => 'Serviço Social', 'pedagogo_equipe' => 'Pedagogia da equipe', 'pnae_nutritionist' => 'Nutrição PNAE', 'cadunico_manager' => 'Gestão do Cadastro Único'];
    $papeisUsuario = $usuario
        ? \App\Models\Platform\Membership::query()
            ->where('user_id', $usuario->id)->where('municipality_id', $municipality->id)->where('status', 'active')
            ->pluck('role')->unique()
        : collect();
    $papelUsuario = $papeisUsuario->sortBy(fn ($papel) => array_search($papel, array_keys($nomesPapeis), true))
        ->map(fn ($papel) => $nomesPapeis[$papel] ?? null)->filter()->first();
    $iniciaisUsuario = mb_strtoupper(collect(preg_split('/\s+/u', trim((string) ($usuario?->name ?? ''))) ?: [])->filter()->take(2)->map(fn ($p) => mb_substr($p, 0, 1))->implode(''));
    $navegacao = app(\App\Navigation\CatalogoNavegacao::class)->para(request(), $municipality, escolaCarregada: $school ?? null);
    $parametrosMunicipio = ['municipio' => $municipality->slug];
    $parametrosEscola = [...$parametrosMunicipio, 'escola' => request()->route('escola')];
    $voltarFallback = match (request()->route()?->getName()) {
        'schools.index' => route('home'),
        'diary.home' => route('schools.index', $parametrosMunicipio),
        'primeira-infancia.index' => route('home'),
        'primeira-infancia.create', 'primeira-infancia.preview', 'primeira-infancia.batch', 'primeira-infancia.show' => route('primeira-infancia.index', $parametrosMunicipio),
        'waitlist.index' => route('schools.index', $parametrosMunicipio),
        'waitlist.create', 'waitlist.show' => route('waitlist.index', $parametrosMunicipio),
        'waitlist.enroll.form' => route('waitlist.show', [...$parametrosMunicipio, 'pedido' => request()->route('pedido')]),
        'network.panel.index' => route('schools.index', $parametrosMunicipio),
        'team.index' => route('home'),
        'team.show', 'team.document' => route('team.index', $parametrosMunicipio),
        'team.indicators' => route('network.panel.index', $parametrosMunicipio),
        'secretariat.monthly.index', 'institution.edit' => route('network.panel.index', $parametrosMunicipio),
        'literacy.network', 'literacy.settings' => route('network.panel.index', $parametrosMunicipio),
        'school.literacy.panel' => route('schools.show', $parametrosEscola),
        'school.literacy.classroom', 'school.literacy.save' => route('school.classes.show', [...$parametrosEscola, 'turma' => request()->route('turma')]),
        'active-search.network', 'active-search.parameters' => route('network.panel.index', $parametrosMunicipio),
        'presence.network' => route('network.panel.index', $parametrosMunicipio),
        'presence.report' => route('presence.network', $parametrosMunicipio),
        'school.presence.report' => route('school.presence.index', $parametrosEscola),
        'school.presence.index' => route('schools.show', $parametrosEscola),
        'school.active-search.index', 'school.active-search.detail', 'school.active-search.save', 'school.active-search.contact', 'school.active-search.issue', 'school.active-search.document', 'school.active-search.revoke' => route('schools.show', $parametrosEscola),
        'school.active-search.class' => route('school.classes.show', [...$parametrosEscola, 'turma' => request()->route('turma')]),
        'pedagogical.network', 'census.readiness.index', 'equity.vaar.index', 'integral.index', 'meals.menu', 'meals.report' => route('network.panel.index', $parametrosMunicipio),
        'meals.menu.save', 'meals.menu.copy' => route('meals.menu', $parametrosMunicipio),
        'school.meals.index', 'school.meals.save', 'school.meals.menu', 'school.meals.kitchen', 'school.meals.allergies', 'school.meals.report' => route('schools.show', $parametrosEscola),
        'integral.school', 'integral.hours.update' => route('schools.show', $parametrosEscola),
        'integral.target', 'integral.revenue', 'integral.expense.store', 'integral.expense.evidence' => route('integral.index', $parametrosMunicipio),
        'pedagogical.school' => route('schools.show', $parametrosEscola),
        'pedagogical.council.index', 'pedagogical.council.save', 'pedagogical.council.transition' => route('school.classes.show', [...$parametrosEscola, 'turma' => request()->route('turma')]),
        'equity.vaar.school' => route('schools.show', $parametrosEscola),
        'equity.vaar.condition', 'equity.vaar.evidence' => route('equity.vaar.index', $parametrosMunicipio),
        'academic.components.index', 'academic.periods.index' => route('schools.index', $parametrosMunicipio),
        'schools.show', 'enrollments.diagnostics.network' => route('schools.index', $parametrosMunicipio),
        'school.enrollments.diagnostics' => route('school.enrollments.index', $parametrosEscola),
        'school.staff.index', 'school.staff.create', 'school.staff.store', 'school.staff.edit', 'school.staff.update', 'school.staff.remove.form', 'school.staff.destroy',
        'school.classes.index', 'school.students.index', 'school.enrollments.index', 'school.absences.index', 'school.pendencies.index', 'school.transport.routes.index' => route('schools.show', $parametrosEscola),
        'school.classes.show', 'school.classes.create', 'school.classes.store', 'school.classes.edit', 'school.classes.update'
            => route('school.classes.index', $parametrosEscola),
        'school.classes.teachers.store', 'school.classes.teachers.end',
        'school.classes.grades.index', 'school.classes.grades.store', 'school.classes.grades.correct',
        'school.classes.renewal.index', 'school.classes.renewal.store',
        'school.classes.year-end.index', 'school.classes.year-end.minutes',
        'school.classes.year-end.confirm', 'school.classes.year-end.close', 'school.classes.year-end.reopen',
        'school.classes.lessons.report', 'school.classes.lessons.store',
        'school.classes.attendance.index', 'school.classes.attendance.store', 'school.classes.attendance.correct', 'school.classes.attendance.monthly'
            => route('school.classes.show', [...$parametrosEscola, 'turma' => request()->route('turma')]),
        'school.students.show', 'school.students.create' => route('school.students.index', $parametrosEscola),
        'school.students.declarations.create', 'school.students.declarations.store', 'school.students.declarations.show', 'school.students.declarations.revoke'
            => route('school.enrollments.index', $parametrosEscola),
        'school.students.edit', 'school.students.report-card.show', 'school.students.print.configure', 'school.students.print.preview',
        'school.students.guardians.unlink.form', 'school.students.guardians.unlink',
        'school.students.pickups.create', 'school.students.pickups.store', 'school.students.pickups.edit', 'school.students.pickups.update',
        'school.students.pickups.remove.form', 'school.students.pickups.remove',
        'school.enrollments.transfer.form', 'school.enrollments.end.form', 'school.enrollments.delete-registration.form'
            => route('school.students.show', [...$parametrosEscola, 'aluno' => request()->route('aluno')]),
        'school.imports.students.index', 'school.imports.transport.index' => route('schools.show', $parametrosEscola),
        'school.imports.students.preview' => route('school.imports.students.index', $parametrosEscola),
        'school.imports.transport.preview' => route('school.imports.transport.index', $parametrosEscola),
        default => route('schools.index', $parametrosMunicipio),
    };
@endphp
<a class="pular" href="#conteudo">Pular para o conteúdo</a>
@if (collect($navegacao["menu"])->except("Conta")->isNotEmpty())<a class="pular" href="#menu-principal">Ir para o menu</a>@endif

<div class="app app-barra">
    <header class="cabecalho-sistema" data-nav-mobile>
        <div class="cabecalho-linha">
            <a class="municipio municipio-barra" href="{{ route('schools.index', $parametrosMunicipio) }}">
                @if ($temBrasao)
                    <img class="municipio-brasao" src="{{ asset($brasao) }}" alt="Brasão de {{ $nomeCurto }}" width="64" height="62">
                @else
                    <span class="municipio-monograma" aria-hidden="true">{{ $monograma }}</span>
                @endif
                <span class="municipio-texto">
                    <span class="municipio-nome">{{ $municipality->legal_name }}</span>
                    <span class="municipio-orgao">Secretaria Municipal de Educação</span>
                </span>
            </a>

            @if ($navegacao['escola'])
                <div class="nav-contexto">
                    <h2 id="nav-contexto-titulo"><span class="sr-only">Escola aberta: </span>{{ $navegacao['escola'] }}</h2>
                    @if ($navegacao['trocarEscola'] ?? null)
                        @include('navigation.item', ['item' => $navegacao['trocarEscola'], 'grupoDireto' => null, 'trocaEscola' => true])
                    @endif
                </div>
            @endif

            <div class="cabecalho-ferramentas">
                @include('navigation.search', ['navegacao' => $navegacao])
                <button type="button" class="barra-menu-movel" data-nav-toggle aria-controls="menu-principal" aria-expanded="true" hidden>
                    <x-icon name="menu" :size="18" /><span>Menu</span>
                </button>
                @if ($usuario)
                    <div class="usuario-area">
                        <button type="button" class="usuario-gatilho" aria-expanded="false" aria-controls="menu-usuario" data-barra-gatilho>
                            <span class="usuario-iniciais" aria-hidden="true">{{ $iniciaisUsuario }}</span>
                            <span class="usuario-texto"><span class="usuario-nome">{{ $usuario->name }}</span><small>{{ $papelUsuario ? $papelUsuario.', '.$nomeCurto : $nomeCurto }}</small></span>
                            <x-icon name="seta-baixo" :size="15" class="barra-seta" />
                            <span class="sr-only">: opções da conta</span>
                        </button>
                        <div id="menu-usuario" class="barra-submenu submenu-usuario" hidden>
                            @if (! empty($navegacao['menu']['Conta']))
                                @foreach ($navegacao['menu']['Conta'] as $item)
                                    @include('navigation.item', ['item' => $item, 'grupoDireto' => null, 'trocaEscola' => false])
                                @endforeach
                            @else
                                <a class="menu-item" href="{{ route('two-factor.settings') }}"><span>Segurança da conta</span></a>
                                <form method="POST" action="{{ route('logout') }}">
                                    @csrf
                                    <button class="menu-item nav-sair" type="submit">Sair</button>
                                </form>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
        </div>
        @if (collect($navegacao['menu'])->except('Conta')->isNotEmpty())
            <div class="cabecalho-menu">
                @include('navigation.barra', ['navegacao' => $navegacao])
            </div>
        @endif
    </header>

    <div class="area">
        <div class="topo topo-trilha">
            <nav class="trilha" aria-label="Você está em">
                @hasSection('trilha')
                    @yield('trilha')
                @else
                    @if ($navegacao['escola'])<span>{{ $navegacao['escola'] }}</span>@endif
                    @if ($navegacao['grupo'])<span aria-hidden="true">/</span><span>{{ $navegacao['grupo'] }}</span>@endif
                    <span aria-current="page">{{ $navegacao['ativo'] ?? $nomeCurto }}</span>
                @endif
            </nav>
        </div>

        <main class="conteudo" id="conteudo">
            @if (app()->environment('local'))
                <div class="aviso-demo" role="note"><x-icon name="alerta" /><span><strong>Ambiente de desenvolvimento.</strong> Use somente dados fictícios.</span></div>
            @endif

            @unless ($ocultarVoltar ?? false)
                <x-voltar-anterior :fallback="$voltarFallback" :municipio="$municipality->slug" />
            @endunless

            {{-- Qualquer tela impressa sai com o timbre oficial (brasão, Prefeitura e Secretaria).
                 Documentos com timbre próprio declaram @section('timbre-proprio'). --}}
            @unless (View::hasSection('timbre-proprio'))
                <div class="so-impressao timbre-impressao">
                    <x-documento.timbre :municipality="$municipality" :school-name="isset($school) && $school instanceof \App\Models\Tenant\School ? $school->name : null" :school-inep="isset($school) && $school instanceof \App\Models\Tenant\School ? $school->inep_code : null" />
                    <h1>@yield('title', 'Escolas')</h1>
                </div>
            @endunless

            <x-retomada-formulario />
            @yield('content')

            @unless (View::hasSection('timbre-proprio'))
                <div class="so-impressao timbre-impressao-rodape"><x-documento.rodape :municipality="$municipality" :aviso="false" :school="isset($school) && $school instanceof \App\Models\Tenant\School ? $school : null" /></div>
            @endunless

            <footer class="rodape"><span class="rodape-marca"><x-astuti-marca /> <span>© {{ date('Y') }} Astuti Gestão Escolar</span></span><span>Acesso restrito às unidades autorizadas para a sua conta. As permissões são conferidas a cada acesso.</span></footer>
            @php
                $versao = \App\Support\SystemInfo::version();
            @endphp
            <p class="rodape-versao">
                @if ($versao['commit'])
                    Versão {{ $versao['commit'] }}@if ($versao['updated_at']), atualizada em {{ $versao['updated_at']->format('d/m/Y') }} às {{ $versao['updated_at']->format('H:i') }}@endif
                @else
                    Versão não identificada
                @endif
            </p>
        </main>
    </div>
</div>
</body>
</html>
