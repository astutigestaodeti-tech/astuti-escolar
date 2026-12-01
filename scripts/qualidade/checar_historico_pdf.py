"""Prova física da via longa emitida no teste de layout, sem dados reais."""
from pathlib import Path
import sys

import fitz
from playwright.sync_api import sync_playwright


def check_transcript(source: Path, target: Path):
    assert source.is_file(), source
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 900})
        page.goto(source.as_uri(), wait_until="load")
        page.evaluate("document.fonts.ready")
        page.emulate_media(media="print")
        backgrounds = page.evaluate("""() => ({
            html: getComputedStyle(document.documentElement).backgroundColor,
            body: getComputedStyle(document.body).backgroundColor
        })""")
        assert backgrounds == {"html": "rgb(255, 255, 255)", "body": "rgb(255, 255, 255)"}, (
            f"Fundo da impressão não é branco: {backgrounds}"
        )
        qr = page.locator(".historico-qr svg")
        assert qr.count() == 1 and qr.is_visible(), "QR ausente na via impressa"
        box = qr.bounding_box()
        assert box and min(box["width"], box["height"]) >= 75, "QR pequeno demais"
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        assert 1 <= len(doc) <= 2, f"Histórico de nove anos deve ocupar no máximo duas páginas: {len(doc)}"
        first = " ".join(doc[0].get_text().split())
        assert "Componentes curriculares" in first, "Primeira página sem quadro curricular"
        for number in range(1, 13):
            assert f"Componente {number:02d}" in first, f"Quadro não coube na primeira página: componente {number:02d}"
        for year in range(2017, 2026):
            assert str(year) in first, f"Ano {year} ausente do quadro da primeira página"
        normalized = " ".join(" ".join(page.get_text() for page in doc).split())
        for marker in ("Carga horária total anual", "Frequência", "Resultado",
                       "Estabelecimentos de ensino por ano", "01/02/2020 a 01/06/2020",
                       "escala original 0 a 20", "Equivalência: 8,0", "DOC-FICTICIO", "FC: frequência complementar", "85,0%", "Não informado"):
            assert marker in normalized, f"Informação ausente: {marker}"
        for marker in ("Escola Fictícia Aurora", "Escola Fictícia Horizonte", "Escola Fictícia Esperança",
                       "Diretora Fictícia de Almeida", "Secretário Fictício de Oliveira",
                       "Direção escolar", "Secretaria escolar", "BCDEFG2345",
                       "Retificação da versão 1", "Ato fictício nº 01/2026"):
            assert marker in normalized, f"Texto ausente: {marker}"
        assert "Retificar via emitida" not in normalized and "Voltar ao histórico" not in normalized
        signature_pages = []
        qr_pages = []
        for index, page in enumerate(doc, 1):
            # O histórico já adota A4 paisagem; preserva a orientação.
            assert abs(page.rect.width - 297 * mm) < 2 and abs(page.rect.height - 210 * mm) < 2, f"Página {index} não A4 paisagem"
            words = page.get_text("words")
            assert words, f"Página {index} vazia"
            for x0, y0, x1, y1, word, *_ in words:
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, f"Margem horizontal página {index}: {word}"
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, f"Margem vertical página {index}: {word}"
            text = " ".join(page.get_text().split())
            if "Diretora Fictícia de Almeida" in text or "Secretário Fictício de Oliveira" in text:
                assert "Diretora Fictícia de Almeida" in text and "Secretário Fictício de Oliveira" in text, "Assinaturas separadas"
                signature_pages.append(index)
            if "BCDEFG2345" in text:
                # Verifica o QR vetorial no PDF, não só no DOM. Cada módulo
                # escuro tem contorno próprio; a união deve caber nas margens.
                drawings = [d["rect"] for d in page.get_drawings()
                            if d.get("fill") is not None and max(d["fill"]) < 0.2
                            and 40 <= d["rect"].width <= 70 and 40 <= d["rect"].height <= 70
                            and abs(d["rect"].width - d["rect"].height) < 2]
                assert drawings, "QR vetorial ausente"
                for rect in drawings:
                    assert rect.x0 >= 30 * mm - 2.5 and rect.x1 <= page.rect.width - 20 * mm + 2.5
                    assert rect.y0 >= 20 * mm - 2.5 and rect.y1 <= page.rect.height - 20 * mm + 2.5
                qr_pages.append(index)
        assert len(signature_pages) == 1, "Assinaturas ausentes ou repetidas"
        assert signature_pages == qr_pages, "Assinaturas e autenticidade devem ficar juntas"
        for page in doc:
            for drawing in page.get_drawings():
                color = drawing.get("fill")
                rect = drawing["rect"]
                if color is not None and max(color) - min(color) < 0.05 and 0.1 < max(color) < 0.99:
                    assert rect.get_area() < page.rect.get_area() * 0.18, "Bloco cinza de fundo no impresso"
        print(f"PDF real histórico: {len(doc)} páginas A4 paisagem, quadro de 9 anos e 12 componentes na primeira página, 3 escolas, transferência, assinaturas e código juntos; margens físicas conferidas.")


def check_legacy(source: Path, target: Path):
    assert source.is_file(), source
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={"width": 1440, "height": 900})
        page.goto(source.as_uri(), wait_until="load")
        page.evaluate("document.fonts.ready")
        page.emulate_media(media="print")
        assert page.locator(".historico-qr svg").count() == 1
        page.pdf(path=str(target), prefer_css_page_size=True, print_background=True)
        browser.close()
    mm = 72 / 25.4
    with fitz.open(target) as doc:
        normalized = " ".join(" ".join(page.get_text() for page in doc).split())
        for marker in ("ABCDEF2345", "Matemática: 8,0", "DOCUMENTO SUBSTITUÍDO"):
            assert marker in normalized, f"Via legada sem {marker}"
        assert "Quadro curricular do histórico" not in normalized
        assert "FC: frequência complementar" not in normalized
        for page in doc:
            assert abs(page.rect.width - 297 * mm) < 2 and abs(page.rect.height - 210 * mm) < 2
            for x0, y0, x1, y1, word, *_ in page.get_text("words"):
                assert x0 >= 30 * mm - 2.5 and x1 <= page.rect.width - 20 * mm + 2.5, word
                assert y0 >= 20 * mm - 2.5 and y1 <= page.rect.height - 20 * mm + 2.5, word
        print(f"PDF real histórico legado: {len(doc)} páginas A4 paisagem, código, conteúdo e estado preservados.")


if __name__ == "__main__":
    source = Path(sys.argv[1]).resolve()
    target = Path(sys.argv[2]).resolve()
    check_transcript(source, target)
    check_legacy(source.with_name("historico_impresso.html"), target.with_name("historico-legado-ficticio.pdf"))
