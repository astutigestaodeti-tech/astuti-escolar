# Certificado EJA - EJA01 (lacuna 3 do #517)

Base de referência: main `158ed88` (o diagnóstico partiu de `fa3ed62`). Decisões D01 a D14 aprovadas pelo programador-chefe em 11/12/2026. Este bloco apenas classifica a etapa, sem habilitar emissão nem alterar as regras de renovação, a interface, o banco ou o fluxo documental existente.

## Matriz normativa e censitária

Referências:

- [Lei nº 9.394/1996 (LDB)](https://www.planalto.gov.br/ccivil_03/leis/l9394compilado.htm), arts. 24, VII, 37 e 38.
- Resolução CNE/CEB nº 3, de 8/4/2025, especialmente arts. 5º e 6º, alterada pela Resolução CNE/CEB nº 6, de 17/7/2025 (portal do CNE/MEC). A Resolução CNE/CEB nº 1/2021 é referência histórica revogada. Aplicar a norma temporalmente pertinente, inclusive as disposições de transição.
- Inep, Censo Escolar: orientações da matrícula inicial e Caderno de Conceitos e Orientações da 2ª etapa (situação do aluno) 2025, que distingue resultado intermediário da conclusão da etapa. Tabela de etapas versionada em `resources/educacenso/2026/tabelas.json`.

A identificação censitária não comprova terminalidade, integralização curricular ou autorização institucional. No segundo segmento não integrado, a norma nacional prevê mínimo de 1.600 horas, observados os demais requisitos curriculares e as formas válidas de aproveitamento. O mínimo não é automaticamente a carga integralizada do estudante.

| Código | Modalidade | Segmento | Impedimento no EJA01 |
| --- | --- | --- | --- |
| 67 | EJA integrada (FIC) | Médio/3º | Ensino médio |
| 69 | EJA | Fundamental/1º | Anos iniciais |
| 70 | EJA | Fundamental/2º | Conclusão integral ainda não comprovada |
| 71 | EJA | Médio/3º | Ensino médio |
| 72 | EJA multietapas | Fundamental/1º e 2º | Depende da etapa individual; emissão multietapas fora do escopo atual |
| 73 | EJA integrada (FIC) | Fundamental, sem segmento individual definido pelo código | Fora do escopo atual; não implica vedação jurídica à certificação |
| 74 | EJA integrada (técnico) | Médio/3º | Ensino médio |

Os códigos e os níveis são fatos da tabela versionada. As restrições acima são decisões de escopo do sistema, não impedimentos legais universais. Para 72, a interpretação individual 69/70 é uma regra conservadora proposta, ainda dependente da confirmação do contrato de preenchimento do leiaute antes do EJA05. Nenhum caso habilita emissão nesta etapa.

## Contrato interno

`App\Documents\EjaCertificateStage::forEnrollment()` obtém o código por `AssessmentStage::classCode()` e lê `student_enrollments.inep_stage_code`. `classify()` recebe somente os dois códigos estruturados. Retorna `modality`, `segment` e `impediment` (todos os casos têm impedimento). `eja_integrada` distingue a oferta profissional integrada; não altera a modalidade censitária armazenada nem `AssessmentStage::group()`.

- Sem código da turma: `codigo_turma_ausente`, sem recorrer ao nome da turma ou à matrícula.
- Código não classificado como EJA: `codigo_turma_fora_da_eja` (não significa que o código seja inválido no Censo).
- Turma EJA homogênea: código individual ausente não impede identificar o segmento da turma; quando informado e divergente, `etapa_individual_incompativel`. O segmento retornado descreve a turma, não uma conclusão individual.
- Turma 72: matrícula 69 retorna primeiro segmento e `anos_iniciais`; 70 retorna segundo segmento e `multietapas_fora_do_escopo_atual`; 72 retorna `etapa_individual_ambigua`; nula retorna `etapa_individual_ausente`; qualquer outro código retorna `etapa_individual_incompativel`.
- Turma 70 coerente: `conclusao_integral_nao_comprovada`, mesmo quando houver aprovação em turma fechada. Não é uma decisão de elegibilidade documental.

O classificador não é chamado pelo controlador, pela emissão, pelas telas ou por consumidores de `RenewalStage`. O resultado não é gravado nem exposto publicamente. A classificação só usa códigos acadêmicos, sem ler informações pessoais ou sensíveis, sem novas permissões, logs ou dados reais.

## Limites e próximos blocos

EJA02 começa exclusivamente como inventário em texto: verificar se os registros existentes comprovam a terminalidade do segundo segmento sem migração. Não implementar antes de aprovação. EJA03 trata o snapshot e a apresentação; EJA04 e EJA05 dependem de aprovação técnica, da regulamentação aplicável ao sistema municipal de ensino e da liberação pelo proprietário. Não há revogação automática; futuras emissões ficam bloqueadas enquanto houver pendência. Manter `completion_certificate`, com compatibilidade de snapshots legados. Exames, Encceja e certificação profissional integrada permanecem fora do escopo.
