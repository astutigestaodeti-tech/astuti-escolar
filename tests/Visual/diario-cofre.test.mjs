import assert from 'node:assert/strict';
import {test} from 'node:test';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import {Vault, IdleGuard, IDLE_MS, ITERATIONS, deriveKey, encrypt, decrypt, createOperation, acceptReceipt, validPin} from '../../public/diario-estatico/cofre.js';

function memoryStore() {
    let record = null;
    return {
        read: async () => structuredClone(record),
        replace: async (expected, value) => {
            assert.equal(record?.revision ?? null, expected);
            record = structuredClone(value);
        },
    };
}
const device = {id: '11111111-1111-4111-8111-111111111111', key: 'a'.repeat(64), validUntil: '2027-04-18T12:00:00Z'};
const now = new Date('2027-04-15T12:00:00Z');
const roster = {
    class: {id: '22222222-2222-4222-8222-222222222222', name: 'Turma fictícia'},
    school: {id: '33333333-3333-4333-8333-333333333333', name: 'Escola fictícia'},
    timezone: 'America/Sao_Paulo', valid_until: device.validUntil,
    days: [{date: '2027-04-15', school_day: true, closed: false, version: 7,
        students: [{id: '44444444-4444-4444-8444-444444444444', name: 'Aluno fictício'}]}],
};
const studentId = roster.days[0].students[0].id;
const marks = {[studentId]: 'absent'};

test('AES-GCM com PBKDF2 SHA-256: chave não exportável, IV novo e autenticação do conteúdo', async () => {
    assert.ok(ITERATIONS >= 310000);
    assert.equal(validPin('000123'), true);
    for (const invalid of ['12345', '1234567', 'abcdef', 123456]) assert.equal(validPin(invalid), false);
    const salt = crypto.getRandomValues(new Uint8Array(32));
    const key = await deriveKey('000123', salt);
    assert.equal(key.extractable, false);
    assert.deepEqual(key.algorithm, {name: 'AES-GCM', length: 256});
    const data = {device, roster, marks};
    const first = await encrypt(key, data);
    const second = await encrypt(key, data);
    assert.equal(first.iv.length, 12);
    assert.notDeepEqual(first.iv, second.iv);
    assert.notDeepEqual(first.ciphertext, second.ciphertext);
    assert.deepEqual(await decrypt(key, first), data);
    await assert.rejects(decrypt(await deriveKey('000124', salt), first));
    const bytes = new Uint8Array(first.ciphertext);
    bytes[0] ^= 1;
    await assert.rejects(decrypt(key, {...first, ciphertext: bytes}));
});

test('cofre persiste somente envelope, reabre após recarga e bloqueia identidade de outra conta', async () => {
    const store = memoryStore();
    let vault = new Vault(store);
    await vault.initialize('professor-ficticio', device, '123456');
    const operation = createOperation(vault.state, roster, marks, now);
    await vault.save({...vault.state, rosters: [roster], queue: [operation]});
    const persisted = await store.read();
    assert.deepEqual(Object.keys(persisted).sort(), ['ciphertext', 'failures', 'iv', 'pending', 'revision', 'salt']);
    assert.equal(persisted.pending, 1);
    const raw = new TextDecoder().decode(persisted.ciphertext);
    for (const secret of [device.key, roster.class.name, roster.days[0].students[0].name, studentId, '123456']) assert.ok(!raw.includes(secret));
    vault.lock();
    assert.equal(vault.key, null);
    assert.equal(vault.state, null);
    vault = new Vault(store);
    assert.equal(await vault.unlock('123456', 'outra-conta'), 'owner');
    assert.equal(vault.state, null);
    assert.equal(await vault.unlock('123456', 'professor-ficticio'), 'ok');
    assert.deepEqual(vault.state.queue, [operation]);
    assert.deepEqual(vault.state.device, device);
});

