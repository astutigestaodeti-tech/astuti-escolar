@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'comparacao_protegida' => 'Protegido - comparação protegida',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'base_de_corte_nao_comprovada' => 'Indisponível - base do corte não comprovada',
        'base_de_comparacao_nao_comprovada' => 'Indisponível - comparação sem base',
        'base_de_cobertura_nao_comprovada' => 'Indisponível - base de cobertura não comprovada',
        'sem_registros_de_matricula_no_ano' => 'Indisponível - sem registros de matrícula no ano',
        'calendario_anual_sem_registro_explicito' => 'Indisponível - calendário do ano não registrado',
        'calendario_ate_corte_sem_registro_explicito' => 'Indisponível - calendário até a data não registrado',
        'referencia_anual_nao_comprovada' => 'Indisponível - referência anual não comprovada',
        'aplicabilidade_minimo_nao_comprovada' => 'Indisponível - meta de 200 dias não se aplica ou não foi confirmada',
        'sem_turma_com_alocacao_curricular_comprovada_no_periodo' => 'Indisponível - nenhuma turma com aulas no período',
        'escola_fora_do_escopo_ativo_do_consumidor' => 'A escola não entra nesta tela',
        'exercicio_do_consumidor_distinto_ou_indisponivel' => 'Esta tela usa outro ano',
        'divergencia_de_contagem' => 'Contagem diferente',
        'status_atual_nao_reconstitui_corte' => 'Conta a situação de hoje, não a da data de referência',
        'estoque_atual_nao_e_movimento_da_competencia' => 'Conta quem está matriculado hoje, não as entradas e saídas do mês',
        'referencia_censitaria_distinta_do_corte' => 'Usa a data do Censo Escolar',
        'ativos_e_concluidos_com_turma_atual_antes_da_protecao' => 'Inclui matrículas ativas e concluídas',
        'ano_configurado_sem_cadastro' => 'Ano do Censo sem cadastro',
        'exercicio_configurado_diverge_do_selecionado' => 'O Censo está em outro ano',
        'status_atual_e_referencia_censitaria_distintos_do_corte' => 'Usa a situação de hoje e a data do Censo',
    ];
    $valorProtegido = static function (array $celula) use ($motivos): string {
        if ($celula['motivo'] !== null || ! is_int($celula['valor'])) {
            return $motivos[$celula['motivo']] ?? 'Indisponível - base não comprovada';
        }

        return number_format($celula['valor'], 0, ',', '.');
    };
    $celula = static fn (array $unidade, string $grupo, string $campo): array => $unidade[$grupo][$campo] ?? ['valor' => null, 'motivo' => 'base_nao_comprovada'];
    $numero = static fn (array $c): ?int => ($c['motivo'] === null && is_int($c['valor'])) ? $c['valor'] : null;
    $fmtData = static fn (?string $d): string => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : 'não informado';
    $consumidores = [
        'painel_rede' => 'Painel da rede',
        'relatorio_mensal' => 'Relatório mensal da Secretaria',
        'conferencia_censo' => 'Conferência do Censo',
        'equidade_universo_bruto' => 'Painel de equidade (antes da proteção)',
    ];
    // Linhas do resumo: grupo, campo, nome claro, explicação curta e regra de situação.
    $resumo = [
        ['Matrículas', [
            ['matriculas', 'comprovadas_no_corte', 'Matrículas confirmadas na data', 'Alunos com matrícula ativa e comprovada na data de referência (i-Educ: turmas e alunos).', null],
            ['matriculas', 'candidatos_no_corte', 'Matrículas na data, antes da conferência', 'Matrículas que existiam na data, antes de conferir as datas de início e de saída.', null],
            ['matriculas', 'registros_no_ano', 'Matrículas registradas no ano', 'Todas as matrículas lançadas no ano letivo, inclusive as já encerradas.', null],
            ['matriculas', 'curriculares', 'Em turmas regulares', 'Matrículas em turmas do currículo (creche, pré-escola e ensino fundamental).', null],
            ['matriculas', 'adicionais', 'Em atividades complementares', 'Matrículas extras, como reforço, AEE ou tempo integral, contadas à parte.', null],
            ['matriculas', 'indeterminadas', 'Sem tipo definido', 'Matrículas em que falta dizer se são regulares ou complementares.', 'zero'],
        ]],
        ['Calendário escolar', [
            ['calendario', 'dias_planejados_ano', 'Dias letivos planejados no ano', 'Soma dos dias letivos das escolas (i-Educ: dias letivos).', null],
            ['calendario', 'dias_planejados_ate_corte', 'Dias letivos até a data', 'Dias letivos previstos do início do ano até a data de referência.', null],
            ['calendario', 'dias_abaixo_referencia', 'Dias que faltam para os 200', 'Quanto falta para cada escola chegar a 200 dias letivos, somado na rede.', 'zero'],
        ]],
        ['Chamadas (frequência)', [
            ['cobertura', 'turmas_com_alocacao_no_periodo', 'Turmas com aulas no período', 'Turmas que tinham aula até a data de referência.', null],
            ['cobertura', 'turmas_dia_esperadas', 'Chamadas esperadas', 'Cada turma em cada dia letivo conta como uma chamada esperada.', null],
            ['cobertura', 'turmas_dia_com_chamada', 'Chamadas feitas', 'Chamadas lançadas pelos professores.', null],
            ['cobertura', 'turmas_dia_sem_chamada', 'Chamadas em falta', 'Dias de aula sem chamada lançada. Cobre turmas, não a presença de cada aluno.', 'zero'],
            ['cobertura', 'sessoes_sem_marca', 'Chamadas incompletas', 'Chamadas abertas em que algum aluno ficou sem presença ou falta marcada.', 'zero'],
            ['cobertura', 'turmas_sem_calendario_explicito', 'Turmas sem calendário', 'Turmas cuja escola não tem calendário registrado no período.', 'zero'],
        ]],
    ];
    $situacao = static function (array $c, ?string $regra) use ($numero): array {
        if ($c['motivo'] !== null) {
            return str_starts_with((string) $c['motivo'], 'grupo_pequeno') || str_contains((string) $c['motivo'], 'supressao') || str_contains((string) $c['motivo'], 'protegida')
                ? ['Protegido', 'neutro'] : ['Sem dados suficientes', 'neutro'];
        }
        if ($regra === 'zero') {
            return $numero($c) === 0 ? ['Em dia', 'ok'] : ['Pede atenção', 'atencao'];
        }

        return ['Informado', 'ok'];
    };
