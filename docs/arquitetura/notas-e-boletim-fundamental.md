# Notas por período e boletim do Ensino Fundamental

Implementação inicial da issue #97, atualizada após a decisão de escopo do #260. Resultado final e histórico escolar são fluxos existentes e separados; conceitos curriculares, recuperação e parecer publicável serão tratados nas próximas etapas da Fase 2/05.

## Modelo de avaliação

A migration municipal `2026_11_23_000034_create_grading_periods_and_grades.php` cria:

- `academic_periods`: período avaliativo do ano letivo, inicialmente quatro bimestres proporcionais ao calendário cadastrado, com início e fim. Novos anos letivos também recebem os quatro bimestres automaticamente por trigger municipal. A gestão pode configurar três trimestres ou ajustar datas sem sobreposição, respeitando as datas do ano.
- `curricular_components`: lista única da rede com os sete componentes iniciais obrigatórios e Língua Inglesa opcional. A gestão municipal pode acrescentar ou ativar/desativar componentes; desativar não remove notas antigas.
- `grade_entries`: nota decimal de 0,0 a 10,0 com uma casa, faltas opcionais, matrícula escolar de origem, turma, período e componente. Unicidade por matrícula, período e componente. Não há cadastro duplicado de criança.

A lista da turma só mostra matrículas ativas da unidade e o Ensino Fundamental. A gravação é transacional, validada para a turma, período e componente selecionados; valores idênticos não disparam atualização nem auditoria. Vírgula e ponto são normalizados. Um período fechado só aceita alteração pela direção ou coordenação, via rota de correção com segundo fator recente e motivo. Professor e secretaria não corrigem períodos fechados; somente a gestão municipal reabre o ano da turma.

## Segurança e LGPD

Notas e boletim exigem a guarda nominal comum de LessonAccess/GradeAccess. Podem consultar gestão municipal, direção, coordenação e secretaria escolar com escopo na unidade, e professor com vínculo ativo `teacher` na escola e servidor ativo com e-mail institucional correspondente e atribuição vigente à turma. A perda da atribuição vale na sessão aberta, inclusive pela URL; os atalhos na turma, diário e ficha seguem a mesma regra. A política do conselho de classe não muda. A coordenação isolada tem acesso específico às rotas de notas e boletim, sem extensão do acesso geral à escola ou à ficha.

A escrita permanece com direção/coordenação e professor atribuído; a secretaria só lança notas em período aberto quando a opção anual do #342 estiver ligada. Gestão municipal consulta, configura períodos e reabre o ano. O boletim usa a matrícula ativa elegível mais recente na escola, verifica a turma escolhida antes de construir o relatório e não busca uma matrícula antiga para contornar a autorização. O professor atribuído vê o boletim completo do aluno. O relatório não usa nomes de outras unidades. Tabelas de notas e frequência são carregadas do banco municipal isolado, sem endpoints públicos, e páginas contêm `Cache-Control: private, no-store`.

Eventos de criação ou alteração de nota, fechamento de período e configuração de componentes/períodos registram autoria e o valor anterior/novo no `AuditTrail`. Somente as novas entidades recebem campos auditáveis próprios. O mascaramento global não foi modificado; motivos de exclusões de alunos e servidores permanecem como antes.

## Boletim

A média anual exibida é aritmética simples das notas já lançadas em cada componente. Períodos vazios não contam como zero nem entram no divisor. O limite de referência visual vem de `ASTUTI_MEDIA_MINIMA` (padrão 6,0) e **não** gera aprovação ou reprovação final.

A frequência anual é obtida das marcações reais de chamada na escola e no ano letivo. Presenças contam no numerador, enquanto presenças, faltas e faltas justificadas contam no denominador, seguindo o critério já usado no relatório mensal. Sem chamadas o boletim mostra "não há chamadas". O documento evidencia quais períodos estão abertos e tem CSS A4 com JavaScript externo para impressão.

## Revisão

Os testes usam somente dados fictícios e cobrem permissão escolar, vínculo do professor por e-mail, abertura e fechamento de períodos, correção recente, notas em lote, auditoria, média, frequência e impedimento de notas na Educação Infantil. `AllSchoolPagesOpenTest` inclui lançamento, boletim, componentes e configuração de períodos para inspeção de margens em 1440 e 390 px.

Antes de mesclar: executar Pint, testes PHP e inspeção geométrica de margens. Não migrar nem testar em bancos reais de Prefeitura ou do notebook.

## Política por ano e grupo de etapa (Fase 2/05 PR2A)

O código do Censo da turma identifica o grupo; em multi (22, 23, 56) ou ausência do código da turma, usa-se o código individual, nunca nome, idade ou descrição para selecionar política. Sem grupo identificável, permanece o cálculo compatível, sem aplicar configuração de outro grupo. Os códigos constam na tabela versionada do Educacenso. A porta de entrada das rotas legadas do fundamental permanece para não excluir turmas ainda sem Censo preenchido; EJA e multi identificados por código também podem consultar notas.