test('cinco PINs errados consecutivos sobrevivem à recarga e removem todo o cofre', async () => {
    const store = memoryStore();
    const initial = new Vault(store);
    await initial.initialize('professor', device, '123456');
    await initial.save({...initial.state, queue: [createOperation(initial.state, roster, marks, now)]});
    initial.lock();
    for (let i = 1; i <= 3; i++) {
        const vault = new Vault(store);
        assert.equal(await vault.unlock('654321'), 'wrong');
        assert.equal((await store.read()).failures, i);
    }
    const recovered = new Vault(store);
    assert.equal(await recovered.unlock('123456'), 'ok');
    assert.equal((await store.read()).failures, 0);
    recovered.lock();
    for (let i = 1; i < 5; i++) assert.equal(await new Vault(store).unlock('654321'), 'wrong');
    const last = new Vault(store);
    assert.equal(await last.unlock('654321'), 'erased');
    assert.equal(last.state, null);
    assert.equal(last.key, null);
    assert.equal(await store.read(), null);
});

test('bloqueio por cinco minutos inclusive após suspensão de temporizador', () => {
    let clock = 0;
    let locks = 0;
    let callback;
    const guard = new IdleGuard(() => locks++, () => clock, fn => { callback = fn; return 1; }, () => {});
    guard.touch();
    clock = IDLE_MS - 1;
    assert.equal(guard.check(), false);
    guard.touch();
    clock += IDLE_MS - 1;
    assert.equal(guard.check(), false);
    clock++;
    callback();
    assert.equal(locks, 1);
    assert.equal(guard.deadline, null);
    guard.touch();
    clock += IDLE_MS + 10000;
    assert.equal(guard.check(), true);
    assert.equal(locks, 2);
});

test('captura restrita à lista do dia, sem observação, com UUID e versão; não duplica a turma/data', () => {
    const state = {device, queue: [], receipts: []};
    const operation = createOperation(state, roster, {...marks, observacao: 'não guardar'}, now);
    assert.match(operation.payload.operation_id, /^[a-f0-9-]{36}$/);
    assert.equal(operation.payload.known_version, 7);
    assert.equal(operation.payload.data, '2027-04-15');
    assert.deepEqual(operation.payload.presencas, {[studentId]: {situacao: 'absent'}});
    assert.throws(() => createOperation(state, roster, {}, now));
    assert.throws(() => createOperation({...state, queue: [operation]}, roster, marks, now));
    assert.throws(() => createOperation(state, {...roster, days: [{...roster.days[0], closed: true}]}, marks, now));
    assert.throws(() => createOperation({...state, device: {...device, validUntil: now.toISOString()}}, roster, marks, now));
});

test('fila só sai com recibo correspondente; sessão, 2FA, conflito sem recibo e falha de rede preservam UUID', async () => {
    const store = memoryStore();
    const vault = new Vault(store);
    await vault.initialize('professor', device, '123456');
    const operation = createOperation(vault.state, roster, marks, now);
    await vault.save({...vault.state, queue: [operation]});
    const uuid = operation.payload.operation_id;
    for (const [receipt, http] of [[null, 401], [{message: '2FA'}, 403], [null, 419], [null, 409], [null, 500], [null, 0],
        [{operation_id: 'outro', status: 'applied', result_version: 8, result_code: 'recorded'}, 200],
        [{operation_id: uuid, status: 'review', result_version: 8, result_code: 'version_conflict'}, 200]]) {
        assert.equal(acceptReceipt(vault.state, operation, receipt, http), null);
        assert.equal(vault.state.queue[0].payload.operation_id, uuid);
    }
    for (const [status, http, code] of [['applied', 200, 'recorded'], ['review', 409, 'version_conflict'], ['refused', 403, 'access_denied']]) {
        const next = acceptReceipt(vault.state, operation, {operation_id: uuid, status, result_code: code, result_version: 8}, http);
        assert.equal(next.queue.length, 0);
        assert.deepEqual(next.receipts, [{classId: operation.classId, schoolId: operation.schoolId, date: operation.date,
            id: uuid, status, code, version: 8}]);
        assert.equal(next.receipts[0].payload, undefined);
    }
    await vault.save(acceptReceipt(vault.state, operation, {operation_id: uuid, status: 'review', result_code: 'roster_conflict', result_version: 8}, 409));
    vault.lock();
    const reopened = new Vault(store);
    assert.equal(await reopened.unlock('123456'), 'ok');
    assert.equal(reopened.state.queue.length, 0);
    assert.equal(reopened.state.receipts[0].status, 'review');
    assert.equal((await store.read()).pending, 0);
});

