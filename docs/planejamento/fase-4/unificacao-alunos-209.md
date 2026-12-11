# Unificação de alunos (#209, lacuna 4)

Rascunho técnico. Não implantar antes da revisão, do CI e da homologação.

## Inventário estático da base 5cca9e4

| Tabela | Classificação | Observação |
|---|---|---|
| student_enrollments | Mutável | Preservar UUID, escola, ano e vínculos; bloquear incompatibilidades temporais e acervo que dependa da identidade na FK composta. |
| student_guardians | Mutável | Unicidade por responsável e contato principal. |
| student_pickup_authorizations | Mutável | Preservar UUID e restrições vinculadas. |
| student_exits | Histórica | Saída registrada permanece atribuída à identidade original. |
| attendance_marks | Mutável | Colisão por sessão e dependência de justificativa imutável bloqueiam. |
| student_health_profiles | Mutável | PK student_id, não combinar perfis. |
| student_health_alerts | Mutável | Não ler nem mostrar textos clínicos na prévia. |
| issued_documents | Imutável | Preservar identidade, snapshot, código, hash e versões. |
| waitlist_requests | Mutável | Preservar protocolo e matrícula vinculada. |
| student_prior_school_years | Histórica | Trigger guard_prior_year_revision proíbe mudar student_id; manter original e bloquear ano duplicado. |
| student_special_education | Mutável | PK student_id, não combinar registros. |
| active_search_cases | Mutável | Preservar vínculos, verificar documentos imutáveis associados. |
| multiprofessional_requests | Mutável | Preservar UUID e referências; não combinar conteúdo. |
| student_census | Mutável | PK student_id, não combinar registros. |
| presence_registrations | Mutável | Unicidade por escola, ano, aluno e período. |
| student_pickup_restrictions | Mutável | Preservar identidade de responsável/autorização e restrições. |
| absence_justifications | Imutável | Cabeçalho, revisões e efeitos protegidos por triggers. |
| archive_documents | Imutável | FK composta para matrícula, escola e aluno; bloquear movimento da matrícula de custódia. |
| archive_document_versions | Imutável | FK composta para documento e original. |
| archive_originals | Imutável | FK composta para documento. |

São 17 referências diretas por FK a students e três referências por chaves compostas do acervo. Não confundir inexistência de FK direta com inexistência de integridade referencial. INEP usa kind/entity_id e também precisa de conferência específica; não apagar código Inep.

O inventário deve ser confrontado com information_schema.columns no banco de ensaio e recusar tabela desconhecida. Fatos imutáveis ligados indiretamente por matrícula também devem ser conferidos, sem alteração de snapshots, hashes, arquivos ou versões.

## Decisões da fundação

- Migração tenant 000096, pois a 000095 tenant está reservada pelo PR #517.
- Dois campos auxiliares: post_state_sha256 para identificar mudança posterior e position para replay inverso determinístico. Não guardam dados cadastrais.
- Os vínculos do histórico e dos movimentos são protegidos por FKs; registros nunca são apagados na aplicação. O down recusa inclusive unificações revertidas.
- Chaves dos três perfis singulares são student_id. O row_id do movimento identifica a origem; o destino tem sua própria PK. Não tratar como UUID de uma coluna id inexistente.
- O comando antigo astuti:alunos-repetidos é um fluxo distinto de arquivamento. Precisa excluir cadastros unificados antes de liberar a funcionalidade.
- Permissões na migração e no reprovisionamento precisam ser equivalentes.

## Aceite ainda necessário

O serviço inicial tem prévia mascarada, allowlist, trava ordenada, conferência de 2FA sem bypass, idempotência, assinatura dos movimentos e auditoria por IDs e contagem. O hash pós-operação usa xmin e ctid: manutenção que reorganize linhas pode bloquear reversões conservadoramente. Ainda falta cobrir todas as referências indiretas de matrícula, a concorrência com escritores externos ao serviço, proteção de todos os consumidores, rotas, ficha somente leitura com escopo, histórico de unificações e testes HTTP, de concorrência e de documentos. Não expor as rotas de escrita até concluir essas proteções. Testes de serviço adicionados, ainda sem execução neste ambiente. Não se considera este rascunho uma implementação final.

## Complemento de implementação

Rotas da gestão municipal, prévia, histórico e reversão com mapa protegido; ficha original em modo somente leitura e vínculo ao mantido somente dentro do escopo autorizado. O campo original_school_ids guarda os UUIDs das escolas dos vínculos ativos da origem para autorização histórica. Escopo Eloquent exclui unificados, matrícula e referências operacionais seguem o mantido; RA/CPF permanecem reservados à identidade original. Gatilhos recusam novas referências ao original e travam compartilhados os pais das referências por matrícula. A assinatura inclui tokens das dependências indiretas. Testes HTTP novos, incluindo consulta pública do SHA do histórico, escopo e telas para margens; testes antigos intactos. Ainda depende da execução do CI e do ensaio visual.

## Ajuste aprovado em 11/12/2026

Perfis singulares existentes nos dois cadastros ficam na origem; vínculos de responsável repetido ou contato principal concorrente também ficam. Avisos sem conteúdo sensível, ciência obrigatória e decisão de retenção assinada na prévia. Alertas de saúde mantêm FK direta a students e são movidos; a chamada e o quadro legado de alergias da cozinha consultam pelo aluno matriculado. Não alterar os flags dos responsáveis. A assinatura pós-operação mantém o formato do #519 e inclui as linhas retidas, sem ler seus valores. Reversão usa apenas movimentos efetivos.

Limite encontrado na migration 000096: o gatilho student_merge_reference_guard é BEFORE INSERT OR UPDATE OF student_id, não UPDATE de qualquer coluna ou DELETE. Rotas e escopo do aluno unificado impedem edição normal; SQL direto de conteúdo ou exclusão ainda não é congelado no banco, mas altera a assinatura e impede reversão. Não alterar migração aplicada nem instalar DDL em tempo de execução. Congelamento integral no banco exige autorização específica para nova migração; esta pendência impede afirmar que a proteção SQL integral está concluída.
