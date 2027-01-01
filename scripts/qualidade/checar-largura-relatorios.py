"""Confere, num navegador de verdade, se alguma tabela de relatório passa da folha A4.

Uso:
  mkdir -p /tmp/telas
  ASTUTI_DUMP_TELAS=/tmp/telas php artisan test --filter=AllSchoolPagesOpenTest
  python3 scripts/qualidade/checar-largura-relatorios.py /tmp/telas [relatorio.md]

Confere todo HTML gravado com dados fictícios:
- relatórios do modelo A4 (data-documento-padrao): na tela, a tabela tem de
  caber dentro da folha desenhada; na impressão, dentro da largura útil da
  folha (retrato 170 mm, paisagem 267 mm, pelas margens do padrão);
- telas com impressão de lista: na impressão, dentro da largura útil.
A orientação vem da regra @page que vale para a página. Sai com código 1 se
alguma tabela passar da folha. Requer Playwright (Python) e um Chrome ou
Chromium: CHROME_PATH aponta o executável; sem ele, usa o Chrome instalado.
Não acessa rede, banco ou VPS: o HTML e os arquivos de public/ são servidos
por interceptação numa origem fictícia.
"""
import glob
import mimetypes
import os
import re
import sys
from pathlib import Path
from urllib.parse import unquote, urlsplit

from playwright.sync_api import sync_playwright

ORIGIN = "https://relatorios.test"
PUBLIC = Path(__file__).resolve().parents[2] / "public"
MM = 96 / 25.4
LARGURA = {"retrato": round(170 * MM), "paisagem": round(267 * MM)}
TOL = 1

ORIENTACAO = r"""
() => {
  const paisagem = new Set(), retrato = new Set();
  let semNome = null;
  const ler = regras => {
    for (const r of regras) {
      if (r instanceof CSSPageRule) {
        const tam = (r.style.getPropertyValue('size') || '').toLowerCase();
        const nome = (r.selectorText || '').trim();
        const deitado = tam.includes('landscape');
        if (!tam) continue;
        if (nome === '') semNome = deitado ? 'paisagem' : 'retrato';
        else (deitado ? paisagem : retrato).add(nome);
      } else if (r.cssRules && (!(r instanceof CSSMediaRule) || r.media.mediaText.includes('print') || r.media.mediaText === '')) {
        ler(r.cssRules);
      }
    }
  };
  for (const folha of document.styleSheets) {
    try { ler(folha.cssRules); } catch (e) { /* folha externa */ }
  }
  for (const el of [document.body, ...document.body.querySelectorAll('main, .documento-papel, .conteudo, .folha')]) {
    const nome = getComputedStyle(el).page;
    if (nome && nome !== 'auto') {
      if (paisagem.has(nome)) return 'paisagem';
      if (retrato.has(nome)) return 'retrato';
    }
  }
  return semNome || 'retrato';
}
"""

MEDIR = r"""
([limite]) => {
  const out = [];
  const visivel = el => {
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0) return false;
    for (let a = el; a; a = a.parentElement) {
      const cs = getComputedStyle(a);
      if (cs.display === 'none' || cs.visibility === 'hidden') return false;
    }
    return true;
  };
  let caixa;
  if (limite === 'folha') {
    const papel = document.querySelector('.documento-papel');
    if (!papel) return out;
    const r = papel.getBoundingClientRect(), cs = getComputedStyle(papel);
    caixa = {esq: r.left + parseFloat(cs.paddingLeft), dir: r.right - parseFloat(cs.paddingRight)};
  } else {
    caixa = {esq: 0, dir: document.documentElement.clientWidth};
  }
  const tabelas = limite === 'folha' ? document.querySelectorAll('.documento-papel table') : document.querySelectorAll('table');
  tabelas.forEach((t, i) => {
    if (!visivel(t) || (t.closest('.so-tela') && limite !== 'folha')) return;
    const r = t.getBoundingClientRect();
    // A tabela e também o texto de cada célula: com largura fixa, o texto
    // sem quebra vaza da coluna e da folha sem a tabela crescer.
    let direita = r.left + Math.max(r.width, t.scrollWidth), vazaColuna = null;
    t.querySelectorAll('th, td').forEach(c => {
      const rc = c.getBoundingClientRect();
      if (rc.width === 0) return;
      direita = Math.max(direita, rc.left + c.scrollWidth);
      if (vazaColuna === null && c.scrollWidth > c.clientWidth + 1 && getComputedStyle(c).overflowX === 'visible') {
        vazaColuna = c.innerText.trim().slice(0, 40);
      }
    });
    const titulo = (t.querySelector('caption')?.innerText || t.closest('section, .folha')?.querySelector('h2, h3')?.innerText || '').trim().slice(0, 50);
    if (direita > caixa.dir + 1 || r.left < caixa.esq - 1) {
      out.push({tabela: i + 1, titulo, passa: Math.round(Math.max(direita - caixa.dir, caixa.esq - r.left))});
    } else if (vazaColuna !== null) {
      out.push({tabela: i + 1, titulo, passa: 0, coluna: vazaColuna});
    }
  });
  return out;
}
"""


