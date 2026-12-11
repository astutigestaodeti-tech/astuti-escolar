"""Verifica PDFs reais dos dumps fictícios do AllSchoolPagesOpenTest.

Uso: python3 scripts/qualidade/testar-documentos-a4.py /tmp/telas
Dependências: Playwright, Chromium, PyMuPDF e Pillow. Sem acesso à VPS.
"""
import base64
import io
import mimetypes
import os
import re
import sys
from pathlib import Path
from urllib.parse import unquote, urlsplit

import fitz
from PIL import Image, ImageChops, ImageDraw, ImageStat
from playwright.sync_api import sync_playwright

PT = 72 / 25.4
TOL = 2
ORIGIN = "https://documentos.test"
PUBLIC = Path(__file__).resolve().parents[2] / "public"
REQUIRED = {
    "pareceres_turma_impressao.html",
    "relatorio_secretaria_impressao.html",
    "frequencia_consolidada_impressa.html",
    "frequencia_consolidada_multipagina.html",
    "tce_indicadores_rede_impressao.html",
    "alfabetizacao_indicadores_versionados_escola_a4.html",
    "alfabetizacao_indicadores_versionados_rede_a4.html",
    "rubricas_publicada_a4.html",
    "alimentacao_indicadores_escola_impressao.html",
    "alimentacao_indicadores_rede_impressao.html",
    "busca_ativa_indicadores_escola_impressao.html",
    "busca_ativa_indicadores_rede_impressao.html",
    "educacao_especial_indicadores_escola_impressao.html",
    "educacao_especial_indicadores_rede_impressao.html",
    "equidade_indicadores_rede_impressao.html",
    "equidade_indicadores_escola_impressao.html",
    "equidade_fundeb_rede_impressao.html",
    "tempo_integral_jornada_rede_impressao.html",
    "tempo_integral_jornada_escola_impressao.html",
    "presenca_conferencia_impressao.html",
    "presenca_conferencia_impressao_preenchida.html",
    "presenca_conferencia_rede_impressao.html",
    "presenca_conferencia_2027_impressao.html",
    "cozinha_operacional_cozinha_impressao.html",
    "cozinha_operacional_direcao_impressao.html",
    "boletim_aluno.html",
    "boletim_frequencia_complementar.html",
    "boletim_publicado_multipagina.html",
    "ata_final.html",
    "ata_infantil.html",
    "ata_conselho.html",
    "historico_impresso.html",
    "historico_multipagina.html",
    "declaracao_imprimir.html",
    "declaracao_conclusao_impressao.html",
    "declaracao_frequencia_impressao.html",
    "declaracao_transferencia_impressao.html",
    "busca_ativa_documento.html",
    "busca_ativa_oficio_legal.html",
    "episodios_impressao_vazia.html",
    "episodios_impressao_vencido.html",
    "pei_impressao.html",
    "pei_agendado_impressao.html",
    "estudo-de-caso_impressao.html",
    "estudo-de-caso_agendado_impressao.html",
    "apoio_impressao.html",
    "aee_impressao_prevista.html",
    "aee_impressao_resultados.html",
    "equipe_encaminhamento.html",
    "aluno_imprimir_previa.html",
    "cardapio_versionado_mural.html",
    "cardapio_versionado_ficha_impressao.html",
    "execucao_refeicoes_impressao.html",
    "conteudos_ministrados.html",
    "relatorio_diario.html",
    "relatorio_diario_multipagina.html",
    "apuracao_aulas_multipagina.html",
    "apuracao_aulas_escola_impressao.html",
    "relatorio.html",
}
CONTROLS = "button, form, input, select, textarea, nav, [role=button], .botao, .lateral, .topo, .documento-acoes"
PAGE_NUMBER = re.compile(r"^Página\s+(\d+)\s+de\s+(\d+)$")


def gray(color):
    return color is None or len(color) == 1 or (
        len(color) == 3 and max(color) - min(color) <= 0.015
    )


def thumb(image):
    rgba = image.convert("RGBA")
    return Image.alpha_composite(Image.new("RGBA", rgba.size, "white"), rgba).convert("RGB").resize((32, 32))


