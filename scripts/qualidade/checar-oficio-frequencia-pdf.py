"""Prova de impressão real de ofício fictício de frequência, sem dados familiares."""
from pathlib import Path
import sys

import fitz
from playwright.sync_api import sync_playwright


def main():
    source, target = map(lambda value: Path(value).resolve(), sys.argv[1:3])
    assert source.is_file(), source
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 900})
        page.goto(source.as_uri(), wait_until="load")
        page.evaluate("document.fonts.ready")
        page.emulate_media(media="print")
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        assert 1 <= len(doc) <= 2, f"Quantidade de páginas: {len(doc)}"
        text = " ".join(" ".join(page.get_text().split()) for page in doc)
        for expected in ("Ofício ao Conselho Tutelar", "Ana Fictícia Souza", "Total de faltas: 16", "Dias letivos previstos no ano: 200", "Ciência", "Assinatura da direção"):
            assert expected in text, f"Texto ausente: {expected}"
        for forbidden in ("Registrar envio", "Registrar recibo", "Revogar documento", "Justificadas:", "Diagnóstico", "CID:", "Responsável autorizado"):
            assert forbidden not in text, f"Informação indevida: {forbidden}"
        for index, page in enumerate(doc, 1):
            assert abs(page.rect.width - 210 * mm) < 2 and abs(page.rect.height - 297 * mm) < 2, f"Página {index} não A4"
            assert page.get_text("words"), f"Página {index} vazia"
            for x0, y0, x1, y1, word, *_ in page.get_text("words"):
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, f"Margem horizontal página {index}"
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, f"Margem vertical página {index}"
        print(f"Ofício real: {len(doc)} páginas A4, conteúdo mínimo e margens físicas conferidas.")


if __name__ == "__main__":
    main()
