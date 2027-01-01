# Primeira Infância dentro do Astuti Gestão Escolar

**Decisão do proprietário em 01/01/2027:** o Astuti Primeira Infância (PI) **não será vendido sozinho**. Ele passa a ser **um módulo do Astuti Gestão Escolar**, num sistema só, ligado por Prefeitura e cobrado à parte.

A migração do código vem **depois do núcleo do plano de prontidão para licitação** (padrão das telas, segurança por perfil, diário, notas e boletins, relatórios A4, implantação, Educacenso). Antes disso, só se adianta o que for barato e servir aos dois, como o padrão visual comum.

## Como fica

| Tema | Decisão |
|---|---|
| Sistema | Um só: o código do PI entra no repositório do Escolar como módulo. O repositório do PI fica como referência até a migração terminar e depois é arquivado. |
| Instalação | Cada Prefeitura continua com a sua VPS e um único endereço. O módulo usa o mesmo banco da Prefeitura (as mesmas regras de isolamento por município do Escolar), com tabelas próprias do módulo. |
| Ligar e cobrar | O módulo fica **desligado por padrão** e é ligado por Prefeitura, numa configuração do Console técnico registrada na auditoria. Desligado, não aparece no menu, nas buscas nem nos relatórios, e as rotas respondem 404. Na proposta comercial, é um item à parte. |
| Entrada e usuários | Login único do Escolar, com o mesmo segundo fator. Os perfis do PI (Educação, Assistência Social, Saúde, Comitê, unidade) viram perfis e permissões do Escolar, concedidos pelo mesmo cadastro de usuários. |
| Dono de cada dado | **Escolar:** aluno, matrícula, turma, vida escolar e lista de espera. **Módulo PI:** criança de 0 a 5 anos fora da escola, família, CadÚnico, encaminhamentos e acompanhamento intersetorial. Cada dado tem um dono só; o outro lado consulta, não copia. |
| Ligação entre os dois | Dentro do mesmo sistema, sem arquivo: o módulo consulta a matrícula direto (substitui a conferência por planilha), e a demanda por vaga vira **pedido** na lista de espera, nunca matrícula automática. A criança que entra na escola passa a apontar para o aluno, sem cadastro em dobro. Tudo auditado e com minimização de dados (LGPD). |
| Padrão visual | Já é um só: fonte, paleta azul-petróleo e dourado, cabeçalho com menu em cascata e LEDs, listas e impressos A4 no padrão. O LED dourado marca as telas do módulo ainda em preparação. |

## Plano da migração (depois do núcleo)

1. Inventário do PI: telas, tabelas, permissões, relatórios, Atlas e mapa local, importações e testes; marcar o que já existe no Escolar para não duplicar.
2. Esqueleto do módulo no Escolar: chave de ativação por Prefeitura, grupo de menu, perfis e permissões, testes de isolamento e de módulo desligado.
3. Migrações das tabelas do PI no banco da Prefeitura, sem alterar tabelas do Escolar; comando de importação dos dados de uma instalação do PI, com conferência e sem apagar a origem.
4. Telas e relatórios em lotes, na ordem de uso (cadastro da criança e família, encaminhamentos, acompanhamento, indicadores e PMPI, Atlas), cada lote com os testes do PI trazidos junto.
5. Ligação com matrícula e lista de espera.
6. Troca do módulo antigo: o PI01 e o PI02 que já estão no Escolar saem do menu e do código quando o novo módulo cobrir o que eles fazem; os dados de demonstração continuam fictícios.

Nenhum dado real é migrado sem autorização específica do proprietário e da Prefeitura.
