from pathlib import Path
import sys
from playwright.sync_api import sync_playwright

folder = Path(sys.argv[1]).resolve()
with sync_playwright() as p:
    browser = p.chromium.launch()
    for width in (1440, 390):
        page = browser.new_page(viewport={"width": width, "height": 900})
        page.goto((folder / "restricoes_ativas.html").as_uri())
        # Verifica controles da gestão, rótulos acessíveis e percurso de teclado.
        main = page.locator(".folha form")
        assert main.count() >= 4
        controls = page.locator(".folha form select, .folha form input[type=checkbox], .folha form button")
        assert controls.count() >= 10
        assert controls.evaluate_all("""els => els.every(e => e.tagName === 'BUTTON' ?
            !!e.textContent.trim() : e.labels && Array.from(e.labels).some(l => l.textContent.trim()))""")
        first = controls.first
        first.focus()
        seen = set()
        for _ in range(200):
            key = page.evaluate("""() => {
                const e = document.activeElement;
                return [...document.querySelectorAll('.folha form select, .folha form input[type=checkbox], .folha form button')].indexOf(e);
            }""")
            if key >= 0:
                seen.add(key)
            if len(seen) == controls.count():
                break
            page.keyboard.press("Tab")
        assert len(seen) == controls.count(), f"Teclado {width}: {len(seen)}/{controls.count()}"
        print(f"OK teclado {width}: {len(seen)} controles alcançáveis e rotulados")
        page.close()
    page = browser.new_page(viewport={"width": 1440, "height": 900})
    page.goto((folder / "impressao_restrita.html").as_uri())
    page.emulate_media(media="print")
    assert page.locator(".ficha-print-papel").inner_text().find("Esta ficha não autoriza a entrega.") >= 0
    assert "Pessoa impedida" not in page.locator(".ficha-print-papel").inner_text()
    pdf = page.pdf(format="A4", prefer_css_page_size=True)
    assert pdf.startswith(b"%PDF-")
    print("OK prévia de impressão A4 gerada; aviso de conferência presente")
    page.close()
    browser.close()
