import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

const views = new URL('../../resources/views/', import.meta.url).pathname;

function arquivos(pasta) {
    return readdirSync(pasta).flatMap((nome) => {
        const caminho = join(pasta, nome);
        return statSync(caminho).isDirectory() ? arquivos(caminho) : caminho.endsWith('.blade.php') ? [caminho] : [];
    });
}

// Rótulo oficial do Educacenso, copiado como está no leiaute do INEP.
const permitidos = ["'3' => 'Ciclo(s)'"];

test('telas e relatórios falam português claro: sem "(s)", "no recorte" ou avisos de uso restrito', () => {
    const achados = [];
    for (const arquivo of arquivos(views)) {
        const texto = readFileSync(arquivo, 'utf8');
        texto.split('\n').forEach((linha, i) => {
            if (permitidos.some((p) => linha.includes(p))) return;
            if (/[a-zà-ú]\((s|is|ns|ões)\)|no recorte|Uso institucional restrito|Consulta institucional restrita/.test(linha)) {
                achados.push(`${arquivo.replace(views, '')}:${i + 1}`);
            }
        });
    }
    assert.deepEqual(achados, [], 'Use App\\Support\\Plural::de para singular e plural, e palavras do dia a dia.');
});
