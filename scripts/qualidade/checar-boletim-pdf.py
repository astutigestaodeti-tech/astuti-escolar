"""Gera PDF real do boletim publicado de fixture e verifica paginação e margens físicas."""
from pathlib import Path
import sys

import fitz
from playwright.sync_api import sync_playwright


def main():
    source = Path(sys.argv[1]).resolve()
    target = Path(sys.argv[2]).resolve()
    assert source.is_file(), source
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 900})
        page.goto(source.as_uri(), wait_until="load")
        page.evaluate("document.fonts.ready")
        page.emulate_media(media="print")
        provenance = page.locator(".boletim-nota-externa").filter(has_text="DOC-FICTICIO")
        assert provenance.count() == 1 and provenance.is_visible(), "Proveniência externa ausente no HTML de impressão"
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        assert len(doc) >= 2, "Boletim de estresse precisa ocupar várias páginas"
        text = " ".join(page.get_text() for page in doc)
        normalized = " ".join(text.split())
        for number in range(1, 53):
            assert f"Componente fictício {number:02d}" in normalized, f"Componente ausente no PDF: {number}"
        for expected in ("Ana Fictícia Souza de Almeida", "Parecer fictício", "Fim do parecer fictício.", "Escola de origem: Escola externa fictícia", "Nota original: 16 (0 a 20)", "Documento de origem: DOC-FICTICIO", "Boletim publicado"):
            assert expected in normalized, f"Texto ausente no PDF: {expected}"
        assert "Prévia atual do ano" not in normalized, "Navegação não pode entrar na impressão"
        for index, page in enumerate(doc, 1):
            assert abs(page.rect.width - 210 * mm) < 2 and abs(page.rect.height - 297 * mm) < 2, f"Página {index} não A4"
            words = page.get_text("words")
            assert words, f"Página {index} vazia"
            for x0, y0, x1, y1, word, *_ in words:
                # Tolerância de 2,5 pt para métricas dos glifos na extração.
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, f"Margem horizontal página {index}"
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, f"Margem vertical página {index}"
        print(f"PDF real: {len(doc)} páginas A4, 52 componentes, parecer e nota externa; margens físicas conferidas.")


if __name__ == "__main__":
    main()
    # O ensaio existente já exporta as telas reais; reutiliza o mesmo
    # Chromium e a mesma verificação física, sem alterar o workflow.
    transcript = Path(sys.argv[1]).resolve().with_name("historico_multipagina.html")
    if transcript.is_file():
        from checar_historico_pdf import check_transcript
        check_transcript(transcript, Path(sys.argv[2]).resolve().with_name("historico-escolar-ficticio.pdf"))
