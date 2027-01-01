<?php

/*
 * Lista de espera da educação infantil: critérios de prioridade e base legal, num lugar só,
 * para conferência do proprietário (Jefferson, advogado) antes de irem para a tela.
 * Conferido nas fontes oficiais em 01/01/2027 (planalto.gov.br). Detalhes e pendências em
 * docs/lista-espera/base-legal.md.
 *
 * - 'rotulo': texto mostrado no cadastro e na lista interna.
 * - 'base_legal': norma citada na tela, na lista interna e na legenda da publicação.
 * - 'sigiloso': quando true, o critério nunca aparece na lista publicada nem em relatório de
 *   grupo pequeno, e a justificativa fica só com os perfis autorizados.
 *
 * Os critérios são definidos por cada município (Lei 14.851/2024, art. 3º, § 3º). Uma
 * instalação pode ajustar esta lista sem mudar o código.
 */
return [
    'base_geral' => [
        'publicacao' => 'LDB (Lei 9.394/1996), art. 5º, § 1º, IV, incluído pela Lei 14.685/2023: divulgar a lista de espera com a ordem de colocação e os critérios.',
        'lista_por_unidade' => 'Lei 14.851/2024, art. 3º, § 2º: listas de espera por ordem de inscrição, preferencialmente por unidade escolar, com divulgação dos critérios e acesso público aos nomes dos responsáveis legais.',
        'criterios_municipais' => 'Lei 14.851/2024, art. 3º, § 3º: critérios de prioridade definidos pelo ente, considerando a situação socioeconômica e a monoparentalidade.',
        'dados_anonimizados' => 'LDB, art. 5º, §§ 7º e 8º, incluídos pela Lei 15.017/2024: transparência e dados anonimizados sempre que possível.',
    ],

    'criterios' => [
        'sibling' => [
            'rotulo' => 'Irmão matriculado na escola',
            'base_legal' => 'Critério municipal (Lei 14.851/2024, art. 3º, § 3º).',
            'sigiloso' => false,
        ],
        'disability' => [
            'rotulo' => 'Criança com deficiência',
            'base_legal' => 'Lei 13.146/2015 (Estatuto da Pessoa com Deficiência), arts. 27 e 28, I e II, como critério municipal (Lei 14.851/2024, art. 3º, § 3º).',
            'sigiloso' => false,
        ],
        'protective' => [
            'rotulo' => 'Medida protetiva ou Conselho Tutelar',
            'base_legal' => 'Critério municipal (Lei 14.851/2024, art. 3º, § 3º).',
            'sigiloso' => true,
        ],
        'vulnerability' => [
            'rotulo' => 'Responsável em situação de vulnerabilidade',
            'base_legal' => 'Critério municipal (Lei 14.851/2024, art. 3º, § 3º).',
            'sigiloso' => false,
        ],
        'cadunico' => [
            'rotulo' => 'Família no CadÚnico ou beneficiária de transferência de renda',
            'base_legal' => 'Lei 14.851/2024, art. 3º, §§ 3º (situação socioeconômica) e 4º (beneficiários de transferência de renda).',
            'sigiloso' => false,
        ],
        'monoparental' => [
            'rotulo' => 'Família monoparental',
            'base_legal' => 'Lei 14.851/2024, art. 3º, § 3º (monoparentalidade).',
            'sigiloso' => false,
        ],
        'domestic_violence' => [
            'rotulo' => 'Mãe em situação de violência doméstica e familiar',
            'base_legal' => 'Lei 11.340/2006 (Maria da Penha), art. 9º, § 7º (prioridade na escola mais próxima do domicílio) e § 8º (sigilo), incluídos pela Lei 13.882/2019.',
            'sigiloso' => true,
        ],
    ],
];
