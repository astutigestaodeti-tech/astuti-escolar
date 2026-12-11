# PI01 - Primeira infância

Base: fluxo intersetorial descrito pelo proprietário, Boletim Oficial de Santa Isabel, edição 2674, 11/12/2026. Implantação municipal prevista para 2027. O texto normativo foi fornecido na tarefa; não é uma transcrição certificada.

## Escopo

PI01 recebe a ficha mínima por lote manual ou CSV. A gestão municipal de Educação registra lotes recebidos por papel, planilha, ofício ou e-mail institucional e confere fichas. O papel opcional `cadunico_manager` encaminha no sistema e consulta metadados. Não há envio externo. Professor e papéis escolares não recebem acesso. A devolutiva padronizada, contatos, criação de pedido e alerta operacional são PI02; indicadores, gráficos, supressão e demonstração são PI03. Nenhuma inscrição no CadÚnico gera prioridade, matrícula ou pedido automático.

## Proteção e retenção

Seis tabelas tenant separadas. Identidade mínima em envelope Laravel autenticado, NIS opcional com DV e criptografia, HMAC por município e finalidade. A prévia é um envelope autenticado de dez minutos, vinculado à conta e ao município; nenhum arquivo é persistido. A confirmação repete a validação e usa transação e trava. O histórico é inserido por versão; a conta web não tem UPDATE/DELETE sobre as tabelas. A deduplicação exata por nome normalizado e nascimento, ou por NIS, exclui fichas anteriormente encaminhadas da confirmação, mostrando protocolo, competência e, só para Educação, situação atual. Homônimos exatos continuam exigindo conferência; nunca funde alunos. Alterações de grafia sem NIS podem escapar da deduplicação. A retenção precisa de decisão municipal explícita; o comando administrativo agrega por mês/faixa/território/situação, elimina fichas, hashes, sugestões e versões vencidas, sem apagar alunos ou fila. Metadados do lote e trilha de auditoria sem conteúdo pessoal da criança permanecem. A política de backups e logs e o tratamento de células pequenas precisam ser revisados antes de dados reais; nenhum relatório nominal ou do Comitê foi criado.

O HMAC de NIS adota domínio nis:v1 e chave derivada da APP_KEY por município, somente para deduplicação de fichas. BOLSA02 tem NIS cifrado sem HMAC; nenhuma leitura de NIS escolar neste PR, inclusive se a configuração fosse alterada. Rotação de chave exige procedimento de reindexação antes de ativar o recurso.

## Operação

Configurar prazos com astuti:primeira-infancia-politica, informar retenção aprovada e data de corte, primeiro sem --confirmar. Criar conta fictícia autorizada com astuti:cadunico-usuario. Confirmar segundo fator real. A retenção tem modo de conferência sem --executar; execução só com autorização e conta administrativa. Não alterar agendador ou infraestrutura neste PR.

## Conferência técnica

Jaro-Winkler em PHP, sem extensão obrigatória. Candidatos por nascimento exato ou dia/mês invertidos. Pontuação por critérios; não é probabilidade. Alta confiança exige nascimento exato, nome próximo e responsável próximo, e pontuação mínima. Ambiguidade rebaixa confiança. Não encontrado permanece a verificar. A ausência de matrícula na rede não comprova não frequência. Conferência explícita registra ator e versão, revalida a sugestão; nenhuma decisão altera a matrícula ou a fila.

## Validação pendente

Testes de unidade, feature, isolamento, 2FA, retenção e dump de telas foram escritos. Executar Pint, CI PostgreSQL, suíte de regressão e checagem visual. Confirmar integração 000098, concorrência, política municipal, dimensionamento e proteção dos backups antes de homologação real. O PR é rascunho e não deve ser integrado sem revisão.

## Revisão de uso manual

O recebimento pela Educação distingue `received_on`, `receipt_method` e `entered_by` do envio pelo CadÚnico (`sent_on`, `sent_by`). A grade aceita 30 crianças e Enter avança pelos campos. Mês e data são reaproveitados do último lote da própria conta, sem armazenar fichas no navegador. Datas DD/MM/AAAA ou AAAA-MM-DD são normalizadas antes da deduplicação. Cabeçalhos CSV aceitam acentos, espaços e maiúsculas, sem permitir colunas extras. Configure territórios com opções repetidas `--territorio='Bairro Fictício'`; os valores não cadastrados ficam em `outro / nao informado`, e o bairro original permanece cifrado. A lista permanece ao atualizar a política sem opções. A prévia permite registrar somente as fichas novas; revalida duplicidades e política no commit. PI03 deve aplicar supressão aos totais antes de qualquer divulgação. PI02 mantém todas as fichas e quadros A4.