def abrir(browser, html, largura):
    # Sem os scripts da tela: a largura vem só do HTML e do CSS, e um script
    # de tela (busca, atalhos) não derruba nem mexe na medida.
    page = browser.new_page(viewport={"width": largura, "height": 900}, java_script_enabled=False)

    def servir(route):
        url = urlsplit(route.request.url)
        nome = unquote(url.path)
        if url.netloc != "relatorios.test":
            route.abort()
        elif nome == "/dump":
            route.fulfill(status=200, content_type="text/html; charset=utf-8", body=html)
        else:
            arquivo = (PUBLIC / nome.removeprefix("/assets/")).resolve()
            if nome.startswith("/assets/") and arquivo.is_relative_to(PUBLIC) and arquivo.is_file():
                route.fulfill(status=200, content_type=mimetypes.guess_type(arquivo.name)[0] or "application/octet-stream", path=str(arquivo))
            else:
                route.fulfill(status=404)

    page.route("**/*", servir)
    page.goto(ORIGIN + "/dump", wait_until="domcontentloaded")
    try:
        page.wait_for_load_state("load", timeout=5000)
    except Exception:
        pass  # um recurso lento não impede a medida: as folhas de estilo já carregaram
    return page


def descrever(onde, r, limite):
    if r.get("coluna") is not None:
        return f"{onde}: tabela {r['tabela']} {r['titulo']!r}, texto {r['coluna']!r} passa da coluna"
    return f"{onde}: tabela {r['tabela']} {r['titulo']!r} passa {r['passa']} px {limite}"


def medir(browser, html, documento):
    problemas = []
    page = abrir(browser, html, 1440)
    try:
        page.emulate_media(media="print")
        orientacao = page.evaluate(ORIENTACAO)
        page.emulate_media(media="screen")
        if documento:
            for r in page.evaluate(MEDIR, ["folha"]):
                problemas.append(descrever("tela", r, "da folha"))
        page.set_viewport_size({"width": LARGURA[orientacao], "height": 900})
        page.emulate_media(media="print")
        for r in page.evaluate(MEDIR, ["pagina"]):
            problemas.append(descrever(f"impressão {orientacao}", r, "da largura útil"))
    finally:
        page.close()
    return orientacao, problemas


def main():
    pasta = sys.argv[1] if len(sys.argv) > 1 else "/tmp/telas"
    saida = sys.argv[2] if len(sys.argv) > 2 else None
    chrome = os.environ.get("CHROME_PATH")
    args = [a for a in os.environ.get("CHROME_ARGS", "").split() if a]
    linhas, falhas, conferidos, sem_medida = [], 0, 0, 0
    with sync_playwright() as p:
        def lancar():
            return p.chromium.launch(executable_path=chrome, args=args) if chrome else p.chromium.launch(channel="chrome", args=args)

        browser = lancar()
        for caminho in sorted(glob.glob(pasta.rstrip("/") + "/*.html")):
            nome = Path(caminho).stem
            html = Path(caminho).read_text(encoding="utf-8")
            documento = "data-documento-padrao" in html
            lista = "impressao-municipal-comum" in html and "<table" in html
            if not (documento or lista):
                continue
            # O dump aponta public/ com file://, de onde o teste rodou.
            html = re.sub(r"file://[^\"'\s]*?/public/", ORIGIN + "/assets/", html)
            html = re.sub(r"https?://localhost(:\d+)?/(css|js|img|images|fonts|favicon)", ORIGIN + r"/assets/\2", html)
            conferidos += 1
            print(f"... {nome}", file=sys.stderr, flush=True)
            orientacao, problemas, caiu = "-", [], False
            for tentativa in (1, 2):
                try:
                    orientacao, problemas = medir(browser, html, documento)
                    break
                except Exception:
                    # Navegador caiu: abre outro e mede de novo, uma vez.
                    try:
                        browser.close()
                    except Exception:
                        pass
                    browser = lancar()
                    caiu = tentativa == 2
            if caiu:
                sem_medida += 1
                tipo = "relatório A4" if documento else "lista impressa"
                linhas.append(f"| {nome} | {tipo} | - | não medido: o navegador fechou ao abrir a página |")
                print(f"aviso {nome}: o navegador fechou ao abrir a página; não medido")
                continue
            tipo = "relatório A4" if documento else "lista impressa"
            if problemas:
                falhas += 1
                linhas.append(f"| {nome} | {tipo} | {orientacao} | FALHA: {'; '.join(problemas)} |")
                print(f"FALHA {nome} ({tipo}, {orientacao}): " + "; ".join(problemas))
            else:
                linhas.append(f"| {nome} | {tipo} | {orientacao} | cabe na folha |")
                print(f"ok    {nome} ({tipo}, {orientacao})")
        browser.close()
    resumo = f"Conferidos: {conferidos}. Com tabela fora da folha: {falhas}. Não medidos: {sem_medida}."
    print(resumo)
    if saida:
        Path(saida).write_text("## Largura das tabelas nos relatórios\n\n" + resumo + "\n\n| Arquivo | Tipo | Folha | Resultado |\n|---|---|---|---|\n" + "\n".join(linhas) + "\n", encoding="utf-8")
    sys.exit(1 if falhas or conferidos == sem_medida else 0)


if __name__ == "__main__":
    main()
