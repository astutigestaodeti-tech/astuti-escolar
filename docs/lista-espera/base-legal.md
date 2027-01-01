# Lista de espera da educação infantil - base legal

Conferido nas fontes oficiais em 01/01/2027. As citações usadas nas telas ficam em `config/lista-espera.php`, para conferência do proprietário antes de valerem.

| Exigência | Norma | Situação no sistema |
|---|---|---|
| Divulgar a lista de espera com a ordem de colocação e os critérios | LDB, art. 5º, § 1º, IV (Lei 14.685/2023) | Parte 1: relatório A4 "Lista para publicação" |
| Lista por ordem de inscrição, preferencialmente por unidade, com critérios divulgados e acesso público ao nome do responsável legal | Lei 14.851/2024, art. 3º, § 2º | Parte 1: publicação por escola e etapa, só com posição, protocolo, responsável e data (LGPD) |
| Critérios definidos pelo município, considerando situação socioeconômica e monoparentalidade | Lei 14.851/2024, art. 3º, § 3º | Parte 1: critérios em configuração, com CadÚnico e monoparentalidade |
| Acompanhamento de beneficiários de transferência de renda | Lei 14.851/2024, art. 3º, § 4º | Parte 1: critério CadÚnico; relatório na parte 3 |
| Prioridade e sigilo para dependentes de mulher em situação de violência doméstica | Lei 11.340/2006, art. 9º, §§ 7º e 8º (Lei 13.882/2019) | Parte 1: critério sigiloso, nunca publicado |
| Levantamento anual da demanda de 0 a 3 anos e busca ativa, com divulgação | Lei 14.851/2024, arts. 2º e 3º; LDB, art. 5º, § 1º, I | Parte 3 |
| Pré-escola obrigatória (4 e 5 anos) e vaga na escola mais próxima da residência | LDB, art. 4º, I e X; STF, Tema 548 (RE 1.008.166, 22/09/2022) | Parte 2: alerta e distância |
| Dados e microdados anonimizados; transparência | LDB, art. 5º, §§ 7º e 8º (Lei 15.017/2024) | Relatórios agregados sem nomes |
| Oferta em zona urbana e rural | LDB, art. 11, V (Lei 15.369/2026) | Parte 3: demanda por zona |
| Criança com deficiência | Lei 13.146/2015, arts. 27 e 28, I e II | Critério municipal; o Estatuto não cria prioridade de vaga expressa, só acesso e inclusão |

**Santa Isabel/SP:** não foi encontrada lei nem decreto municipal com critérios para a fila. O Decreto 6.834/2023 trata só do regimento escolar. Se a Secretaria tiver resolução própria, ela entra nos rótulos de `config/lista-espera.php`.

## Partes

1. Critérios em configuração com base legal, novos critérios (CadÚnico, monoparentalidade, violência doméstica sigilosa), lista para publicação e fila interna em A4 com filtros de critério e tempo de espera.
2. Convocação com prazo, desistência com motivo, histórico de cada passo, alerta de pré-escola e distância até a escola.
3. Relatórios de demanda (idade, bairro, zona), tempo de espera, convocações, atendidos e desistências, e levantamento anual de 0 a 3 anos.
