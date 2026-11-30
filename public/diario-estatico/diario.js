import {Vault, IdleGuard, openStore, validPin, todayIn, createOperation, acceptReceipt} from './cofre.js';

const byId = id => document.getElementById(id);
const panel = byId('diario-aparelhos');
const root = byId('diario-offline');
const home = location.pathname.match(/^\/m\/[a-z0-9-]+\/diario\/?$/)?.[0].replace(/\/$/, '');
const form = byId('diario-habilitar');
const submit = form?.querySelector('button[type=submit]');
const owner = root?.dataset.owner ?? null;
const isOnlinePage = Boolean(panel && owner);
let vault = null;
let meta = null;
let busy = false;
let leaving = false;
let notice = '';
let controller = null;
let releaseTab = null;
let devices = null;

function el(tag, content = '', className = '') {
    const node = document.createElement(tag);
    node.textContent = content;
    if (className) node.className = className;
    return node;
}
function button(text, action, disabled = false) {
    const node = el('button', text, 'botao secundario');
    node.type = 'button';
    node.disabled = disabled;
    node.addEventListener('click', action);
    return node;
}
const formatDate = value => value ? new Date(value).toLocaleString('pt-BR') : 'Ainda não sincronizado';
const pending = () => meta?.pending ?? 0;
const expired = state => !Number.isFinite(Date.parse(state.device.validUntil)) || Date.now() >= Date.parse(state.device.validUntil);
const receiptLabels = {applied: 'Aplicada', review: 'Entregue para conferência', refused: 'Recusada'};
const reasonLabels = {
    recorded: 'Chamada registrada.',
    roster_conflict: 'A lista de matrículas divergiu.',
    version_conflict: 'A chamada foi alterada no servidor.',
    invalid_capture: 'Data ou horário de captura inválido.',
    attendance_invalid: 'Chamada fora das regras escolares.',
    access_denied: 'Acesso não autorizado.',
};

