# PDFs fictícios para o validador do acervo

Arquivos gerados localmente pelo programador-chefe com conteúdo fictício ("Historico ficticio"), sem dado real, para testar o validador de originais (#267 PR3a) contra PDFs produzidos por ferramentas comuns:

- `reportlab.pdf`: tabela xref clássica, duas páginas (ReportLab).
- `linearizado.pdf`: o mesmo arquivo linearizado pelo qpdf (`qpdf --linearize`).
- `object-streams.pdf`: o mesmo arquivo com fluxos de objetos e xref em fluxo (`qpdf --object-streams=generate`), formato usado pela maioria dos scanners e editores atuais.
- `img2pdf.pdf`: uma imagem JPEG fictícia embutida sem recompressão (img2pdf).
- `imagemagick.pdf`: uma imagem PNG fictícia convertida pelo ImageMagick.

Todos devem ser aceitos.
