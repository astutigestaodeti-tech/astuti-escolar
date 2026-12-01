"""Gera PDF real da apuração fictícia e confere datas, linhas e margens A4."""
from datetime import datetime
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
        rows = page.locator("tr[data-apuracao-date]").evaluate_all(
            "(rows) => rows.map(row => [row.cells[0].innerText.trim(), row.cells[row.cells.length-1].innerText.trim()])"
        )
        omitted = int(page.locator('[data-omitted-dates]').get_attribute('data-omitted-dates'))
        assert 60 <= len(rows) <= 66, f"Quantidade inesperada de dias úteis: {len(rows)}"
        assert 24 <= omitted <= 28, f"Quantidade inesperada de datas omitidas: {omitted}"
        assert 90 <= len(rows) + omitted <= 92, "A lista e as omissões devem cobrir todo o período"
        assert all(datetime.strptime(date, '%d/%m/%Y').weekday() < 5 for date, _ in rows), "Fim de semana sem aula apareceu"
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        assert 2 <= len(doc) <= 5, f"Apuração deve continuar multipágina sem excesso: {len(doc)} páginas"
        texts = [" ".join(page.get_text().split()) for page in doc]
        full = " ".join(texts)
        for date, state in rows:
            matching = [page for page in doc if page.search_for(date)]
            assert matching, f"Data ausente: {date}"
            assert any(any(abs(box.y0 - marker.y0) < 16 for box in page.search_for(state.split()[0]) for marker in page.search_for(date)) for page in matching), f"Linha cortada: {date}"
        for expected in ("Apuração de aulas", "Horas-relógio", "Aulas dadas confirmadas", "Matriz anual vigente", f"{omitted} datas omitidas"):
            assert expected in full, f"Texto ausente: {expected}"
        assert "Voltar à apuração" not in full
        for index, page in enumerate(doc, 1):
            assert abs(page.rect.width - 210 * mm) < 2 and abs(page.rect.height - 297 * mm) < 2, f"Página {index} não A4"
            words = page.get_text("words")
            assert words, f"Página {index} vazia"
            for x0, y0, x1, y1, word, *_ in words:
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, f"Margem horizontal página {index}"
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, f"Margem vertical página {index}"
        print(f"PDF real da apuração: {len(doc)} páginas A4, {len(rows)} datas exibidas, {omitted} omitidas e margens físicas conferidas.")


if __name__ == "__main__":
    main()