@endphp
<div class="equidade-dados-projetados tce-relatorio">
    <p class="tce-introducao">Este relatório reúne, a partir dos registros do sistema, os números que a Secretaria usa para preencher o questionário i-Educ do IEG-M do Tribunal de Contas do Estado de São Paulo (TCE-SP), nas partes de matrículas, dias letivos e frequência. Ele serve para conferência interna: não é enviado ao Tribunal e não substitui a resposta oficial.</p>
    @if (! $indicadores['disponivel'])
        <p class="tce-aviso" role="status">Não há dados para a data de referência escolhida ({{ $fmtData($consulta['corte']) }}). Ela fica fora do ano letivo {{ $consulta['ano'] }} ou ainda não chegou. Escolha uma data entre {{ $fmtData($consulta['inicio_ano'] ?? null) }} e {{ $fmtData($consulta['fim_ano'] ?? null) }}.</p>
    @elseif ($indicadores['escolas'] === [])
        <p class="tce-aviso" role="status">Nenhuma escola ativa para consultar.</p>
    @else
        @php
            $rede = $indicadores['rede'];
        @endphp
        <h2 class="tce-titulo-secao">Resumo da rede municipal</h2>
        <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="Resumo da rede municipal">
            <table class="equidade-tabela-projetada tce-tabela-resumo">
                <caption class="sr-only">Indicadores da rede municipal na data de referência</caption>
                <thead><tr><th scope="col">Indicador</th><th scope="col" class="numero">Valor</th><th scope="col">Situação</th><th scope="col">O que significa</th></tr></thead>
                @foreach ($resumo as [$tituloGrupo, $linhas])
                    <tbody>
                        <tr class="tce-grupo"><th scope="rowgroup" colspan="4">{{ $tituloGrupo }}</th></tr>
                        @foreach ($linhas as [$grupo, $campo, $rotulo, $explicacao, $regra])
                            @php
                                $c = $celula($rede, $grupo, $campo);
                                [$textoSituacao, $tom] = $situacao($c, $regra);
                            @endphp
                            <tr><th scope="row">{{ $rotulo }}</th><td class="numero">{{ $valorProtegido($c) }}</td><td><span class="tce-situacao tce-{{ $tom }}">{{ $textoSituacao }}</span></td><td>{{ $explicacao }}</td></tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>

        <h2 class="tce-titulo-secao">Por escola</h2>
        <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="Indicadores por escola">
            <table class="equidade-tabela-projetada tce-tabela-escolas">
                <caption class="sr-only">Indicadores por escola na data de referência</caption>
                <thead><tr><th scope="col">Escola</th><th scope="col" class="numero">Matrículas na data</th><th scope="col" class="numero">Matrículas confirmadas</th><th scope="col" class="numero">Dias letivos no ano</th><th scope="col" class="numero">Faltam para 200 dias</th><th scope="col" class="numero">Chamadas esperadas</th><th scope="col" class="numero">Chamadas em falta</th></tr></thead>
                <tbody>
                    @foreach ($indicadores['escolas'] as $unidade)
                        <tr>
                            <th scope="row">{{ $unidade['nome_escola'] }}</th>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'matriculas', 'candidatos_no_corte')) }}</td>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'matriculas', 'comprovadas_no_corte')) }}</td>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'calendario', 'dias_planejados_ano')) }}</td>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'calendario', 'dias_abaixo_referencia')) }}</td>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'cobertura', 'turmas_dia_esperadas')) }}</td>
                            <td class="numero">{{ $valorProtegido($celula($unidade, 'cobertura', 'turmas_dia_sem_chamada')) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <section class="tce-notas" aria-labelledby="tce-notas-titulo">
            <h2 id="tce-notas-titulo" class="tce-titulo-secao">Notas sobre os números</h2>
            <p>A data de referência é o dia em que as matrículas foram contadas: {{ $fmtData($consulta['corte']) }}, no ano letivo {{ $consulta['ano'] }}. Entram só as escolas ativas da rede municipal.</p>
            <p>"Protegido" aparece quando o grupo tem poucos alunos, ou quando o número permitiria descobrir outro número protegido. É uma proteção de dados pessoais (LGPD). "Sem dados suficientes" quer dizer que o sistema ainda não tem o registro necessário. Nenhum dos dois significa zero.</p>
            <p>A meta de 200 dias letivos por escola é a da LDB (art. 24, I). Na linha da rede, os dias são somados escola por escola. A contagem de chamadas mostra se o professor lançou a chamada da turma; ela não prova a presença de cada aluno nem o cumprimento da carga horária.</p>
            <p>Outras telas do sistema contam as matrículas de jeitos diferentes. A tabela abaixo mostra quanto cada uma conta hoje e a diferença em relação às matrículas confirmadas na data de referência.</p>
            <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="Comparação com outras telas">
                <table class="equidade-tabela-projetada tce-tabela-notas">
                    <thead><tr><th scope="col">Tela do sistema</th><th scope="col" class="numero">Contagem hoje</th><th scope="col" class="numero">Diferença</th><th scope="col">Observação</th></tr></thead>
                    <tbody>
                        @foreach ($consumidores as $chave => $nome)
                            @php $consumidor = $rede['consumidores'][$chave] ?? null; @endphp
                            @if ($consumidor)
                                <tr><th scope="row">{{ $nome }}</th><td class="numero">{{ $valorProtegido($consumidor['contagem_na_emissao']) }}</td><td class="numero">{{ $valorProtegido($consumidor['diferenca_para_corte']) }}</td><td>{{ $motivos[$consumidor['motivo']] ?? 'Comparação indisponível' }}</td></tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p>Emitido com os cadastros de {{ $fmtData($indicadores['atributos_na_emissao'] ?? null) }}. O questionário do IEG-M muda a cada ano; confira os quesitos do exercício no site do TCE-SP antes de preencher.</p>
        </section>
    @endif
</div>