def check_pdf(raw, landscape, crest, number_supported, expected):
    with fitz.open(stream=raw, filetype="pdf") as pdf:
        assert len(pdf) > 0, "PDF vazio"
        first = " ".join(pdf[0].get_text().split())
        assert expected[0] in first, "Timbre não saiu no PDF"
        assert expected[1] in first, "Emissão não saiu no PDF"
        for i, page in enumerate(pdf):
            w, h = (297, 210) if landscape else (210, 297)
            assert abs(page.rect.width - w * PT) <= TOL and abs(page.rect.height - h * PT) <= TOL, "Papel não é A4"
            usable = fitz.Rect(30 * PT, 20 * PT, page.rect.width - 20 * PT, page.rect.height - 20 * PT)
            allowed = fitz.Rect(usable.x0 - TOL, usable.y0 - TOL, usable.x1 + TOL, usable.y1 + TOL)
            numbering = []
            for block in page.get_text("dict")["blocks"]:
                if block["type"] != 0:
                    continue
                for line in block["lines"]:
                    text = "".join(span["text"] for span in line["spans"]).strip()
                    rect = fitz.Rect(line["bbox"])
                    match = PAGE_NUMBER.fullmatch(text)
                    if match and rect.y0 >= usable.y1 - TOL:
                        assert tuple(map(int, match.groups())) == (i + 1, len(pdf)), "Paginação incorreta"
                        assert rect.y1 <= page.rect.height and rect.x0 >= allowed.x0 and rect.x1 <= allowed.x1, "Paginação fora da margem"
                        numbering.append(rect)
                    elif text:
                        assert allowed.contains(rect), f"Texto fora da área útil na página {i + 1}"
                    for span in line["spans"]:
                        rgb = ((span["color"] >> 16) & 255, (span["color"] >> 8) & 255, span["color"] & 255)
                        assert max(rgb) - min(rgb) <= 2, "Texto colorido"
            if number_supported:
                assert len(numbering) == 1, f"Paginação ausente na página {i + 1}"
            for path in page.get_drawings():
                assert gray(path.get("color")) and gray(path.get("fill")), "Vetor colorido"
                rect = path["rect"]
                white = path.get("fill") == (1.0, 1.0, 1.0) and path.get("color") is None
                if not rect.is_empty:
                    assert white or allowed.contains(rect), f"Vetor fora da área útil na página {i + 1}"
            # Raster real: inclui imagens e gradientes. Só o brasão identificado
            # pela comparação do conteúdo da imagem é excetuado da cor.
            pix = page.get_pixmap(matrix=fitz.Matrix(2, 2), colorspace=fitz.csRGB, alpha=False)
            image = Image.frombytes("RGB", (pix.width, pix.height), pix.samples)
            color_check = image.copy()
            draw = ImageDraw.Draw(color_check)
            for info in page.get_image_info(xrefs=True):
                rect = fitz.Rect(info["bbox"])
                assert allowed.contains(rect), f"Imagem fora da área útil na página {i + 1}"
                if crest is None or not info["xref"]:
                    continue
                pixmap = fitz.Pixmap(pdf, info["xref"])
                smask = pdf.extract_image(info["xref"]).get("smask", 0)
                if smask:
                    pixmap = fitz.Pixmap(pixmap, fitz.Pixmap(pdf, smask))
                candidate = thumb(Image.open(io.BytesIO(pixmap.tobytes("png"))))
                if max(ImageStat.Stat(ImageChops.difference(candidate, crest)).mean) <= 12:
                    draw.rectangle(tuple(round(v * 2) for v in rect), fill="white")
            r, g, b = color_check.split()
            assert ImageChops.difference(r, g).getextrema()[1] <= 5 and ImageChops.difference(g, b).getextrema()[1] <= 5, "Cor fora do brasão"
            # Inspeção física da tinta. Apenas a paginação comprovada é
            # permitida na margem inferior.
            ink = image.convert("L")
            draw_ink = ImageDraw.Draw(ink)
            for rect in numbering:
                draw_ink.rectangle(tuple(round(v * 2) for v in fitz.Rect(rect.x0 - 1, rect.y0 - 1, rect.x1 + 1, rect.y1 + 1)), fill=255)
            bounds = ImageChops.invert(ink).point(lambda x: 255 if x > 15 else 0).getbbox()
            if bounds is not None:
                assert allowed.contains(fitz.Rect(*(v / 2 for v in bounds))), f"Tinta fora das margens na página {i + 1}"
        return len(pdf)


