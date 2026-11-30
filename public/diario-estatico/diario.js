// Casca sem fila, IndexedDB, localStorage ou armazenamento de dados escolares.
const panel = document.querySelector('#diario-aparelhos');
const byId = (id) => document.getElementById(id);

if (panel) {
    const form = byId('diario-habilitar');
    const submit = form.querySelector('button[type=submit]');
    const list = byId('diario-lista-aparelhos');
    const status = byId('diario-aparelhos-status');
    const keyBox = byId('diario-chave');
    const keyValue = byId('diario-chave-valor');
    const endpoint = panel.dataset.endpoint;
    const date = (value) => value ? new Date(value).toLocaleString('pt-BR') : 'Ainda não sincronizado';

    const clearKey = () => {
        keyValue.textContent = '';
        keyBox.hidden = true;
    };
    byId('diario-ocultar').addEventListener('click', clearKey);
    window.addEventListener('pagehide', clearKey);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            clearKey();
            window.location.reload();
        }
    });

    // Uma requisição de escrita nunca é repetida automaticamente após login,
    // 2FA, falha de rede ou CSRF. O usuário volta ao diário e decide novamente.
    async function api(url, options = {}, recent = false) {
        const response = await fetch(url, {
            ...options, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': form.elements._token.value,
            },
        });
        if (response.status === 401 || response.status === 419 || response.status === 403) {
            clearKey();
            window.location.assign(response.status === 403 && recent ? panel.dataset.reconfirmar : panel.dataset.retorno);
            return null;
        }
        if (!response.ok) {
            throw new Error('Não foi possível concluir. Confira a conexão e os aparelhos antes de tentar novamente.');
        }
        return response.json();
    }

    function element(tag, content, className) {
        const node = document.createElement(tag);
        node.textContent = content;
        if (className) node.className = className;
        return node;
    }

    function renderDevices(devices) {
        list.replaceChildren();
        if (!devices.length) {
            list.append(element('p', 'Nenhum aparelho habilitado.'));
        }
        for (const device of devices) {
            const item = element('article', '', 'diario-item');
            const info = element('div', '');
            const expired = new Date(device.offline_valid_until).getTime() <= Date.now();
            const state = device.revoked_at ? 'Revogado' : expired ? 'Vencido' : 'Habilitado';
            info.append(
                element('h3', device.name),
                element('p', state + ' | Validade: ' + date(device.offline_valid_until)),
                element('p', 'Última sincronização: ' + date(device.last_synced_at)),
            );
            item.append(info);
            if (!device.revoked_at) {
                const actions = element('div', '', 'diario-acoes');
                const button = element('button', 'Revogar aparelho', 'botao secundario');
                button.type = 'button';
                button.setAttribute('aria-label', 'Revogar aparelho ' + device.name);
                button.addEventListener('click', async () => {
                    if (!window.confirm('Revogar este aparelho? A autorização deixará de ser aceita pelo servidor.')) return;
                    button.disabled = true;
                    try {
                        const result = await api(endpoint + '/' + encodeURIComponent(device.id) + '/revogar', {method: 'POST', body: '{}'});
                        if (result) {
                            clearKey();
                            await loadDevices();
                            status.textContent = 'Aparelho revogado.';
                        }
                    } catch (error) {
                        status.textContent = error.message;
                        button.disabled = false;
                    }
                });
                actions.append(button);
                item.append(actions);
            }
            list.append(item);
        }
    }

    async function loadDevices() {
        submit.disabled = true;
        try {
            const result = await api(endpoint);
            if (!result) return;
            renderDevices(result.devices);
            status.textContent = 'Lista de aparelhos atualizada.';
            submit.disabled = false;
        } catch {
            status.textContent = 'Não foi possível consultar os aparelhos. Verifique a conexão e recarregue o diário.';
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearKey();
        submit.disabled = true;
        status.textContent = 'Habilitando aparelho…';
        try {
            const result = await api(endpoint, {method: 'POST', body: JSON.stringify({name: form.elements.name.value})}, true);
            if (!result) return;
            form.reset();
            await loadDevices();
            // A chave fica somente no DOM em memória desta exibição.
            keyValue.textContent = result.device_key;
            keyBox.hidden = false;
            status.textContent = 'Aparelho habilitado. A chave não será exibida novamente.';
        } catch (error) {
            status.textContent = error.message;
            await loadDevices();
        }
    });

    let installPrompt = null;
    const install = byId('diario-instalar');
    window.addEventListener('beforeinstallprompt', (event) => {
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

    const persistence = byId('diario-persistencia');
    async function checkPersistence(requestPermission = false) {
        const storage = navigator.storage;
        try {
            if (!storage?.persisted || !storage?.persist) {
                persistence.textContent = 'Este navegador não oferece armazenamento persistente. Não será possível garantir a retenção de dados offline futuros.';
                return;
            }
            const granted = await storage.persisted() || (requestPermission && await storage.persist());
            persistence.textContent = granted
                ? 'Armazenamento persistente concedido. Nenhum dado escolar foi armazenado.'
                : 'Armazenamento persistente não concedido. O navegador poderá apagar dados locais futuros.';
        } catch {
            persistence.textContent = 'Não foi possível confirmar armazenamento persistente neste navegador.';
        }
    }
    byId('diario-pedir-persistencia').addEventListener('click', () => checkPersistence(true));
    checkPersistence();

    const networkStatus = () => {
        byId('diario-rede').textContent = navigator.onLine ? 'Conexão disponível.' : 'Sem conexão. A chamada offline ainda não está disponível.';
        if (!navigator.onLine) submit.disabled = true;
    };
    window.addEventListener('offline', networkStatus);
    window.addEventListener('online', () => { networkStatus(); loadDevices(); });
    networkStatus();

    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('/diario-sw.js', {scope: panel.dataset.retorno, updateViaCache: 'none'}).catch(() => {
            byId('diario-instalacao').textContent = 'Não foi possível preparar a casca instalável neste navegador.';
        });
    } else {
        byId('diario-instalacao').textContent = 'A instalação exige navegador compatível e conexão segura HTTPS.';
    }
    loadDevices();
} else {
    byId('diario-reconectar')?.addEventListener('click', () => window.location.reload());
}