const idle = new IdleGuard(() => lock('Aparelho bloqueado por inatividade.'));
function lock(message = '') {
    controller?.abort();
    vault?.lock();
    idle.stop();
    if (form) {
        form.elements.pin.value = '';
        form.elements.pin_confirmation.value = '';
    }
    notice = message;
    render();
}
function navigate(url) {
    leaving = true; // login/2FA é retomada do envio, não descarte.
    lock();
    location.assign(url);
}
function authentication(status) {
    notice = 'Entre novamente e confirme o segundo fator. As chamadas pendentes foram preservadas.';
    navigate(status === 403 ? home + '/reconfirmar' : home);
}
async function request(url, options = {}) {
    if (!isOnlinePage) throw new Error('Reconecte-se e entre no diário para enviar.');
    const target = new URL(url, location.origin);
    if (target.origin !== location.origin || !target.pathname.startsWith(home.replace(/\/diario$/, '/') )) {
        throw new Error('Destino fora do município.');
    }
    const response = await fetch(target.href, {
        ...options, credentials: 'same-origin', cache: 'no-store', redirect: 'manual',
        signal: controller?.signal,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': form.elements._token.value,
            ...options.headers,
        },
    });
    if (response.type === 'opaqueredirect' || response.status === 401 || response.status === 419) {
        authentication(response.status);
        return null;
    }
    const json = (response.headers.get('content-type') || '').includes('application/json')
        ? await response.json() : null;
    return {response, json};
}
async function refreshMeta() {
    meta = await vault.store.read();
}
async function run(task) {
    if (busy || !vault) return;
    busy = true;
    controller = new AbortController();
    updateControls();
    try {
        await task();
    } catch (error) {
        if (error.name !== 'AbortError' && !leaving) notice = 'Não foi possível concluir. Confira a conexão, a autorização e tente novamente. Pendências não confirmadas foram preservadas.';
    } finally {
        try { await refreshMeta(); } catch { notice = 'Não foi possível consultar o armazenamento local.'; }
        busy = false;
        controller = null;
        render();
    }
}
function updateControls() {
    if (submit) submit.disabled = !vault || busy || Boolean(meta) || !navigator.onLine;
    for (const node of document.querySelectorAll('[data-baixar-turma]')) {
        node.disabled = !vault?.state || busy || !navigator.onLine || expired(vault.state);
    }
}
function render() {
    if (!root) return;
    root.replaceChildren();
    root.append(el('p', notice, 'nota'));
    root.lastChild.setAttribute('role', 'status');
    const count = el('p', 'Operações pendentes: ' + pending());
    count.id = 'diario-pendencias';
    count.setAttribute('aria-live', 'polite');
    root.append(count);
    updateControls();
    if (!vault) return;
    if (!meta) {
        root.append(el('p', isOnlinePage ? 'Habilite este aparelho abaixo para iniciar.' : 'Nenhum aparelho preparado neste navegador. Entre no diário com internet.'));
        return;
    }
    const state = vault.state;
    if (!state) {
        root.append(el('p', 'Digite seu PIN. Após cinco PINs incorretos consecutivos, os dados locais serão apagados, inclusive chamadas não enviadas.'));
        const label = el('label', 'PIN de seis dígitos');
        const pin = document.createElement('input');
        pin.type = 'password';
        pin.inputMode = 'numeric';
        pin.autocomplete = 'off';
        pin.maxLength = 6;
        pin.pattern = '[0-9]{6}';
        pin.required = true;
        pin.id = 'diario-desbloquear-pin';
        label.append(pin);
        const unlock = button('Desbloquear', () => run(async () => {
            const value = pin.value;
            pin.value = '';
            const result = await vault.unlock(value, owner);
            if (result === 'ok') {
                if (expired(vault.state) && (!isOnlinePage || !navigator.onLine)) {
                    lock('Autorização vencida. Entre no diário com internet para verificar as pendências.');
                    return;
                }
                idle.touch();
                notice = 'Aparelho desbloqueado.';
                if (isOnlinePage && navigator.onLine) await checkDevice();
            } else if (result === 'erased') {
                notice = 'Cinco PINs incorretos: dados locais apagados. As pendências não enviadas foram perdidas. Revogue o aparelho antigo quando estiver online.';
            } else if (result === 'owner') {
                notice = 'Este aparelho pertence a outra conta. Entre com o professor que o habilitou.';
            } else if (result === 'wrong') {
                const record = await vault.store.read();
                notice = 'PIN incorreto. Restam ' + (5 - (record?.failures ?? 5)) + ' tentativas antes da limpeza.';
            } else notice = 'Informe um PIN válido de seis dígitos.';
        }), busy);
        pin.addEventListener('keydown', event => {
            if (event.key === 'Enter') { event.preventDefault(); unlock.click(); }
        });
        root.append(label, unlock);
        return;
    }
    const isExpired = expired(state);
    root.append(el('p', 'Validade da autorização: ' + formatDate(state.device.validUntil)));
    if (isExpired) root.append(el('p', 'Autorização vencida. Não é possível fazer novas chamadas. Conecte-se para verificar a situação das pendências.'));
    root.append(button('Bloquear aparelho', () => lock('Aparelho bloqueado.'), busy));
    if (state.queue.length) {
        root.append(el('p', 'Se a sessão vencer, entre novamente, confirme o segundo fator e toque em Sincronizar pendências.'));
        root.append(button(isOnlinePage ? 'Sincronizar pendências' : 'Entrar para sincronizar', () => {
            if (!isOnlinePage) navigate(home);
            else run(sync);
        }, busy || !navigator.onLine));
    }
    const queue = el('div', '', 'offline-lista');
    for (const operation of state.queue) {
        const roster = state.rosters.find(item => item.class.id === operation.classId);
        queue.append(el('p', (roster?.class.name ?? 'Turma') + ' | ' + operation.date + ' | Pendente', 'offline-item'));
    }
    for (const receipt of state.receipts) {
        const roster = state.rosters.find(item => item.class.id === receipt.classId);
        queue.append(el('p', (roster?.class.name ?? 'Turma') + ' | ' + receipt.date + ' | ' +
            receiptLabels[receipt.status] + ' | ' + (reasonLabels[receipt.code] ?? 'Consulte a direção.') +
            ' | Recibo: ' + receipt.id, 'offline-item'));
    }
    root.append(queue);
    if (!state.rosters.length) root.append(el('p', 'Nenhuma turma baixada. Desbloqueie e use Baixar turma enquanto estiver online.'));
    if (isExpired) return;
    for (const roster of state.rosters) {
        const item = el('article', '', 'offline-item');
        item.append(el('h3', roster.class.name), el('p', roster.school.name));
        const day = roster.days.find(d => d.date === todayIn(roster.timezone));
        const already = state.queue.concat(state.receipts).some(op => op.classId === roster.class.id && op.date === day?.date);
        if (!day?.school_day || day.closed || !day.students.length) {
            item.append(el('p', 'Não há chamada disponível para hoje.'));
        } else if (already) {
            item.append(el('p', 'Chamada já registrada neste aparelho. Confira a fila e os recibos.'));
        } else {
            item.append(button('Fazer chamada de hoje', () => renderAttendance(item, roster, day), busy));
        }
        root.append(item);
    }
}
function renderAttendance(item, roster, day) {
    if (busy || !vault.state || idle.check()) return;
    const capture = document.createElement('form');
    capture.id = 'diario-captura';
    const selects = [];
    for (const student of day.students) {
        const label = el('label', student.name);
        const select = document.createElement('select');
        select.required = true;
        for (const [value, name] of [['', 'Selecione'], ['present', 'Presente'], ['absent', 'Falta'], ['justified', 'Justificada']]) {
            const option = el('option', name);
            option.value = value;
            select.append(option);
        }
        label.append(select);
        capture.append(label);
        selects.push([student.id, select]);
    }
    const save = el('button', 'Guardar chamada no aparelho', 'botao');
    save.type = 'submit';
    capture.append(save, button('Cancelar', render));
    capture.addEventListener('submit', event => {
        event.preventDefault();
        if (!vault.state || idle.check()) return;
        const marks = Object.fromEntries(selects.map(([id, select]) => [id, select.value]));
        run(async () => {
            const state = vault.state;
            const operation = createOperation(state, roster, marks);
            await vault.save({...state, queue: [...state.queue, operation]});
            notice = 'Chamada guardada. Sincronize quando houver conexão.';
        });
    });
    // Somente uma chamada aberta, nunca dois formulários concorrentes.
    document.querySelector('#diario-captura')?.remove();
    item.append(capture);
}
async function checkDevice() {
    const state = vault.state;
    if (!state || !isOnlinePage) return;
    const result = await request(panel.dataset.endpoint);
    if (!result || !vault.state) return;
    if (result.response.status === 403) { authentication(403); return; }
    if (!result.response.ok || !Array.isArray(result.json?.devices)) return;
    devices = result.json.devices;
    showDevices();
    if (devices.some(device => device.id === state.device.id && device.revoked_at)) {
        await vault.erase();
        idle.stop();
        notice = 'Aparelho revogado. Dados locais removidos; pendências não entregues foram perdidas.';
    }
}
async function sync() {
    await checkDevice();
    while (vault.state?.queue.length && !leaving) {
        const state = vault.state;
        const operation = state.queue[0];
        const endpoint = home.replace(/\/diario$/, '') + '/escolas/' + encodeURIComponent(operation.schoolId) +
            '/turmas/' + encodeURIComponent(operation.classId) + '/chamada/sincronizar';
        const result = await request(endpoint, {method: 'POST', headers: {'X-Astuti-Device-Key': state.device.key},
            body: JSON.stringify(operation.payload)});
        if (!result || !vault.state) return;
        const next = acceptReceipt(state, operation, result.json, result.response.status);
        if (!next) {
            if (result.response.status === 403) {
                // Sem recibo não é possível distinguir 2FA de autorização
                // inválida. A fila permanece; confirmação é explícita.
                if (expired(state)) {
                    notice = 'Autorização vencida; a operação não recebeu recibo. Procure a direção.';
                    return;
                }
                authentication(403);
                return;
            }
            notice = 'Servidor não confirmou a operação. A fila foi preservada.';
            return;
        }
        await vault.save(next);
        await refreshMeta();
        render();
    }
    if (vault.state && !vault.state.queue.length) notice = 'Envio concluído. Confira os recibos de cada operação.';
}
async function download(endpoint) {
    const state = vault.state;
    if (!state || expired(state)) return;
    const result = await request(endpoint + '?device_id=' + encodeURIComponent(state.device.id), {
        headers: {'X-Astuti-Device-Key': state.device.key},
    });
    if (!result || !vault.state) return;
    if (result.response.status === 403) {
        notice = 'Não foi possível baixar esta turma. Verifique sua atribuição, o aparelho e o segundo fator.';
        return;
    }
    if (!result.response.ok || !result.json) throw new Error('Lista indisponível');
    const data = result.json;
    // DTO fechado também no cliente. Campos adicionados futuramente à API
    // não passam automaticamente para o armazenamento do aparelho.
    const roster = {
        school: {id: data.school.id, name: data.school.name},
        class: {id: data.class.id, name: data.class.name},
        timezone: data.timezone, valid_until: data.valid_until,
        days: data.days.map(day => ({
            date: day.date, school_day: day.school_day, closed: day.closed, version: day.version,
            students: day.students.map(student => ({id: student.id, name: student.name})),
        })),
    };
    await vault.save({...state, rosters: [...state.rosters.filter(item => item.class.id !== roster.class.id), roster]});
    notice = 'Turma preparada para a chamada offline.';
}
function showDevices() {
    if (!panel || !devices) return;
    const list = byId('diario-lista-aparelhos');
    list.replaceChildren();
    if (!devices.length) list.append(el('p', 'Nenhum aparelho habilitado.'));
    for (const device of devices) {
        const item = el('article', '', 'diario-item');
        const info = el('div');
        const state = device.revoked_at ? 'Revogado' : Date.now() >= Date.parse(device.offline_valid_until) ? 'Vencido' : 'Habilitado';
        info.append(el('h3', device.name), el('p', state + ' | Validade: ' + formatDate(device.offline_valid_until)),
            el('p', 'Última sincronização: ' + formatDate(device.last_synced_at)));
        item.append(info);
        if (!device.revoked_at) {
            item.append(button('Revogar aparelho', () => {
                if (!confirm('Revogar este aparelho? Dados locais deste aparelho serão apagados, inclusive pendências não entregues.')) return;
                run(async () => {
                    const result = await request(panel.dataset.endpoint + '/' + encodeURIComponent(device.id) + '/revogar', {method: 'POST', body: '{}'});
                    if (!result) return;
                    if (result.response.status === 403) { authentication(403); return; }
                    if (!result.response.ok) throw new Error('Não foi possível revogar.');
                    await loadDevices();
                    if (vault.state?.device.id === device.id) {
                        await vault.erase();
                        idle.stop();
                        notice = 'Aparelho revogado e dados locais apagados.';
                    }
                });
            }, busy));
        }
        list.append(item);
    }
}
async function loadDevices() {
    const result = await request(panel.dataset.endpoint);
    if (!result) return;
    if (result.response.status === 403) { authentication(403); return; }
    if (!result.response.ok || !Array.isArray(result.json?.devices)) throw new Error('Lista indisponível.');
    devices = result.json.devices;
    byId('diario-aparelhos-status').textContent = 'Lista de aparelhos atualizada.';
    showDevices();
}
function persistence(requestPermission = false) {
    return (async () => {
        const element = byId('diario-persistencia');
        if (!element) return;
        try {
            const granted = await navigator.storage.persisted() || (requestPermission && await navigator.storage.persist());
            element.textContent = granted ? 'Armazenamento persistente concedido.' :
                'Armazenamento persistente não concedido. O navegador poderá remover chamadas não enviadas.';
        } catch {
            element.textContent = 'Não foi possível garantir armazenamento persistente. Sincronize assim que possível.';
        }
    })();
}
function networkStatus() {
    if (panel) byId('diario-rede').textContent = navigator.onLine ? 'Conexão disponível.' : 'Sem conexão. Use as turmas já baixadas.';
    if (!navigator.onLine && vault?.state && expired(vault.state)) lock('Autorização vencida. Reconecte-se para verificar as pendências.');
    updateControls();
    // Não renderiza novamente a chamada em andamento, nem envia automaticamente.
    const syncButton = [...(root?.querySelectorAll('button') ?? [])].find(node =>
        ['Sincronizar pendências', 'Entrar para sincronizar'].includes(node.textContent));
    if (syncButton) syncButton.disabled = busy || !navigator.onLine;
}
function onlineSetup() {
    form.addEventListener('submit', event => {
        event.preventDefault();
        if (!vault || meta || busy) return;
        const pin = form.elements.pin.value;
        const confirmation = form.elements.pin_confirmation.value;
        const name = form.elements.name.value;
        form.elements.pin.value = '';
        form.elements.pin_confirmation.value = '';
        if (!validPin(pin) || pin !== confirmation) { notice = 'Os PINs devem coincidir e conter seis dígitos.'; render(); return; }
        // A permissão de persistência pode depender de uma decisão do navegador.
        // Não bloqueie a habilitação nem a gravação do cofre aguardando essa resposta.
        void persistence(true);
        run(async () => {
            const result = await request(panel.dataset.endpoint, {method: 'POST', body: JSON.stringify({name})});
            if (!result) return;
            if (result.response.status === 403) { authentication(403); return; }
            if (!result.response.ok || typeof result.json?.device_key !== 'string') throw new Error('Habilitação inválida.');
            const device = result.json.device;
            try {
                await vault.initialize(owner, {id: device.id, key: result.json.device_key, validUntil: device.offline_valid_until}, pin);
            } catch {
                notice = 'O servidor habilitou o aparelho, mas não foi possível gravar o cofre. Revogue o aparelho na lista e tente novamente.';
                await loadDevices();
                return;
            }
            form.reset();
            idle.touch();
            notice = 'Aparelho habilitado. A chave foi guardada somente cifrada.';
            await loadDevices();
        });
    });
    for (const node of document.querySelectorAll('[data-baixar-turma]')) {
        node.addEventListener('click', () => run(() => download(node.dataset.baixarTurma)));
    }
    let installPrompt = null;
    const install = byId('diario-instalar');
    window.addEventListener('beforeinstallprompt', event => {
        event.preventDefault();
        installPrompt = event;
        install.hidden = false;
    });
    install.addEventListener('click', async () => {
        if (!installPrompt) return;
        const prompt = installPrompt;
        installPrompt = null;
        install.hidden = true;
        await prompt.prompt();
    });
    window.addEventListener('appinstalled', () => {
        install.hidden = true;
        byId('diario-instalacao').textContent = 'Aplicativo instalado.';
    });
    byId('diario-pedir-persistencia').addEventListener('click', () => persistence(true));
    persistence();
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('/diario-sw.js', {scope: panel.dataset.retorno, updateViaCache: 'none'}).catch(() => {
            byId('diario-instalacao').textContent = 'Não foi possível preparar a casca instalável neste navegador.';
        });
    } else byId('diario-instalacao').textContent = 'A instalação exige navegador compatível e HTTPS.';
}

