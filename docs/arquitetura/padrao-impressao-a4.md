# Padrão institucional de impressão A4

Decisão de produto de 24/11/2026 (#204), atualizada em 25/11/2026 (#238). Aplicável à ficha cadastral e a todos os documentos e relatórios impressos ou salvos em PDF pelo Astuti Gestão Escolar, inclusive novas funcionalidades.

- Papel A4: 210 × 297 mm em retrato; 297 × 210 mm em paisagem.
- Margens: superior 20 mm, direita 20 mm, inferior 20 mm, esquerda 30 mm. A margem esquerda maior reserva espaço para perfuração e arquivo em pasta AZ.
- CSS: `margin: 20mm 20mm 20mm 30mm` (ordem superior, direita, inferior, esquerda). Retrato como padrão, paisagem onde a largura de tabelas exige.
- Área útil em retrato 160 × 257 mm; em paisagem 247 × 170 mm.
- O timbre institucional, textos, tabelas, fotos autorizadas e demais conteúdo devem respeitar a área útil. Preservar paginação própria quando prevista; não sobrepor conteúdo nem reduzir legibilidade para forçar página única.
- No navegador, imprimir em A4, escala 100%, respeitar margens CSS e desmarcar cabeçalhos e rodapés automáticos do navegador (não os do documento). O usuário pode alterar as opções no diálogo; o sistema não controla todas as impressoras.
- A regra geral fica em public/css/astuti.css e os @page específicos mantêm orientação e margens padronizadas. O teste tests/Visual/print-paper-standard.test.mjs verifica as regras de página. Se houver novos geradores de PDF, devem obedecer às mesmas dimensões e ser testados.
- Homologação: conferir PDFs em Chromium/Edge e, quando possível, impressão física, retrato e paisagem, documentos curtos e longos, colunas, quebras, timbre e paginação. Conferir margens reais, não apenas CSS. Não forçar uma página única; permitir paginação sem cortar dados. Não publicar fotos de alunos ou documentos com dados pessoais.

A alteração inicial uniformiza CSS; a validação visual de cada tipo de documento e de páginas múltiplas permanece necessária. O teste estático não substitui essa validação. Não altera permissões, conteúdo nem auditoria.


## Base única de relatórios (#209 e #204)

Novas impressões usam `@extends('layouts.documento')`. A consulta e seus filtros permanecem no layout municipal; o documento dedicado pode usar a mesma rota GET com imprimir=1, preservando autorização e recorte. O relatório fornece $municipality, $school (modelo de unidade ou null), $voltarDocumento (URL de rota nomeada com seleção validada), $identificacaoDocumento (array de rótulo => valor, por exemplo ano letivo, período, turma e filtros) e, opcionalmente, $orientacaoDocumento = 'landscape'. O título é a seção title e o corpo é content. O layout monta timbre x-documento.timbre, identificação, emissão em America/Sao_Paulo e nome do emissor autenticado, e x-documento.rodape (mesmo quando faltam contatos, sem inventar dados). Brasão e INEP quando cadastrados. Página X de Y usa @bottom-center e contadores CSS do Chromium 131+; em navegadores antigos a numeração pode não aparecer. Rodapé institucional no fluxo, sem sobreposição de tabelas.

A barra de tela tem exatamente Voltar e Imprimir / salvar PDF A4. public/js/documento-imprimir.js centraliza a ação e os sete data-action legados; os arquivos antigos são apenas importadores temporários. Sem script inline ou history.back. documento-padrao.css aplica preto, branco e cinzas (brasão colorido), sem preenchimentos, sombras ou selos coloridos, tabela com traços finos cinza, thead repetido, linhas indivisíveis quando cabem na página e títulos junto ao conteúdo seguinte. Pareceres iniciam página nova por aluno; conteúdo longo pode ocupar mais páginas sem truncamento. Não forçar altura A4 em pixels, não usar position:fixed para rodapé, não duplicar margens. Em páginas comuns Ctrl+P usa impressao-municipal.css, timbre/título e rodapé, sem menu, barra superior, ações, formulários e filtros. Documentos especiais legados conservam composição e orientação nesta fase; a auditoria individual é parte dos próximos lotes.

Conversões de prova: pareceres por turma, relatório mensal da Secretaria e frequência consolidada (rede, escola e turma). A consulta nominal da frequência não entra no PDF agregado. Filtros, métricas, proteção de células pequenas e versões de pareceres preservados. Sem nova permissão ou alteração de auditoria. Não publicar dumps/PDFs de dados reais.

## Roteiro de qualidade dos relatórios

Execute em base fictícia descartável:

```bash
vendor/bin/pint --test
TENANCY_INTEGRATION=1 php artisan test
ASTUTI_DUMP_TELAS=/tmp/telas php artisan test --filter=AllSchoolPagesOpenTest
python3 scripts/qualidade/checar-margens.py /tmp/telas 1440 390
python3 scripts/qualidade/testar-documentos-a4.py /tmp/telas
```

O último comando precisa de Playwright, Chromium (preferencialmente >= 131), PyMuPDF e Pillow. Instale somente no ambiente descartável de qualidade. Exige os quatro dumps de prova (pareceres, Secretaria, frequência de turma e multipágina) e percorre novos dumps marcados data-documento-padrao; gera PDF em memória com dimensões CSS e fundo habilitado, inspeciona DOM, texto, vetores, imagens e tinta nas margens físicas (tolerância de rasterização 2 pt, pequena tolerância cromática). Verifica numeração suportada e excetua apenas imagem reconhecida do brasão. Ausência de dumps reprova. Não substitui revisão visual da legibilidade de cada lote.
