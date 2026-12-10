"""Verifica a navegação no HTML real gerado por AllSchoolPagesOpenTest."""
import json
import mimetypes
import sys
from pathlib import Path
from urllib.parse import unquote, urlsplit
from playwright.sync_api import sync_playwright, expect

pasta = Path(sys.argv[1] if len(sys.argv) > 1 else "/tmp/telas")
public = Path(__file__).resolve().parents[2] / "public"
origin = "https://navegacao.test"
with sync_playwright() as p:
    browser = p.chromium.launch()
    for width in (1440, 390):
        for nome in ("navegacao_rede", "navegacao_escola", "navegacao_professor", "navegacao_cozinha", "navegacao_rt", "navegacao_qt"):
            arquivo = pasta / (nome + ".html")
            assert arquivo.is_file(), f"Dump ausente: {arquivo}"
            page = browser.new_page(viewport={"width": width, "height": 900})
            fixture = pasta / (nome + ".json")
            assert fixture.is_file(), f"Resposta JSON fictícia ausente: {fixture}"
            counts = json.loads(fixture.read_text(encoding="utf-8"))
            assert isinstance(counts, dict)
            assert all(type(n) is int and n > 0 for n in counts.values())
            html = arquivo.read_text(encoding="utf-8")
            # Origem HTTP fictícia no Playwright, sem rede externa. Os
            # assets são os reais do checkout e o JSON veio do Laravel.
            html = html.replace("file://" + str(public) + "/", origin + "/assets/")
            html = html.replace(public.as_uri() + "/", origin + "/assets/")
            requests = []

            def responder(route):
                path = unquote(urlsplit(route.request.url).path)
                if path == "/dump":
                    route.fulfill(status=200, content_type="text/html; charset=utf-8", body=html)
                elif path.startswith("/assets/"):
                    asset = (public / path.removeprefix("/assets/")).resolve()
                    if asset.is_relative_to(public) and asset.is_file():
                        route.fulfill(status=200, content_type=mimetypes.guess_type(asset.name)[0] or "application/octet-stream", path=str(asset))
                    else:
                        route.fulfill(status=404)
                elif path.endswith("/navegacao/contadores"):
                    requests.append(path)
                    assert route.request.method == "GET"
                    assert route.request.headers.get("accept") == "application/json"
                    route.fulfill(status=200, content_type="application/json", body=json.dumps(counts))
                else:
                    route.abort()

            page.route("**/*", responder)
            if "data-nav-count-url=" in html:
                with page.expect_response(lambda response: response.url.endswith("/navegacao/contadores")):
                    page.goto(origin + "/dump")
            else:
                page.goto(origin + "/dump")
            opener = page.locator("[data-nav-search-open]")
            expect(opener).to_be_visible()
            toggle = page.locator("[data-nav-toggle]")
            if width == 390 and toggle.count():
                expect(toggle).to_have_attribute("aria-expanded", "false")
                expect(page.locator("#menu-principal")).to_be_hidden()
                toggle.click()
                expect(toggle).to_have_attribute("aria-expanded", "true")
                expect(page.locator("#menu-principal")).to_be_visible()
            compact = page.locator(".nav-compacta-grupo")
            if compact.count():
                compact.locator("summary").first.click()
            menu = page.locator("#menu-principal")
            expect(menu).to_be_visible()
            if menu.get_attribute("data-nav-count-url") is not None:
                # A espera pelo estado positivo comprova a carga assíncrona,
                # não a simples presença do marcador no HTML inicial.
                if nome in ("navegacao_escola", "navegacao_cozinha", "navegacao_rt", "navegacao_qt"):
                    assert counts.get("refeicoes", 0) > 0, (nome, counts)
                for slot in menu.locator("[data-nav-item-count]").all():
                    key = slot.get_attribute("data-nav-count-slot")
                    if key in counts:
                        expect(slot).to_have_text(str(counts[key]))
                        expect(slot).not_to_have_attribute("hidden", "")
                        expect(slot).to_have_attribute("aria-label", slot.get_attribute("data-nav-count-label") + ": " + str(counts[key]))
                    else:
                        expect(slot).to_have_attribute("hidden", "")
                        expect(slot).to_have_text("")
                # A requisição é única, mesmo com reabertura dos grupos.
                assert len(requests) == 1, requests
            else:
                assert not requests
                expect(menu.locator("[data-nav-count-slot]")).to_have_count(0)
            for group in menu.locator("details.nav-grupo").all():
                assert group.locator(":scope > a.menu-item, :scope > form > button.menu-item").count() > 1
                count = group.locator("[data-nav-group-count]")
                numbers = group.locator("[data-nav-item-count]:not([hidden])").all_text_contents()
                if numbers:
                    total = sum(int(n) for n in numbers)
                    expect(count).to_have_text(str(total))
                    expect(count).to_have_attribute("aria-label", f"{total} " + ("pendência" if total == 1 else "pendências"))
                    if group.get_attribute("open") is not None:
                        group.locator("summary").click()
                    expect(count).to_be_visible()
                    group.locator("summary").click()
                    expect(count).to_be_hidden()
                    group.locator("summary").click()
                    expect(count).to_be_visible()
                else:
                    for slot in count.all():
                        expect(slot).to_have_attribute("hidden", "")
                        expect(slot).to_have_text("")
            if nome == "navegacao_rede":
                expect(menu.locator('a[data-nav-direct="Início"][data-nav-route="network.panel.index"]')).to_be_visible()
                expect(menu.locator('a[data-nav-direct="Escolas"][data-nav-route="schools.index"]')).to_be_visible()
                expect(menu.locator("[data-nav-school-switch]")).to_have_count(0)
            if nome in ("navegacao_escola", "navegacao_cozinha"):
                expect(menu.locator("#nav-contexto-titulo")).to_have_text("Unidade A")
                switch = menu.locator(".nav-contexto > a[data-nav-school-switch]")
                expect(switch).to_have_text("Trocar de escola")
                route = "schools.index" if nome == "navegacao_escola" else "meals.operational.units"
                expect(switch).to_have_attribute("data-nav-route", route)
                expect(menu.locator(f'a[data-nav-route="{route}"]')).to_have_count(1)
                if nome == "navegacao_cozinha":
                    expect(menu.locator('a[data-nav-route="schools.index"]')).to_have_count(0)
            if width == 390 and toggle.count():
                toggle.click()
                expect(menu).to_be_hidden()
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
                enrollment = dialog.locator('[data-nav-result]:has(a[data-nav-search-route="school.enrollments.index"])')
                expect(enrollment.locator("[data-nav-match]")).to_be_hidden()
                for term in ("transferência", "transferencia", "matriculas transferencia"):
                    query.fill(term)
                    expect(enrollment).to_be_visible()
                    expect(enrollment.locator("[data-nav-match]")).to_have_text("Sinônimo: transferência")
                query.fill("matrículas")
                expect(enrollment.locator("[data-nav-match]")).to_be_hidden()
                query.fill("transferência")
                expect(enrollment.locator("[data-nav-match]")).to_be_visible()
                query.fill("")
                expect(enrollment.locator("[data-nav-match]")).to_be_hidden()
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
            assert len(requests) <= 1, requests
            page.emulate_media(media="print")
            expect(opener).to_be_hidden()
            if nome == "navegacao_escola":
                page.emulate_media(media="screen")
                page.route("**/navegacao/contadores", lambda route: route.fulfill(status=503, body=""))
                with page.expect_response(lambda response: response.url.endswith("/navegacao/contadores")):
                    page.reload()
                for slot in page.locator("[data-nav-count-slot]").all():
                    expect(slot).to_have_attribute("hidden", "")
                    expect(slot).to_have_text("")
                opener.click()
                expect(query).to_be_focused()
                page.keyboard.press("Escape")
            page.close()
            print(f"{nome}: {width}px OK")
    browser.close()
print("Navegação por teclado, busca e menu responsivo: OK")
