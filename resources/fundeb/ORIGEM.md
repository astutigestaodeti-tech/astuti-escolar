# Fontes oficiais do Fundeb e VAAR

Fase 3/03, #270 PR1, decisões F-D01 a F-D03 aprovadas no #429. Consulta em 08/12/2026. Uso interno, sem cálculo de repasse, previsão municipal, apuração de habilitação ou integração externa.

## Ponderações

A Resolução CIF nº 5/2024 (DOU 30/07/2024, seção 1, p. 50) especifica os fatores base, multiplicadores e adicionais para 2025. A Resolução CIF nº 16/2025 (DOU 30/07/2025, p. 127, art. 1º) os mantém para 2026; a Resolução CIF nº 26/2026 (DOU 27/07/2026, seção 1 extra B, p. 3, art. 1º) os mantém expressamente para 2027. Por isso os dois arquivos têm números iguais com a cadeia normativa de cada exercício, não por fallback.

O quadro FNDE de 2026 confirma a retificação de 10/12/2024: VAAT 1,27 para creche parcial conveniada e 1,16 para pré-escola parcial conveniada. O original da CIF 5 trazia 1,10 nos dois casos; não usar esses valores anteriores à retificação. Índice oficial da retificação: https://www.gov.br/fnde/pt-br/acesso-a-informacao/acoes-e-programas/financiamento/fundeb/legislacao/2024?b_start%3Aint=20 . O link do registro retificacao5 aponta para o quadro oficial que confirma os valores, não para o inteiro teor do DOU da retificação, cujo link direto não foi recuperado.

Tipos no catálogo: base (alíneas a-j), multiplicador (k-l, não é matrícula adicional) e adicional (m-n, não é multiplicador). Chaves identificam segmentos normativos, não códigos de etapa do Censo Escolar. Não combinar fatores, classificar matrículas, deduplicar vínculos ou presumir elegibilidade neste PR. Multiplicadores territoriais não incidem automaticamente nos fatores adicionais. A educação especial como segmento de escolarização não equivale ao AEE. Não há fatores finais de rede, NSE, DRec ou potencial de arrecadação tributária (CIF 27/2026 para 2027) neste catálogo de etapas/modalidades.

## Referências financeiras

2026: Portaria MEC/MF 14/2025 (29/12/2025), alterada pela 6/2026 (29/04/2026) e pela 11/2026 (28/08/2026, publicada em 31/08/2026, vigência 01/09/2026). O índice FNDE https://www.gov.br/fnde/pt-br/acesso-a-informacao/acoes-e-programas/financiamento/fundeb/2026 lista a terceira publicação como a mais recente localizada. Conferidas as páginas 1 e 2 da publicação nº 11 no DOU (valores dos arts. 2º e 3º e linha SP do Anexo I): VAAF-MIN R$ 6.030,44; VAAT-MIN R$ 10.192,38; total estimado das receitas VAAF do Fundo de SP R$ 66.023.544.611,06. O total abrange o fundo estadual (Estado e municípios), não a receita exclusiva do governo estadual, nem a receita de Monte Sereno, nem um valor de repasse. Os montantes são estimativas publicadas oficialmente, não valores definitivamente realizados.

2027: não localizada até a consulta portaria interministerial publicando os mínimos e a receita de SP para o exercício. Os três campos ficam desconhecidos (null e sem fonte de valor). Não extrapolar. O estado oficial identifica a origem da publicação, não a definitividade financeira. Valores em centavos inteiros BRL.

## VAAR

Lei 14.113/2020, art. 14, § 1º. Para 2026, CIF 15/2025 (I, IV, V) e 17/2025 (II, III e indicadores); para 2027, CIF 24/2026, alterada pela 28/2026 (texto consolidado MEC Normas), e CIF 25/2026 (II, III e indicadores, Saeb 2025). Portaria FNDE 1.068/2026 confirma a combinação normativa aplicável a 2027, mas o catálogo não copia a lista de entes habilitados. As descrições resumem as cinco condições; a evolução de indicadores é requisito adicional, não uma sexta condição nem garantia de complementação. Metodologias, exceções, prazos e prova de cumprimento permanecem externos à leitura; não avaliar pessoas, escolas ou redes a partir destes textos.

## Contrato e manutenção

Cada valor conhecido remete a chaves em fontes (ato, URL oficial, publicação, consulta e recorte). O leitor valida esquema 1, exercício exato, datas, referências, tipos, fatores positivos e representação de valores em centavos; arquivo inválido gera exceção, ausência de exercício ou etapa retorna null. Valores financeiros desconhecidos têm estado explicito, sem número e sem atribuição de fonte. O consumidor deve carregar o catálogo do mesmo exercício para resolver referências. Arquivos são independentes, revisão explícita no Git; atualizar somente com ato oficial verificado. Não buscar ou gravar em runtime. A ausência de ato localizado não prova inexistência. A validação estrutural não autentica o ato publicado nem confirma alterações posteriores.

LGPD: apenas normas públicas e valores agregados; nenhum dado individual, cadastro de pessoa, classificação de aluno, acesso ao banco ou registro de resultado VAAR. Nenhuma mudança em CensusParameter, CensusReadiness, telas ou infraestrutura.
