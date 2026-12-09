"""Verifica a navegação no HTML real gerado por AllSchoolPagesOpenTest."""
import sys
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

pasta = Path(sys.argv[1] if len(sys.argv) > 1 else "/tmp/telas")
with sync_playwright() as p:
    browser = p.chromium.launch()
    for width in (1440, 390):
        for nome in ("navegacao_rede", "navegacao_escola", "navegacao_professor", "navegacao_cozinha", "navegacao_rt", "navegacao_qt"):
            arquivo = pasta / (nome + ".html")
            assert arquivo.is_file(), f"Dump ausente: {arquivo}"
            page = browser.new_page(viewport={"width": width, "height": 900})
            page.goto(arquivo.resolve().as_uri())
            opener = page.locator("[data-nav-search-open]")
            expect(opener).to_be_visible()
            toggle = page.locator("[data-nav-toggle]")
            if width == 390 and toggle.count():
                expect(toggle).to_have_attribute("aria-expanded", "false")
                expect(page.locator("#menu-principal")).to_be_hidden()
                toggle.click()
                expect(toggle).to_have_attribute("aria-expanded", "true")
                expect(page.locator("#menu-principal")).to_be_visible()
                toggle.click()
            opener.focus()
            page.keyboard.press("Control+k")
            dialog = page.locator("[data-nav-search]")
            query = page.locator("[data-nav-query]")
            expect(dialog).to_be_visible()
            expect(query).to_be_focused()
            if nome == "navegacao_escola":
                query.fill("matrículas")
                links = dialog.locator("li:not([hidden]) a")
                com_acento = links.evaluate_all("(links) => links.map(a => a.href)")
                assert com_acento
                query.fill("matriculas")
                assert com_acento == links.evaluate_all("(links) => links.map(a => a.href)")
            query.fill("funcao_inexistente_xyz")
            expect(page.locator("[data-nav-status]")).to_have_text("Nenhuma função encontrada.")
            query.fill("")
            page.keyboard.press("ArrowDown")
            expect(dialog.locator("li:not([hidden]) a").first).to_be_focused()
            page.keyboard.press("Escape")
            expect(dialog).to_be_hidden()
            expect(opener).to_be_focused()
            page.keyboard.press("/")
            expect(query).to_be_focused()
            page.keyboard.press("/")
            expect(query).to_have_value("/")
            page.keyboard.press("Escape")
            page.emulate_media(media="print")
            expect(opener).to_be_hidden()
            page.close()
            print(f"{nome}: {width}px OK")
    browser.close()
print("Navegação por teclado, busca e menu responsivo: OK")
