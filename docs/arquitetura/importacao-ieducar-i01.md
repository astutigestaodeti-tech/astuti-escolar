# I01 - Contrato de leitura do i-Educar 2.12 (#209, lacuna 5)

Decisões D01 a D14 aprovadas pelo programador-chefe por delegação do proprietário. Este PR é exclusivamente leitura estrutural, sem banco, rota, tela, comando, serviço externo ou migração. I02 depende de autorização do proprietário. O prazo de retenção será configurável e aprovado antes de dados reais; I01 não cria armazenamento nem mecanismo de retenção.

## Origem e abrangência

Referência pública fixada em [i-Educar 2.12, e0c53f5](https://github.com/portabilis/i-educar/tree/e0c53f5a305ac68396a1f259f659c66b7c579821). Consultar [alunos](https://github.com/portabilis/i-educar/blob/e0c53f5a305ac68396a1f259f659c66b7c579821/app/Models/Exporter/Student.php), [matrículas](https://github.com/portabilis/i-educar/blob/e0c53f5a305ac68396a1f259f659c66b7c579821/app/Models/Exporter/Enrollment.php), [rótulos SQL](https://github.com/portabilis/i-educar/blob/e0c53f5a305ac68396a1f259f659c66b7c579821/app/Support/Database/JoinableBuilder.php) e [serviço CSV](https://github.com/portabilis/i-educar/blob/e0c53f5a305ac68396a1f259f659c66b7c579821/app/Services/Exporter/ExportService.php). Implementação própria, sem código GPL incorporado.

Na origem, selecionar exclusivamente as colunas autorizadas, nunca "Selecionar todos". Exportar alunos e matrículas separadamente por ano/escola conforme o universo acordado. A view nativa exige aluno e matrícula ativos administrativamente e enturmação; não é prova de cobertura integral. Alunos podem trazer campos agrupados por barra vertical; matrículas podem repetir ID por alocação/situação. I01 preserva ambos sem dividir, deduplicar ou inferir. Responsáveis são colunas dos dois CSV; histórico completo não é exportação nativa verificada e fica fora de I01.

## Dicionário fechado

Os rótulos físicos em português são os do exportador consultado. A chave técnica é um alias adicional explicitamente aceito pelo Astuti. Correspondência exata, após remover espaços externos do cabeçalho; sem aproximação. Ordem livre, uma coluna por chave. Campos opcionais podem ser omitidos. Coluna ausente e célula vazia são distintas. Nenhuma equivalência cadastral ou pedagógica é executada.

### Alunos e matrículas

| Chave | Rótulo | Finalidade |
|---|---|---|
| student_id | ID Aluno | Identificador externo do aluno |
| id | ID Pessoa | Identificador da pessoa na origem |
| name | Nome | Nome cadastral |
| date_of_birth | Data de nascimento | Nascimento, sem conversão nesta etapa |
| social_name | Nome social e/ou afetivo | Requer distinção semântica posterior |
| cpf | CPF | Documento, somente leitura |
| registration_code_id | Código da Rede Estadual (RA) | RA, preserva zeros |
| inep_id | Código INEP (Aluno) | Identificador Inep |
| codigo_sistema | Código Sistema | Referência complementar |
| school_id | ID Escola | Escola de origem |
| school_inep | Código INEP | Código Inep da escola |
| school_class_id | ID Turma | Turma de origem |
| grade_id | ID Série | Série de origem |
| course_id | ID Curso | Curso de origem |
| school | Escola | Nome da escola |
| school_class | Turma | Nome da turma |
| grade | Série | Nome da série |
| course | Curso | Nome do curso |
| year | Ano | Ano letivo |
| period | Turno | Turno |
| modalidade_ensino | Modalidade de ensino cursada | Modalidade, sem equivalência automática |
| mother.id | ID da mãe | Identificador externo da pessoa |
| mother.name | Nome da mãe | Nome cadastral |
| mother.cpf | CPF da mãe | Documento |
| mother.email | E-mail da mãe | Contato |
| mother.phone | Telefones da mãe | Contato, sem divisão automática |
| father.id | ID do pai | Identificador externo da pessoa |
| father.name | Nome do pai | Nome cadastral |
| father.cpf | CPF do pai | Documento |
| father.email | E-mail do pai | Contato |
| father.phone | Telefones do pai | Contato, sem divisão automática |
| guardian.id | ID do responsável | Identificador externo da pessoa |
| guardian.name | Nome do responsável | Nome cadastral |
| guardian.cpf | CPF do responsável | Documento |
| guardian.email | E-mail do responsável | Contato |
| guardian.phone | Telefones do responsável | Contato, sem divisão automática |

### Somente matrículas

| Chave | Rótulo | Finalidade |
|---|---|---|
| registration_id | ID Matrícula | Identificador externo do vínculo |
| registration_date | Data da Matrícula | Data de ingresso candidata |
| registration_out | Data de saída da matrícula | Saída candidata, não equivale necessariamente ao encerramento |
| registration_school_out | Data de saída da Escola | Saída da escola |
| status_text | Situação da Matrícula | Situação textual, sem equivalência nesta etapa |
| school_class_stage | Etapa Educacenso | Etapa de origem |

Cabeçalho mínimo de alunos: student_id, name, date_of_birth. Cabeçalho mínimo de matrículas: registration_id, student_id, school_id, school_class_id, year, status_text. A presença da coluna não implica preenchimento obrigatório da célula; lacunas, validade de documentos, datas e conflitos serão tratados na prévia futura. A seleção inicial minimiza documentos: RG, nacionalidade, naturalidade, gênero, telefone do aluno e outros campos opcionais não estão autorizados neste contrato; ampliação somente mediante revisão. Nenhum valor é gravado.

## Leitura e recusas

- Tipo explícito alunos ou matriculas, sem adivinhar pelo nome do arquivo.
- Arquivo local, até 5 MiB brutos; até 10.000 linhas físicas após o cabeçalho, incluindo vazias; 64 colunas e 4096 bytes UTF-8 por célula. Uma linha final vazia causada pelo terminador não conta.
- UTF-8 válido (com ou sem BOM inicial) é preferido; caso contrário Windows-1252, sem bytes indefinidos. BOM UTF-8 com conteúdo inválido é erro. UTF-16, controles e BOM interno são recusados. Não se promete detectar toda codificação mista ou distinguir texto válido nas duas codificações.
- Separador vírgula ou ponto e vírgula identificado no cabeçalho sem ambiguidade. LF, CRLF, CR. Aspas duplas delimitam células, duas aspas representam uma literal; registros multilinha são recusados deliberadamente para impedir ocultação de linhas. Sem escape por barra invertida. Linhas vazias internas contam no limite, não viram registros.
- Cabeçalho vazio, desconhecido, duplicado, ambíguo, obrigatório ausente, arquivo sem registros, aspas inválidas, largura divergente ou limites excedidos recusam o arquivo todo.
- Lista fechada: qualquer coluna não autorizada é recusada, incluindo saúde, deficiência, SUS, altura/peso, renda, moradia, endereço, coordenadas, benefícios, assistência social, raça, religião, imagens, texto livre, transporte e documentos além do recorte. Erros sem valores nem cabeçalhos da origem, somente mensagens fixas e número físico da linha.
- Retorno em memória: tipo, codificação, separador, SHA-256 dos bytes originais, lista de chaves e registros com número físico e campos textuais. Zeros, aspas, valores vazios e agrupamentos são preservados; nenhum conteúdo é executado. Sanitização de fórmulas em eventual saída CSV será responsabilidade do exportador futuro, não se altera o dado na leitura.
- Sem acesso direto à Prefeitura, sem arquivo real, sem logs de valores, sem persistência. Arquivos sintéticos em tests/Fixtures/ieducar-monte-sereno. Nenhuma habilitação em produção.

## Aceite

Testes unitários novos cobrem fixtures, cabeçalhos nativos/técnicos, variações de encoding, separador, aspas, quebras, limites e recusas, sem inicializar Laravel ou banco. Pint e suíte do CI existentes, sem mudança de infraestrutura. Não avançar para I02.
