"""Prova física do relatório agregado, com todas as 64 linhas de fixture."""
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
        rows = page.locator("tr[data-consolidado-row]")
        assert rows.count() == 64, "HTML não corresponde à fixture de 64 turmas"
        assert page.locator(".consolidado-papel").is_visible()
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        assert 2 <= len(doc) <= 6, f"Relatório deve ser multipágina: {len(doc)}"
        text = " ".join(" ".join(page.get_text().split()) for page in doc)
        for expected in ("Relatório de frequência consolidada", "Frequência registrada: 64/64 (100,0%)", "P: 64 | F: 0 | J: 0 | Marcas: 64", "Corte: 19/04/2027"):
            assert expected.casefold() in text.casefold(), f"Texto ausente: {expected}"
        for forbidden in ("Nome reservado F24", "Observação reservada F24", "Voltar à consulta", "Detalhe por vínculo autorizado"):
            assert forbidden not in text, f"Texto indevido: {forbidden}"
        for number in range(1, 65):
            label = f"Turma PDF F24 {number:02d}"
            matching = [(page, box) for page in doc for box in page.search_for(label)]
            assert len(matching) == 1, f"Linha ausente ou duplicada: {label}"
            page, box = matching[0]
            values = [word for word in page.get_text("words") if abs(word[1] - box.y0) < 9 and word[0] > box.x1]
            assert any("100,0%" in word[4] for word in values), f"Linha cortada: {label}"
        for index, page in enumerate(doc, 1):
            assert abs(page.rect.width - 210 * mm) < 2 and abs(page.rect.height - 297 * mm) < 2, f"Página {index} não A4"
            words = page.get_text("words")
            assert words, f"Página {index} vazia"
            for x0, y0, x1, y1, word, *_ in words:
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, f"Margem horizontal página {index}: {word}"
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, f"Margem vertical página {index}: {word}"
        print(f"PDF real de frequência: {len(doc)} páginas A4, 64 linhas inteiras, conteúdo mínimo e margens físicas conferidas.")


if __name__ == "__main__":
    main()
