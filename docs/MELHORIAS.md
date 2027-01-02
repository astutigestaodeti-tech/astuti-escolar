# Melhorias para depois

Itens que não impedem a publicação. Cada um com a data em que foi anotado.

## Avaliação e frequência

- 02/01/2027: a regra da falta justificada (notas 4) vale na frequência diária do resultado final, do boletim e do histórico. A frequência por componente (aulas dadas e faltas lançadas por componente) ainda não usa a regra; ligar quando a Secretaria pedir.
- 02/01/2027: recuperação de cada avaliação parcial (notas 3) não tem tela de lançamento em lote para a turma inteira; hoje é aluno por aluno.

## Textos das telas

- 02/01/2027: avisos "Use apenas dados fictícios neste ambiente" aparecem em algumas telas (matrículas, ficha do aluno, segundo fator). Decidir se saem na versão de produção ou se ficam só no ambiente de desenvolvimento.

## Usuários e permissões (E15)

- 02/01/2027: a primeira parte faz a lista de contas, a conta nova, os papéis fixos com as escolas e o link de primeiro acesso ou de nova senha. A parte 2 (02/01/2027) deu à direção as contas de secretaria, coordenação e professor das escolas que ela dirige. Falta o envio do link por e-mail quando o servidor de e-mail da Prefeitura estiver configurado. A redefinição do segundo fator pela tela só faz sentido na instalação que ligar o segundo fator.
- 02/01/2027: nutrição PNAE, cozinha escolar e equipe multiprofissional seguem pelos comandos da equipe técnica, porque têm regras próprias de atribuição. Levar para a tela quando a Secretaria pedir.
- 02/01/2027: perfis configuráveis (escolher permissão por permissão) ficam para depois da versão 1.0, como no plano.

## Consulta da auditoria (E16)

- 02/01/2027: a consulta não filtra por escola, porque o registro da auditoria não guarda a escola em todas as ações. Avaliar guardar a escola nas ações novas.
- 02/01/2027: falta a linha do tempo dentro do cadastro (aluno, turma, matrícula), pedida no edital de Mafra, e a regra de guarda por dois anos, pedida no de João Dourado.

## Histórico escolar (E05)

- 02/01/2027: quem assina, observações padrão da Secretaria e a opção de não listar os anos com retenção entraram na emissão. A via que não lista os anos com retenção avisa isso nas observações; se a Secretaria preferir sem aviso, é uma troca de texto.
- 02/01/2027: as observações padrão valem para a rede inteira. Observações só de uma escola ficam para quando alguma escola pedir.

## Documentos e certificados (E06)

- 02/01/2027: comprovante de matrícula e termo de autorização de uso de imagem saem em duas vias na mesma folha, com código de autenticidade. O termo é marcado e assinado no papel; guardar no sistema a resposta do responsável (autoriza ou não) fica para uma parte seguinte, com aviso nas listas de turma.
- 02/01/2027: o texto do termo de imagem cita o ECA (art. 17) e a LGPD (art. 14); pedir a revisão jurídica da Secretaria antes de usar em produção.
- 02/01/2027: modelos de documento editáveis pela Secretaria e certificados de cursos e eventos ficam para a parte seguinte da E06.
