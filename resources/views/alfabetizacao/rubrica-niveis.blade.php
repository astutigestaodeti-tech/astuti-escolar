@foreach ($dominios as $dominio => $titulo)
    <article class="equidade-bloco-indicador">
        <h3>{{ $titulo }}</h3>
        <div class="rolagem equidade-rolagem" role="region" tabindex="0" aria-label="Níveis de {{ $titulo }}">
            <table class="equidade-tabela-projetada">
                <caption>Níveis de {{ $titulo }} da versão {{ $version->version }}</caption>
                <thead><tr><th scope="col">Código</th><th scope="col">Rótulo</th><th scope="col">Descrição pedagógica</th></tr></thead>
                <tbody>
                    @forelse ($levels->get($dominio, collect()) as $level)
                        <tr><th scope="row">{{ $level->level_code }}</th><td>{{ $level->label }}</td><td>{{ $level->description }}</td></tr>
                    @empty
                        <tr><td colspan="3">Nenhum nível neste domínio.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </article>
@endforeach
