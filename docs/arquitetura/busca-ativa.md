# Busca ativa escolar: contrato e diagnóstico (#274)

Referências: [inventário #274](https://github.com/astutigestaodeti-tech/astuti-escolar/pull/274#issuecomment-7485550773), [decisões B01–B12, #429](https://github.com/astutigestaodeti-tech/astuti-escolar/issues/429#issuecomment-7495236613). PR1/PR2 somente leitura. Público: acompanhamento de vínculos escolares, não cadastro de crianças fora da escola, diagnóstico familiar ou conclusão de abandono.

## Matriz de alertas

| Camada | Fonte atual e unidade | Contrato |
|---|---|---|
| Aviso diário | AttendanceSummary::forStudents, TodayAtSchool; últimas três sessões da turma e mês | Aviso rápido, F ou J nas três sessões, não caso/obrigação legal. |
| Triagem legada de escola/rede | AttendanceSummary::alertsForSchool, SchoolAbsenceAlerts; pessoa/escola/ano, F consecutivas >=3, percentual P/(P+F) mensal ou anual arredondado <75 | Legado comparativo, J interrompe F e não integra denominador. Não é frequência oficial. |
| Alerta pedagógico atual | ActiveSearchAlerts::pedagogicalSummaries, AttendanceAlertPolicy; vínculo, turma, calendário, corte, modalidade estruturada | F consecutivas (padrão 5) ou P/(P+F+J) mensal estritamente abaixo do parâmetro (padrão 75%). P/J interrompem sequência; sem marca não conta nem interrompe. |
| Risco anual e impossibilidade projetada | AnnualAttendanceAlerts, DailyAttendancePath, AttendanceAlertLayers | Trajetória, calendário, mínimo e saldo de dias. Pendência de evidência não é risco comprovado. Não é reprovação nem abandono. |
| Gatilho legal/revisão | AttendanceAlertLayers, AttendanceAlertPolicy, evidência anual | Comunicação humana distinta do alerta pedagógico. B04 provisório até parecer jurídico/pedagógico. |
| Retorno | ActiveSearchAlerts, caso e contatos | Três presenças em dias letivos consecutivos, comprovar após abertura/episódio antes de concluir retorno. Promessa, transferência e ausência de alerta não encerram caso. |

P/F/J são presença/falta injustificada/ausência justificada; sem sessão ou marca é desconhecido, não P/F/J. Unidade diária do legado não equivale a carga horária legal. Usar #407 (alocações [início,fim)), #420/#421 (projeção e cobertura), calendário e elos de transferência; PR3 futuro unifica evidência diária, sem alterar frequência nem criar motor operacional concorrente. Modalidade por etapa estruturada da alocação, individual nas multietapas, nunca por idade ou texto. Ano e corte explícitos; futuro ou fora do ano indisponível. Não inferir históricos de parâmetros, calendário, chamadas ou status mutáveis; atributos na emissão, correções atuais não são evidência do passado.

PR2 compara **apenas** a triagem legada de escola e a pedagógica atual, em lote, sobre a mesma coorte curricular de vínculos elegíveis no corte, não os cartões de universos distintos. Replica os critérios existentes para diagnóstico, não substitui consumidores. Legado usa marcas da escola no ano (inclusive antes da alocação); atual usa turma comprovada no corte, janela do vínculo, calendário cadastrado e parâmetro mais recente na emissão. Não reconstruir política anterior nem atribuir marcas historicamente com essa comparação; divergência é diferença de regra/fonte, não erro de chamada. Sem marcas ou denominador de frequência legado, ou sem marca atual elegível, triagem não comprovada; contagem de vínculos sem triagem e motivos separados, sem afirmar ausência de risco. Mesmo com marcas a cobertura diária pode ser parcial; ausência de calendário explícito, etapa e alocação incertas são pendências. Risco anual e gatilho legal não recalculados nesta etapa.

## B04 - provisório, distinção jurídica

ECA art. 56 II: reiteração de faltas injustificadas/evasão, esgotados recursos escolares; comunicação ao Conselho Tutelar, sem depender do percentual LDB. J isolada não é prova de falta injustificada. LDB art. 12 VIII, a: faltas acima de 30% da tolerância legal, comunicação ao Conselho Tutelar independentemente de contato prévio ECA. A regra geral do fundamental é 75% de horas, pré-escola 60%; validar modalidade/EJA, mínimo legal e unidade de horas, calendário/carga, política vigente e antecipação municipal. A fórmula em dias do legado é provisória, não atestado jurídico; não confundir antecipação interna com obrigação federal. Outras situações protetivas/violência têm fluxo próprio; não atrasar comunicação obrigatória enquanto o sistema sinaliza pendência. Conferência humana tempestiva por autoridade competente. Sem emissão, denúncia ou envio automático.

## Fluxo e acesso

Alerta -> avaliação humana -> caso -> contato autorizado -> providência humana -> acompanhamento de resposta/retorno -> encerramento fundamentado. Preservar histórico original, origem é titular dos documentos; continuidade mínima autorizada por elo comprovado, sem cópia do dossiê; transferência não é retorno. Caso legado por vínculo não é episódio: sem eventos próprios, status alterado depois do corte não prova estado pretérito. PR2 conta casos open/referred comprováveis e pendências de titularidade, sem corrigir casos. Documento emitido é distinto de envio e recebimento; ECA não possui campos de entrega utilizáveis hoje, ausência de trilha é pendência, não prova de omissão. LDB: envio/recibo datados, autoria e existência de protocolo, sem ler protocolo. Revogados no corte ficam separados; sem retificação ou substituição neste PR. Atrasos/ausência de evidência não equivalem a ilícito. Não presumir data do registro a partir da data do ato.

| Perfil | Contrato |
|---|---|
| Gestão municipal | Agregado protegido #271, parâmetros conforme Gate existente; sem ficha nominal. |
| Direção/secretaria escolar | Própria escola, ficha/contato/providências conforme Gates e papéis existentes; emissão legal/ECA reservada à direção, entrega/recibo conforme autoridade. |
| Professor atribuído | Somente alerta da turma e encaminhamento interno à direção, sem motivo familiar/contato/documento. |
| Equipe multiprofissional interna | Fluxo próprio mínimo social_work/attendance, sem cópia de ficha. |
| Terceiros | Nenhum acesso ao sistema; entrega humana mínima por canal oficial, Conselho Tutelar/CRAS/CREAS/saúde/MP conforme protocolo e competência; sem integração automática. |

2FA recente real sem bypass para futuras operações críticas conforme B09/B10, auditoria mínima de acesso/ato; não ampliar Gate nesta etapa. Sem dados clínicos, deficiência, motivo de ausência, endereço, contato, protocolo, snapshot ou nomes no diagnóstico. Contagens de vínculos, casos e documentos são unidades distintas; rede soma vínculos/casos/documentos do escopo, não pessoas distintas nem toda a população municipal. Pendências podem coexistir. Agregado interno exige projeção #271 antes de divulgação; sem ranking. Nenhuma transmissão a terceiros, inclusive mapas, IA, BAE, Presença ou Google. Responsável/prazo, episódios, entrega ECA, substituição documental e guarda exigem tarefas próprias, migrations somente autorizadas; não alterar gravação ou documentos legados.

## Fontes oficiais do inventário (07/12/2026)

- [ECA compilado](https://www.planalto.gov.br/ccivil_03/leis/l8069compilado.htm)
- [LDB compilada](https://www.planalto.gov.br/ccivil_03/leis/l9394compilado.htm), [Lei 13.803/2019](https://www.planalto.gov.br/ccivil_03/_ato2019-2022/2019/lei/l13803.htm), [Lei 15.231/2025](https://www.planalto.gov.br/ccivil_03/_ato2023-2026/2025/lei/l15231.htm)
- [Busca Ativa Escolar UNICEF/Undime](https://buscaativaescolar.org.br/), [biblioteca](https://biblioteca.buscaativaescolar.org.br/), [avaliação 2024–2025](https://buscaativaescolar.org.br/materiais/avaliacao-da-busca-ativa-escolar-municipios)
- [LGPD](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709.htm)
