# Restrições de retirada - proposta de implementação (F02/06.2)

Estado: gestão e interface em rascunho. **Não integrar nem implantar esta unidade isoladamente.**
A migration proposta só poderá ser experimentada nos bancos descartáveis do CI. Não há autorização para aplicar na VPS neste PR.

## Regra operacional proposta

- Guarda legal, contato principal e autorização de retirada são conceitos distintos. Preservar vínculos familiares, sem presumir que um bloqueio exclui a guarda.
- Uma restrição vigente prevalece sobre qualquer autorização da pessoa impedida. Não extinguir automaticamente por desvínculo, recadastro ou alteração de parentesco.
- Identidade confirmada: bloquear o identificador do responsável ou da autorização. Para evitar contorno por um novo cadastro, permitir apenas outras pessoas que a gestão conferiu explicitamente no contexto de **cada** restrição ativa. Mudança de identidade, vínculo ou foto invalida a conferência; novo cadastro não herda permissão.
- Identidade não confirmada: suspender o fluxo ordinário de entrega e encaminhar à direção para conferência segura. Não interpretar automaticamente decisão judicial. Não tratar bloqueio técnico como ordem de retenção física da criança; seguir protocolo humano de segurança, emergência e autoridade competente.
- Sem restrição registrada, preservar comportamento legado nesta etapa; não reclassificar automaticamente toda a rede. A rede deve revisar autorizações e implantar protocolo de conferência.
- A restrição não expira automaticamente por data presumida. Encerramento explícito depois de conferência da decisão vigente.

## Dados e segurança

Registro municipal por aluno, tipo e identificador interno da pessoa, estado e autoria. Não guardar teor da decisão, processo, laudo ou documento judicial no log nem na portaria. Referência documental administrativa restrita a definir com a rede; não anexar documentos nesta unidade. Impressos, exportações e busca pública não recebem restrições. HMAC de conferência evita duplicar dados pessoais e invalida a aprovação se o cadastro mudar. Não tratar HMAC como anonimização.
Gestão deve registrar e encerrar com 2FA recente real e escopo da escola, auditoria atômica (sem teor). Portaria vê apenas resultado operacional e orientação de procurar a direção. Não liberar por nome semelhante ou simples alteração do documento.
Gravações futuras devem serializar no lock do aluno, inclusive encerramento e conferência de candidato, e observar ordem de locks aluno/vínculo/identidade/restrições. Falha de consulta bloqueia gravação de saída.

## Antes de promover o rascunho

1. Implementar gestão de restrições e conferências com registro de autoria, regra de encerramento, auditoria atômica, 2FA recente e escopos. Não expor escrita por API sem validação.
2. Atualizar portaria e ficha para que o botão/contador de autorizados reflitam o mesmo resultado do servidor, sem revelar a natureza da restrição. Implementar estado de revisão humana.
3. Testar des/revinculação, novo registro em outro tipo, alteração do candidato, duas restrições, isolamento, vencimento, concorrência e rollback. Verificar bloqueio com conta web restrita e privilégios de migração.
4. Testar telas com teclado e margens 1440/390; validar transição, backup e implantação controlada, separadamente. Autorizar explicitamente migration antes de qualquer aplicação fora dos bancos descartáveis.
5. Resolver minimização dos motivos livres de revogação sem perder justificativa necessária à responsabilização. Preservar histórico.

A unidade atual inclui gestão pela direção e gestor municipal, 2FA real recente, auditoria e indicação operacional nas telas. A direção pode cancelar todas as conferências sem encerrar a restrição. Seleção usa token de cadastro para impedir conferência de identidade desatualizada. Alterações de cadastro invalidam a conferência; várias restrições exigem aprovação em cada uma. O encerramento da última restaura a regra legada mediante declaração explícita. A referência administrativa do documento e protocolo de segurança da rede devem ser validados antes de implantação. Ainda faltam CI/QA visual, concorrência das novas gravações, privilégio web específico e autorização da migration. Não executar em homologação nem produção.

### Conferência de impressos e privilégios

A ficha administrativa de retirada lista apenas pessoas adicionais liberadas na geração, não imprime impedimentos nem substitui a conferência em tempo real. Pais e responsáveis são informação cadastral, não comprovação de autorização. O ensaio de privilégios confere SELECT/INSERT/UPDATE e recusa DELETE/TRUNCATE/ALTER na tabela após provisionamento; falta comprovar escrita funcional com a conta web, e o procedimento de implantação precisa reaplicar os grants autorizados após a migration. Sem autorização específica de implantação.