`assessment_policies` guarda versões imutáveis por ano e grupo. Antes de configurar, o padrão é implícito, inclusive o arredondamento parcial legado e os limites de ambiente. Ao fechar período, os grupos ainda sem registro recebem snapshot compatível, com autoria e auditoria. O primeiro fechamento congela a política; qualquer mudança exige nova versão, motivo, segundo fator real recente e confirmação de recálculo. Notas existentes não são convertidas de escala, precisão ou forma. Turma encerrada precisa ser reaberta antes de mudar sua política. O recálculo usa os registros originais, não altera decisão confirmada: ela fica a revisar individualmente antes de fechar. Não há persistência de médias; consultas usam a versão vigente. Grupos com código faltante continuam compatíveis, e devem ter o código conferido pela rede.

A política explícita usa média aritmética ou ponderada (pesos positivos por período), ausência fora do divisor e zero incluído; só a média anual com períodos fechados recebe arredondamento. Sem arredondamento, a precisão de cálculo é mantida, com representação de até seis casas na consulta. A precisão das notas (0 a 2 casas) e escala 10 ou 100 são validadas por matrícula. O banco foi ampliado de numeric(3,1) para numeric(5,2) sem perda e a guarda SQL aplica escala e precisão vigentes. O rollback recusa conversão destrutiva. A opção #342 não foi ampliada para recuperação/parecer. Conceitos (lista ordenada) e parecer, bem como instrumentos, são configuração nesta entrega, sem persistência de lançamentos próprios nem equivalência numérica. PR2B/PR3 continuam necessários.

## Instrumentos e recuperação (PR2B)

A política versionada habilita instrumentos, recuperação paralela e final separadamente. Cada instrumento pertence a uma turma, grupo Inep, componente e período, tem nome, data e peso positivo. Com ao menos uma nota de instrumento, usa-se a média ponderada dos instrumentos efetivamente lançados; sem nenhuma, mantém-se a consolidada, sem sobrescrevê-la. Nulo não é zero. A recuperação compara a nota de origem (consolidada ou média dos instrumentos no período; média anual após recuperação paralela no caso final) com a tentativa vigente, aplicando maior ou média das duas. Sem original, a recuperação não cria nota. A última revisão por instrumento/tipo é vigente, inclusive nulo para retirada, e todas as tentativas permanecem imutáveis. A regra de múltiplas tentativas é explícita e deve ser confirmada pela chefia. Final é lançada no último período e só compõe média anual quando todos estão fechados; arredonda-se depois de substituir. Correções de pesos/datas são auditadas; não há exclusão de instrumento nesta entrega.

A tela parte da matrícula selecionada em Notas da turma. Professor com atribuição vigente e na data, direção e coordenação podem gravar; secretaria e gestão apenas consultam complementares, mesmo com a opção #342. A escrita reavalia escopo, etapa, versão da política, data, fechamento e segundo fator sob locks; período fechado requer direção/coordenação, motivo e 2FA real recente; turma fechada requer reabertura. A migração 000068 preserva dados e cria vínculos e guardas de escopo, versão e precisão. Mudança complementar sinaliza resultado confirmado a revisar por hash das entradas, sem alterar decisão humana. Não há cálculo dependente do usuário autenticado. Sem política habilitada, mantém-se a nota consolidada. Conceitos, pareceres e transferência não são implementados aqui.

## Parecer e transferência no ano (PR3)

Parecer descritivo por matrícula e período (até 4.000 caracteres), versão imutável com autoria do docente atribuído e revisão opcional da coordenação sem reescrever o texto. Uma nova versão exige nova revisão. Somente formas parecer e numérica com parecer aparecem no boletim. Educação infantil identificada por código Inep ganha boletim descritivo, sem abrir a rota de notas numéricas nem alterar sugestão de continuidade. Secretaria consulta/imprime, sem autoria. O conselho reservado permanece separado. Período fechado veda nova autoria; revisão exige motivo e segundo fator real recente; ano fechado veda alterações.

Transferência interna cria ligação explícita origem/destino no mesmo ano, na transação da movimentação. A consulta percorre só essa cadeia, confirma aluno, ano, situação e data, e exibe notas efetivas da origem por período, sem copiar registros. Movimentações anteriores à migração sem vínculo explícito não são inferidas. Notas externas são recebidas pela secretaria do destino com documento, escola, valor e escala originais; a direção registra equivalência explícita, inclusive sem equivalência, com motivo e segundo fator recente. Valores originais e versões de equivalência permanecem preservados. Recepção de documento em período fechado é permitida somente com motivo e 2FA recente porque não altera a nota local; ano encerrado bloqueia também a recepção. Sem conversão automática. O boletim apresenta origens e equivalências separadamente, sem consolidar automaticamente médias de vínculos distintos (sobreposição de períodos/escala exige decisão pedagógica). Não inclui parecer reservado nem documentos anexos. Migração 000069 aditiva.
