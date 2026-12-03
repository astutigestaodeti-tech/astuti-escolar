# Restrições de retirada - proposta de implementação (F02/06.2)

Estado em 29/11/2026: gestão e interface implementadas e ensaiadas em CI; implantação especial em homologação Monte Sereno autorizada pelo proprietário às 12h49 BRT. A autorização é específica ao #327, não a produção ou a alterações gerais de infraestrutura. Integração condicionada a revisão do SHA final, CI e roteiro abaixo.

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

A unidade atual inclui gestão pela direção e gestor municipal, 2FA real recente, auditoria e indicação operacional nas telas. A direção pode cancelar todas as conferências sem encerrar a restrição. Seleção usa token de cadastro para impedir conferência de identidade desatualizada. Alterações de cadastro invalidam a conferência; várias restrições exigem aprovação em cada uma. O encerramento da última restaura a regra legada mediante declaração explícita. A referência administrativa do documento e o protocolo de segurança da rede permanecem requisitos antes de uso com dados reais. Em homologação, usar somente decisões fictícias e conferir identidade humana antes de qualquer liberação. Os ensaios de CI/QA, concorrência, escrita auditada e migração foram aprovados no head funcional b9db4cbb; consultar evidências do PR e revalidar o SHA final.

### Conferência de impressos e privilégios

A ficha administrativa de retirada lista apenas pessoas adicionais liberadas na geração, não imprime impedimentos nem substitui a conferência em tempo real. Pais e responsáveis são informação cadastral, não comprovação de autorização. O ensaio de privilégios confere SELECT/INSERT/UPDATE e recusa DELETE/TRUNCATE/ALTER na tabela após provisionamento; o ensaio complementar comprovou inserção e encerramento auditados sob a conta restrita (73 asserções), não todo o fluxo HTTP nessa conta. Em produção, a revisão de grants após migration segue o procedimento próprio. Em Monte Sereno local, astuti_app já é proprietário das tabelas; não executar provisionamento de papéis de produção.

## Implantação especial autorizada (somente Monte Sereno fictício)

Evidência anterior: backup local `2026-11-29_125632` da versão `a3b12f9`; SHA-256 conferido, restauração de 14 tabelas platform e 62 tenant com contagens iguais, 378 arquivos privados legíveis. Backup sem criptografia, excepcional e exclusivamente para homologação fictícia; não constitui cópia externa comprovada. Atualizar o backup se o ambiente receber novas gravações relevantes antes do corte.

1. Revisão técnica do head e base exatos, CI obrigatório aprovado, main protegida; integração sequencial, depois CI de push do SHA integrado aprovado. Não instalar branch de rascunho nem SHA diferente.
2. Operador agenda janela de manutenção, suspende temporariamente o timer de implantação e confirma que não há execução concorrente nem pending.json. Preservar o estado do agente, seu lock e a versão anterior; conferir árvore Git limpa e backup. Bloquear acesso e gravações escolares durante a troca.
3. Avançar exclusivamente por fast-forward para o SHA integrado aprovado. Confirmar APP_ENV=local e conexões locais astuti_platform_dev e astuti_monte_sereno_dev. Executar somente `2026_11_28_000062_create_student_pickup_restrictions.php` pelo migrador Laravel no contexto municipal existente, sem seed, alteração de .env ou permissões gerais. Confirmar tabela, constraints, migration única e contagem inicial zero; conferir cadastros anteriores e acesso pela conta existente. Limpar views e conferir rotas e leitura pela aplicação.
4. Liberar para validação controlada, confirmar health/login e fluxo fictício (direção com 2FA real, registro, conferência, bloqueio da portaria, encerramento e auditoria). Se falhar, manter manutenção e timer suspenso; corrigir sem apagar tabela/auditoria ou voltar à regra antiga ignorando impedimentos. Proibido rollback destrutivo.
5. Somente depois de comprovar a publicação, reconciliar o registro installed do agente com o SHA efetivamente instalado, usando mecanismo de escrita atômica e lock do agente em procedimento supervisionado, sem inventar evento de sucesso, alterar allowlist, remover bloqueio de segurança ou editar pending.json. Registrar implantação manual, run e resultado; publicar versão/snapshot pelos mecanismos existentes e confirmar telemetria, HEAD/installed iguais, árvore limpa e HTTP 200. Reativar o timer só depois de concordância. Se faltar acesso ou informação do estado local, não improvisar.
6. Homologação funcional/visual na VPS e fechamento de 06.2 exigem evidência própria. Uso com dados reais depende de protocolo da rede, documentação judicial conferida fora do sistema, retenção de justificativas e backup criptografado e externo.