def check_html(browser, path, html):
    html = html.replace(PUBLIC.as_uri() + "/", ORIGIN + "/assets/")
    html = html.replace("file://" + str(PUBLIC) + "/", ORIGIN + "/assets/")
    page = browser.new_page(viewport={"width": 1440, "height": 900})
    try:
        def serve(route):
            url = urlsplit(route.request.url)
            name = unquote(url.path)
            if url.scheme == "https" and url.netloc == "documentos.test" and name == "/dump":
                route.fulfill(status=200, content_type="text/html; charset=utf-8", body=html)
            elif url.scheme == "https" and url.netloc == "documentos.test" and name.startswith("/assets/"):
                asset = (PUBLIC / name.removeprefix("/assets/")).resolve()
                if asset.is_relative_to(PUBLIC) and asset.is_file():
                    route.fulfill(status=200, content_type=mimetypes.guess_type(asset.name)[0] or "application/octet-stream", path=str(asset))
                else:
                    route.fulfill(status=404)
            else:
                route.abort()

        page.route("**/*", serve)
        page.goto(ORIGIN + "/dump", wait_until="load")
        page.evaluate("document.fonts.ready")
        actions = page.locator(".documento-acoes").locator("a, button")
        assert actions.count() == 2, "Barra deve ter exatamente duas ações"
        assert actions.nth(0).inner_text().strip() == "Voltar"
        assert actions.nth(1).inner_text().strip() == "Imprimir / salvar PDF A4"
        href = actions.nth(0).get_attribute("href")
        assert href and href != "#" and not href.startswith("javascript:"), "Voltar sem rota"
        page.evaluate("() => { window.__prints = 0; window.print = () => window.__prints++; }")
        page.wait_for_function("document.documentElement.dataset.documentoPrintReady === '1'")
        actions.nth(1).click()
        assert page.evaluate("window.__prints") == 1, "Ação de impressão duplicada ou ausente"
        page.emulate_media(media="print")
        assert not page.evaluate("""selector => [...document.querySelectorAll(selector)].some(el =>
            el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden')""", CONTROLS), "Controle visível na impressão"
        assert page.locator(".doc-timbre").first.is_visible(), "Sem timbre"
        assert page.locator(".documento-emissao").is_visible(), "Sem emissão"
        assert page.locator(".doc-rodape").last.is_visible(), "Sem rodapé"
        assert page.locator("thead").evaluate_all("els => els.every(el => getComputedStyle(el).display === 'table-header-group')"), "Cabeçalho não repetido"
        expected = (
            " ".join(page.locator(".doc-timbre-ente").first.inner_text().split()),
            " ".join(page.locator(".documento-emissao").inner_text().split()).split(" · ")[0],
        )
        assert re.search(r"Emitido em \d{2}/\d{2}/\d{4} \d{2}:\d{2}", expected[1]), "Data de emissão inválida"
        assert "Emitido por:" in page.locator(".documento-emissao").inner_text(), "Sem emissor"
        crest = None
        images = page.locator(".doc-timbre-brasao")
        if images.count():
            data = images.first.evaluate("""img => {
                if (!img.complete || !img.naturalWidth) return null;
                const canvas = document.createElement('canvas');
                canvas.width = img.naturalWidth; canvas.height = img.naturalHeight;
                canvas.getContext('2d').drawImage(img, 0, 0);
                return canvas.toDataURL('image/png').split(',')[1];
            }""")
            assert data, "Brasão configurado não carregou"
            crest = thumb(Image.open(io.BytesIO(base64.b64decode(data))))
        authentic = page.locator(".historico-verificacao, .declaracao-rodape").filter(has=page.locator("svg"))
        authenticity_values = []
        if authentic.count():
            assert authentic.count() == 1, "Bloco de autenticidade duplicado"
            assert authentic.locator("svg").is_visible(), "QR invisível"
            for selector in (".historico-numero", ".historico-digest", ".declaracao-url", ".declaracao-verificacao .numero"):
                for value in authentic.locator(selector).all_inner_texts():
                    authenticity_values.append(re.sub(r"\s+", "", value))
        pdf = page.pdf(prefer_css_page_size=True, print_background=True, display_header_footer=False)
        if authenticity_values:
            with fitz.open(stream=pdf, filetype="pdf") as issued:
                all_text = re.sub(r"\s+", "", "".join(p.get_text() for p in issued))
                assert all(value in all_text for value in authenticity_values), "Autenticidade não saiu integralmente no PDF"
        pages = check_pdf(pdf, page.locator("body").evaluate("el => el.classList.contains('documento-paisagem')"), crest,
                          int(browser.version.split(".")[0]) >= 131, expected)
        if path.name == "frequencia_consolidada_multipagina.html":
            assert pages > 1, "A fixture de frequência precisa ocupar várias páginas"
        if page.locator("[data-cozinha-expira]").count():
            # A impressão auditada também deve preservar a remoção de
            # conteúdo quando a página deixa de estar ativa.
            data = page.locator("[data-cozinha-dados]")
            assert data.is_visible(), "Lista da cozinha não foi liberada"
            page.evaluate("window.dispatchEvent(new Event('pagehide'))")
            assert not data.is_visible() and data.inner_text() == "", "Lista persistiu após revogação local"
            assert actions.nth(1).is_disabled(), "Impressão permaneceu habilitada"
            assert page.locator("[data-cozinha-aviso]").is_visible(), "Aviso de expiração ausente"
        print(f"{path.name}: {pages} página(s) A4 OK")
    finally:
        page.close()


def main():
    folder = Path(sys.argv[1] if len(sys.argv) > 1 else "/tmp/telas")
    dumps = [(path, path.read_text(encoding="utf-8")) for path in sorted(folder.glob("*.html"))]
    documents = [(path, html) for path, html in dumps if "data-documento-padrao" in html]
    missing = REQUIRED - {path.name for path, _ in documents}
    assert not missing, f"Dumps obrigatórios ausentes: {', '.join(sorted(missing))}"
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=os.getenv("ASTUTI_CHROMIUM") or None)
        try:
            for path, html in documents:
                check_html(browser, path, html)
        finally:
            browser.close()
    print(f"Documentos A4: {len(documents)} OK")


if __name__ == "__main__":
    main()
