# Cadastro social do Bolsa Família - BOLSA02

## Finalidade

Apoiar o acompanhamento escolar das condicionalidades de educação,
sem realizar integração automática com sistemas federais ou
transferência automática de informações à Assistência Social.

O cadastro é opcional e não constitui requisito de matrícula,
frequência, avaliação, transferência ou emissão de documentos.

## Dados

A tabela student_social_benefits mantém um registro por estudante.

- NIS opcional, com 11 dígitos e verificação matemática.
- Indicador de beneficiário: sim, não ou não informado.
- Identificador de quem realizou a última atualização.
- Data e hora da atualização.
- Revisão para prevenção de sobrescrita concorrente.

A condição de beneficiário representa a última informação registrada.
Não constitui comprovação federal nem histórico da concessão do benefício.

## Criptografia

O NIS utiliza o cast encrypted do Laravel.

O valor persistido não permite busca por igualdade nem índice de
unicidade baseado no identificador original.

Não há HMAC nesta entrega, pois não existe necessidade autorizada
de busca ou deduplicação pelo NIS.

Se uma futura operação exigir pesquisa exata, deverá ser avaliado
um HMAC-SHA-256 com chave dedicada, distinta da APP_KEY,
com procedimento próprio de gestão e rotação.

Não utilizar SHA-256 simples para indexar identificadores de baixa
entropia.

A chave da aplicação precisa permanecer protegida, fora do Git,
com procedimento seguro de backup e recuperação.

## Autorização

- Direção escolar: estudantes ativos da própria escola.
- Secretaria escolar: estudantes ativos da própria escola.
- Gestão municipal: somente mediante designação administrativa.
- Professor: proibido.
- Coordenação pedagógica sem função autorizada: proibido.
- Assistência Social e CRAS: nenhum novo acesso ao sistema.

A designação municipal é vinculada a uma membership ativa da função
municipal_manager, pertencente ao próprio município.

A tabela social_benefit_operator_assignments é somente leitura
para o papel PostgreSQL da aplicação.

Nesta entrega, não há interface de concessão de designações.
A autoridade administrativa deverá manter registro formal da
designação e da eventual revogação, conferindo a identidade
e o vínculo funcional na base platform.

A existência de uma linha de designação não concede acesso
se a membership correspondente estiver inativa ou não pertencer
ao usuário e ao município.

Toda leitura nominal da ficha social e toda alteração exigem
segundo fator recente real, sem bypass.

## Exibição

A ficha geral do estudante apresenta apenas um link protegido.
Não recebe o NIS nem o indicador de beneficiário.

A ficha social apresenta inicialmente o NIS mascarado.
A visualização integral exige ação explícita e auditoria própria.

O formulário nunca recebe o NIS anteriormente cadastrado
como valor inicial de um campo de edição.

O NIS não pode ser preservado na sessão como old_input,
pending_input ou conteúdo para retomada após segundo fator.

## Relatório do Sistema Presença

O filtro de beneficiários é opcional e está condicionado à
autorização de cadastro social e segundo fator recente real.

O relatório original permanece disponível para os perfis
anteriormente autorizados.

A seleção considera a condição de beneficiário atualmente
registrada, não a condição no exercício ou período histórico.

Na visão escolar, o filtro utiliza apenas fichas sociais de
estudantes com vínculo ativo na própria unidade.

O NIS aparece exclusivamente mascarado, inclusive na impressão.

A impressão conserva A4 retrato e margens de 20 mm no topo,
direita e base, e 30 mm à esquerda.

## Auditoria

Eventos:

- social_benefit.viewed
- social_benefit.nis_revealed
- social_benefit.created
- social_benefit.updated

A auditoria contém autoria, data, escola, identidade interna do
estudante, revisão e indicadores da operação.

Não registra NIS integral, NIS mascarado, conteúdo criptografado
nem o valor do indicador de beneficiário.

Consultas filtradas ao relatório registram também a finalidade
somente_beneficiarios no evento de auditoria existente.

## Unificação

O cadastro social integra o inventário explícito de dependências.

Uma ficha social existente no cadastro de origem bloqueia
a unificação, inclusive quando os campos sociais foram limpos.

A ficha do cadastro mantido permanece intacta quando o cadastro
de origem não possui ficha social.

Nenhuma operação de unificação lê, compara, transfere ou
descriptografa o NIS.

## Limites

Não há API, sincronização, exportador de arquivos, consulta
federal, identificação automática de beneficiários,
importação em lote ou integração externa.

A criptografia protege o identificador em repouso.
Não substitui controle de acesso, proteção das chaves,
segurança do servidor e tratamento institucional dos documentos.

A proteção das informações também exige política de retenção,
controle dos exemplares impressos e revisão periódica das
designações municipais.
