# Navegação por tarefa (#208)

Primeira entrega para homologação do proprietário, conforme comentário 7567641771 de 09/12/2026. Sem migração, rota nova, alteração de Gate, política, middleware ou autorização.

## Matriz e contexto

A matriz executável é App\Navigation\CatalogoNavegacao::ITENS: grupo, rota nomeada, título, contexto (rede/escola/ambos), condição de acesso, sinônimos, contador opcional e indicação de busca exclusiva. EXCECOES lista individualmente as telas que dependem de um registro selecionado, as impressões e as respostas auxiliares, com o item pai. Teste percorre as rotas reais do Laravel, e não uma cópia de routes/web.php.

- Menu lateral e busca rápida recebem a mesma projeção autorizada no servidor. O escopo vem exclusivamente da rota {escola}, do contexto municipal ativo e das permissões vigentes. A seleção inexistente ou não autorizada não é adivinhada.
- Sem escola, a busca pode encaminhar para o seletor existente de escolas ou de unidades da cozinha; não inclui ID de pessoa, turma ou matrícula e não persiste intenção/seleção. PEI e estudo de caso encaminham à lista de alunos autorizada. As ações que exigem aluno/turma/ano continuam nos detalhes existentes.
- Condições específicas mantidas: episódios exigem a comunicação escolar (direção/secretaria vinculada, não mero gestor municipal), execução quantitativa local exige direção própria ou cozinha, confirmação técnica exige autoridade RT/QT vigente, catálogo exige RT, coordenação só nas rotas pedagógicas admitidas, equipe só área própria. A busca não substitui a autorização da rota nem dispensa 2FA.
- Contexto escolar: grupos Visão e pendências, Alunos e matrículas, Turmas e diário, Acompanhamento, Serviços, Censo da escola, Indicadores e Conta. Contexto de rede: Início, Escolas, Secretaria da rede, Pedagógico, Programas e obrigações e Conta; console técnico existente quando autorizado. Perfis restritos mantêm menu curto e funções autorizadas acessíveis na busca. Trilha específica das telas prevalece, fallback usa o item pai do catálogo.
- Busca com Ctrl+K e / (não interceptar / em campo editável), filtro sem acentos, diálogo nativo, setas, Enter, Escape, retorno de foco, resultado vazio anunciado, sem requisição de busca e sem JavaScript inline. Menu recolhível em tela pequena, com aria-expanded; detalhes nativos para grupos. Impressão não leva navegação. Mantém recuos e @page existentes.

- Grupos com um único item autorizado viram acesso direto. No contexto escolar, o nome da unidade é o título do menu e o seletor autorizado aparece no topo como Trocar de escola (lista geral ou lista própria da cozinha). O seletor continua na busca; não é duplicado nos grupos.
- A busca preserva o filtro sem acentos e mostra os sinônimos originais que explicam a correspondência não coberta pelo título. O texto da explicação vem exclusivamente do catálogo estático.

## Contadores

Somente após 2FA recente real e autorização do item: prazos vencidos de cabeças abertas de episódios; ofertas AEE vigentes do dia sem sessão; orientações pendentes com os mesmos predicados da fila técnica e a restrição de autoridade RT/QT; ofertas centrais vigentes do dia sem fato de execução. Uma consulta de agregação por indicador, sem hidratar pessoas. Escopo escolar local ou rede autorizada; RT/QT usa as escolas e categorias da autoridade vigente. Porções e alunos não são inferidos. A oferta central sem execução não comprova demanda na escola. Sem 2FA recente, não mostrar contador (não substituir por zero). O grupo fechado exibe a soma dos contadores dos seus itens já autorizados, com rótulo acessível; ao abrir, permanecem os valores individuais. Nenhuma consulta adicional é feita para essa soma. Nenhuma ampliação de acesso nominal.

## Validação

NavegacaoPorTarefaTest testa cobertura de rotas, perfis e escopos, busca, contadores e ausência de registros pessoais no catálogo. AllSchoolPagesOpenTest inclui amostras rede/escola/professor/cozinha. Após o dump, rodar checar-margens.py e testar-navegacao.py com os HTML reais em 1440/390. Homologar com dados fictícios; não replicar o padrão nem implantar antes da revisão do programador-chefe e do aceite do proprietário.
