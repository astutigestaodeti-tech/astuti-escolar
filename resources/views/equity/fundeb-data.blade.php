@php
    $segmentosFundeb = [
        'creche_integral_publica' => 'Creche pública integral',
        'creche_parcial_publica' => 'Creche pública parcial',
        'pre_escola_integral_publica' => 'Pré-escola pública integral',
        'pre_escola_parcial_publica' => 'Pré-escola pública parcial',
        'fundamental_integral' => 'Ensino fundamental integral',
        'fundamental_parcial_anos_iniciais' => 'Fundamental parcial, anos iniciais',
        'fundamental_parcial_anos_finais' => 'Fundamental parcial, anos finais',
        'eja' => 'Educação de jovens e adultos',
        'educacao_especial' => 'Educação especial',
        'aee' => 'Atendimento educacional especializado (adicional)',
        'educacao_campo' => 'Educação do campo',
        'educacao_indigena' => 'Educação indígena',
        'educacao_quilombola' => 'Educação quilombola',
    ];
    $motivosFundeb = [
        'alocacao_nao_comprovada' => 'Confira a alocação da matrícula na data do Censo.',
        'sem_etapa' => 'Preencha ou confira a etapa estruturada do Censo.',
        'etapa_divergente' => 'Confira se a etapa individual é compatível com a turma.',
        'sem_jornada' => 'Informe a jornada diária da turma.',
        'dependencia_nao_comprovada' => 'Confira a dependência administrativa da escola no Censo.',
        'fora_escopo_municipal' => 'Confira a dependência e a modalidade: fora do escopo municipal desta simulação.',
        'tipo_fora_escopo' => 'Confira o tipo de turma: não integra a escolarização ou o AEE deste cálculo.',
        'segmento_sem_fator' => 'Confira a etapa e a publicação de fatores para o exercício.',
        'vinculo_ambiguo' => 'Confira matrículas de escolarização concorrentes.',
        'aee_sem_escolarizacao_comprovada' => 'Confira a matrícula de escolarização associada ao AEE.',
        'aee_multiplo' => 'Confira a existência de mais de uma matrícula AEE.',
        'ponderacao_indisponivel' => 'Confira a referência, as fontes e a classificação antes de ponderar.',
    ];
    $exibirFundeb = static function (array $celula): string {
        if ($celula['valor'] === null) {
            return match ($celula['motivo']) {
                'indisponivel', 'base_nao_comprovada' => 'Desconhecido',
                'grupo_pequeno' => 'Protegido - menos de 5',
                default => 'Protegido - oculto',
            };
        }

        return is_string($celula['valor']) ? str_replace('.', ',', $celula['valor']) : (string) $celula['valor'];
    };
@endphp
<div class="equidade-bloco-indicador">
    <p><strong>{{ $fundeb['rotulo'] }}</strong></p>
    <p>Exercício {{ $fundeb['exercicio'] }}. Referência do Censo: {{ \Illuminate\Support\Carbon::parse($fundeb['referencia'])->format('d/m/Y') }}. Cadastro dos alunos conferido em {{ \Illuminate\Support\Carbon::parse($fundeb['atributos_na_emissao'])->format('d/m/Y') }}.</p>
    <h3>Fontes oficiais do exercício</h3>
    @if ($fundeb['fontes'] === [])
        <p class="aviso-vazio">As fontes oficiais deste exercício ainda não foram cadastradas.</p>
    @else
        <ul>
            @foreach ($fundeb['fontes'] as $fonte)
                <li><a href="{{ $fonte['url'] }}" rel="noopener noreferrer" target="_blank">{{ $fonte['ato'] }}</a> - publicado em {{ \Illuminate\Support\Carbon::parse($fonte['publicado_em'])->format('d/m/Y') }}</li>
            @endforeach
        </ul>
    @endif
    <h3>Referências nacionais oficiais (não são receita municipal)</h3>
    <dl>
        <dt>VAAF-MIN nacional</dt><dd>{{ $fundeb['minimos']['vaaf_min'] ?? 'Desconhecido: ainda sem valor oficial neste catálogo' }}</dd>
        <dt>VAAT-MIN nacional</dt><dd>{{ $fundeb['minimos']['vaat_min'] ?? 'Desconhecido: ainda sem valor oficial neste catálogo' }}</dd>
    </dl>
    @if (! $fundeb['fatores_publicados'])
        <p role="status">Desconhecido: fatores do exercício não publicados no catálogo. Não representa zero.</p>
    @elseif ($fundeb['estado'] === 'desconhecido')
        <p role="status">Desconhecido: referência, classificação ou ano letivo indisponível para a simulação completa. Não representa zero.</p>
    @endif
    <h3>Matrículas ponderadas VAAF e VAAT</h3>
    <p><strong>Como ler:</strong> grupos com menos de 5 alunos aparecem como "Protegido", para não identificar ninguém. Um total também fica protegido quando daria para descobrir um grupo pequeno pela conta.</p>
    @if ($fundeb['rede'] !== null)
        @php($unidadesFundeb = [['nome_escola' => 'Rede municipal', ...$fundeb['rede']], ...$fundeb['escolas']])
        <div class="rolagem equidade-rolagem">
            <table class="equidade-tabela-projetada">
                <caption>Totais ponderados da rede e por escola</caption>
                <thead><tr><th scope="col">Unidade</th><th scope="col">VAAF</th><th scope="col">VAAT</th></tr></thead>
                <tbody>
                    @foreach ($unidadesFundeb as $unidade)
                        <tr><th scope="row">{{ $unidade['nome_escola'] }}</th><td>{{ $exibirFundeb($unidade['vaaf']) }}</td><td>{{ $exibirFundeb($unidade['vaat']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <h3>Detalhamento por segmento e pendências</h3>
        @foreach ($unidadesFundeb as $unidade)
            <h4>{{ $unidade['nome_escola'] }}</h4>
            @if ($unidade['segmentos'] !== [])
                <div class="rolagem equidade-rolagem">
                    <table class="equidade-tabela-projetada">
                        <caption>Segmentos de {{ $unidade['nome_escola'] }}</caption>
                        <thead><tr><th scope="col">Segmento</th><th scope="col">Matrículas</th><th scope="col">VAAF</th><th scope="col">VAAT</th></tr></thead>
                        <tbody>
                            @foreach ($unidade['segmentos'] as $linha)
                                <tr>
                                    <th scope="row">{{ $segmentosFundeb[$linha['segmento']] ?? 'Outro segmento do catálogo' }}@if ($linha['multiplicador']) ({{ $segmentosFundeb[$linha['multiplicador']] ?? 'Multiplicador territorial' }})@endif</th>
                                    <td>{{ $exibirFundeb($linha['matriculas']) }}</td><td>{{ $exibirFundeb($linha['vaaf']) }}</td><td>{{ $exibirFundeb($linha['vaat']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <div class="rolagem equidade-rolagem">
                <table class="equidade-tabela-projetada">
                    <caption>Pendências para correção em {{ $unidade['nome_escola'] }} (matrículas que ficaram fora da soma)</caption>
                    <thead><tr><th scope="col">Orientação</th><th scope="col">Matrículas</th></tr></thead>
                    <tbody>
                        @foreach ($motivosFundeb as $motivo => $orientacao)
                            <tr><th scope="row">{{ $orientacao }}</th><td>{{ $exibirFundeb($unidade['pendencias'][$motivo] ?? ['valor' => null, 'motivo' => 'grupo_pequeno']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    @else
        <p class="aviso-vazio">Não há matrículas cadastradas para este exercício, então não há soma.</p>
    @endif
</div>