test('temporizadores nativos do navegador mantêm o receptor global ao habilitar, renovar e bloquear', (t) => {
    let callback;
    let cancelled = 0;
    let clock = 0;
    let locked = 0;
    t.mock.method(globalThis, 'setTimeout', function (fn, delay) {
        assert.equal(this, globalThis, 'setTimeout exige o receptor global, como no Chromium');
        assert.equal(delay, IDLE_MS);
        callback = fn;
        return 42;
    });
    t.mock.method(globalThis, 'clearTimeout', function (id) {
        assert.equal(this, globalThis, 'clearTimeout exige o receptor global, como no Chromium');
        assert.equal(id, 42);
        cancelled++;
    });
    const guard = new IdleGuard(() => locked++, () => clock);
    guard.touch();
    assert.equal(guard.timer, 42);
    guard.touch();
    assert.equal(cancelled, 1);
    clock = IDLE_MS;
    callback();
    assert.equal(locked, 1);
    assert.equal(cancelled, 2);
    assert.equal(guard.timer, null);
    assert.equal(guard.deadline, null);
});

test('reabertura offline e online preserva envelope e não oferece PIN durante consulta inicial', async () => {
    // Executa start() e run() reais, isolando apenas DOM, HTTP e Web Locks.
    // A consulta inicial fica pendente até o teste liberar a resposta.
    const source = readFileSync(new URL('../../public/diario-estatico/diario.js', import.meta.url), 'utf8');
    const start = source.slice(source.indexOf('async function start()'), source.indexOf("for (const event of ['pointerdown'"));
    const run = source.slice(source.indexOf('async function run(task)'), source.indexOf('function updateControls()'));
    const persisted = memoryStore();
    let closed = 0;
    const open = async () => ({...persisted, close: () => closed++});
    const initial = new Vault(await open());
    await initial.initialize('professor', device, '123456');
    const operation = createOperation(initial.state, roster, marks, now);
    await initial.save({...initial.state, rosters: [roster], queue: [operation]});
    initial.lock();
    initial.store.close();
    for (const online of [false, true]) {
        let finishLoad;
        let loadStarted;
        const started = new Promise(resolve => { loadStarted = resolve; });
        const response = new Promise(resolve => { finishLoad = resolve; });
        const renders = [];
        const context = {
            home: '/m/municipio-a/diario', root: {}, isOnlinePage: online,
            navigator: {onLine: online, locks: {request: async (_name, _options, task) => task({})}},
            indexedDB: {}, crypto, window: {isSecureContext: true}, Vault,
            openStore: open, vault: null, meta: null, busy: false, controller: null,
            releaseTab: null, notice: '', leaving: false, AbortController,
            onlineSetup: () => {}, updateControls: () => {},
            loadDevices: async () => { loadStarted(); await response; },
        };
        context.refreshMeta = async () => { context.meta = await context.vault.store.read(); };
        let resolveRendered;
        const rendered = new Promise(resolve => { resolveRendered = resolve; });
        context.render = () => { renders.push({busy: context.busy, pending: context.meta?.pending}); resolveRendered(); };
        const boot = vm.runInNewContext(start + '\n' + run + '\nstart()', context);
        if (online) {
            await started;
            assert.equal(renders.length, 0, 'PIN não pode aparecer enquanto a consulta está pendente');
            assert.equal(context.busy, true);
            finishLoad();
        }
        await rendered;
        assert.deepEqual(renders, [{busy: false, pending: 1}]);
        assert.equal(context.vault.state, null);
        assert.equal(await context.vault.unlock('123456', online ? 'professor' : null), 'ok');
        assert.deepEqual(context.vault.state.queue, [operation]);
        assert.equal((await persisted.read()).failures, 0);
        assert.ok((await persisted.read()).salt instanceof Uint8Array);
        assert.ok((await persisted.read()).iv instanceof Uint8Array);
        context.releaseTab();
        await boot;
        assert.equal(context.vault.state, null);
        assert.equal(context.vault.key, null);
    }
    assert.equal(closed, 3);
});
