{{-- Componente privado. Somente montar depois da autorização técnica e 2FA. --}}
{{-- AU-036 a AU-038: versão instalada e atualizações feitas pelo script atual. --}}
<section class="folha" aria-labelledby="agente-resumo">
    <div class="folha-cabecalho">
        <div>
            <h2 id="agente-resumo">Versão instalada</h2>
            <p>Gravada pelo script de atualização da VPS ao fim de cada atualização concluída.</p>
        </div>
    </div>
    <div class="folha-corpo">
        <dl class="agente-resumo">
            <div>
                <dt>Versão</dt>
                <dd>
                    @if ($versao['commit'])
                        <a href="https://github.com/astutigestaodeti-tech/astuti-escolar/commit/{{ $versao['commit'] }}" rel="noreferrer">{{ $versao['commit'] }}</a>
                    @else
                        Não identificada
                    @endif
                </dd>
            </div>
            <div>
                <dt>Instalada em</dt>
                <dd>{{ $versao['updated_at'] ? $versao['updated_at']->format('d/m/Y').' às '.$versao['updated_at']->format('H:i') : 'Sem registro' }}</dd>
            </div>
            <div>
                <dt>Última atualização registrada</dt>
                <dd>{{ $entries[0]['label'] ?? 'Nenhuma ainda' }}@isset($entries[0]) em {{ $entries[0]['time'] }}@endisset</dd>
            </div>
        </dl>
    </div>
</section>

<section class="folha" aria-labelledby="agente-historico">
    <div class="folha-cabecalho">
        <div>
            <h2 id="agente-historico">Atualizações da VPS</h2>
            <p>Mais recentes primeiro. Os registros da antiga implantação automática não aparecem mais.</p>
        </div>
    </div>
    <div class="folha-corpo">
        @forelse ($entries as $entry)
            <article class="agente-grupo agente-resultado-{{ $entry['result'] }}">
                <h3>{{ $entry['label'] }}</h3>
                <p>{{ $entry['time'] }} (Brasília)@if ($entry['version']) · versão <a href="https://github.com/astutigestaodeti-tech/astuti-escolar/commit/{{ $entry['version'] }}" rel="noreferrer">{{ substr($entry['version'], 0, 7) }}</a>@endif @if ($entry['previous'] && $entry['previous'] !== $entry['version']) (antes {{ substr($entry['previous'], 0, 7) }})@endif</p>
                @if ($entry['reason'])
                    <p><strong>Motivo:</strong> {{ $entry['reason'] }}</p>
                @endif
            </article>
        @empty
            <p>Nenhuma atualização registrada ainda. O registro começa na próxima atualização da VPS.</p>
        @endforelse
        <p>Total: {{ $total }}. Página {{ $page }} de {{ $pages }}.</p>
        <div class="agente-evento-links">
            @if ($page > 1)
                <a href="{{ route('developer.agent.index', ['municipio' => $municipality->slug, 'resultado' => $resultado, 'page' => $page - 1]) }}">Página anterior</a>
            @endif
            @if ($page < $pages)
                <a href="{{ route('developer.agent.index', ['municipio' => $municipality->slug, 'resultado' => $resultado, 'page' => $page + 1]) }}">Próxima página</a>
            @endif
        </div>
    </div>
</section>