async function start() {
    if (!home || !root) return;
    if (isOnlinePage) onlineSetup();
    if (!navigator.locks || !globalThis.indexedDB || !globalThis.crypto?.subtle || !window.isSecureContext) {
        notice = 'Este navegador não oferece a proteção exigida para a chamada offline. Use um navegador atualizado e HTTPS.';
        render();
        return;
    }
    // Uma aba ativa por município, para não disputar o PIN nem a fila.
    await navigator.locks.request('astuti-diario:' + home, {ifAvailable: true}, async tabLock => {
        if (!tabLock) {
            notice = 'O diário está aberto em outra aba. Feche-a e recarregue esta página.';
            render();
            return;
        }
        try {
            vault = new Vault(await openStore(home));
            await refreshMeta();
            // A consulta inicial usa run(), que recria o cartão ao terminar.
            // Só exponha o PIN depois dela: um clique durante busy seria
            // ignorado e o PIN digitado seria perdido na nova renderização.
            if (isOnlinePage && navigator.onLine) await run(loadDevices);
            else render();
            await new Promise(resolve => { releaseTab = resolve; });
        } finally {
            vault?.lock();
            vault?.store.close();
        }
    });
}
for (const event of ['pointerdown', 'keydown', 'input']) {
    document.addEventListener(event, () => { if (vault?.state && !idle.check()) idle.touch(); }, true);
}
document.addEventListener('visibilitychange', () => { if (vault?.state) idle.check(); });
window.addEventListener('online', networkStatus);
window.addEventListener('offline', networkStatus);
byId('diario-reconectar')?.addEventListener('click', () => location.reload());
document.addEventListener('submit', event => {
    if (event.target.action && new URL(event.target.action, location.origin).pathname === '/logout' && pending()) {
        if (!confirm('Há chamadas pendentes. Sair sem enviar? Elas continuarão guardadas no aparelho.')) {
            event.preventDefault();
            return;
        }
        leaving = true;
        lock();
    }
}, true);
window.addEventListener('beforeunload', event => {
    if (pending() && !leaving) { event.preventDefault(); event.returnValue = ''; }
});
window.addEventListener('pagehide', () => {
    lock();
    releaseTab?.();
});
window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
networkStatus();
start().catch(() => { notice = 'Não foi possível abrir o armazenamento seguro do diário.'; render(); });
