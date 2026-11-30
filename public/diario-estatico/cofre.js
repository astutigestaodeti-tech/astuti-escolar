// Dados escolares, recibos e chave do aparelho ficam em um único envelope cifrado.
export const ITERATIONS = 310000;
export const IDLE_MS = 5 * 60 * 1000;
export const MAX_ATTEMPTS = 5;
const encoder = new TextEncoder();
const decoder = new TextDecoder();
const aad = encoder.encode('astuti-diario-v1');
export const validPin = pin => typeof pin === 'string' && /^\d{6}$/.test(pin);

export async function deriveKey(pin, salt) {
    if (!validPin(pin)) throw new Error('Informe um PIN de seis dígitos.');
    const material = await crypto.subtle.importKey('raw', encoder.encode(pin), 'PBKDF2', false, ['deriveKey']);
    return crypto.subtle.deriveKey({name: 'PBKDF2', hash: 'SHA-256', salt, iterations: ITERATIONS},
        material, {name: 'AES-GCM', length: 256}, false, ['encrypt', 'decrypt']);
}

export async function encrypt(key, state) {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const ciphertext = await crypto.subtle.encrypt({name: 'AES-GCM', iv, additionalData: aad}, key, encoder.encode(JSON.stringify(state)));
    return {iv, ciphertext};
}

export async function decrypt(key, envelope) {
    const bytes = await crypto.subtle.decrypt({name: 'AES-GCM', iv: envelope.iv, additionalData: aad}, key, envelope.ciphertext);
    return JSON.parse(decoder.decode(bytes));
}

// Troca atômica com revisão: impede sobrescrever fila de outra aba ou
// ressuscitar um envelope removido. Apenas contador e metadados técnicos
// ficam abertos, nunca IDs escolares, credenciais, marcações ou PIN.
export async function openStore(scope) {
    const db = await new Promise((resolve, reject) => {
        const request = indexedDB.open('astuti-diario', 1);
        request.onupgradeneeded = () => request.result.createObjectStore('vaults');
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
        request.onblocked = () => reject(new Error('Feche outras abas do diário.'));
    });
    return {
        read: () => new Promise((resolve, reject) => {
            const request = db.transaction('vaults').objectStore('vaults').get(scope);
            request.onsuccess = () => resolve(request.result ?? null);
            request.onerror = () => reject(request.error);
        }),
        replace: (expected, value) => new Promise((resolve, reject) => {
            const tx = db.transaction('vaults', 'readwrite');
            const store = tx.objectStore('vaults');
            const request = store.get(scope);
            let conflict = false;
            request.onsuccess = () => {
                if ((request.result?.revision ?? null) !== expected) {
                    conflict = true;
                    tx.abort();
                    return;
                }
                if (value === null) store.delete(scope);
                else store.put(value, scope);
            };
            tx.oncomplete = () => resolve();
            tx.onabort = () => reject(conflict ? new Error('Dados locais alterados. Reabra o diário.') : tx.error ?? new Error('Não foi possível salvar.'));
            tx.onerror = () => reject(tx.error);
        }),
        close: () => db.close(),
    };
}

export class Vault {
    constructor(store) {
        this.store = store;
        this.key = null;
        this.state = null;
        this.record = null;
        this.generation = 0;
    }

    async initialize(owner, device, pin) {
        if (await this.store.read()) throw new Error('Já existe um aparelho local. Desbloqueie-o primeiro.');
        const generation = this.generation;
        const salt = crypto.getRandomValues(new Uint8Array(32));
        const key = await deriveKey(pin, salt);
        const state = {owner, device, rosters: [], queue: [], receipts: []};
        const record = {revision: crypto.randomUUID(), salt, failures: 0, pending: 0, ...await encrypt(key, state)};
        await this.store.replace(null, record);
        if (generation === this.generation) Object.assign(this, {key, state, record});
    }

    async unlock(pin, owner = null) {
        const record = await this.store.read();
        if (!record) return 'missing';
        if (!validPin(pin)) return 'invalid';
        const generation = this.generation;
        const key = await deriveKey(pin, record.salt);
        let state;
        try {
            state = await decrypt(key, record);
        } catch {
            const failures = record.failures + 1;
            if (failures >= MAX_ATTEMPTS) {
                await this.store.replace(record.revision, null);
                this.lock();
                return 'erased';
            }
            await this.store.replace(record.revision, {...record, revision: crypto.randomUUID(), failures});
            return 'wrong';
        }
        if (owner !== null && state.owner !== owner) return 'owner';
        const next = {...record, revision: crypto.randomUUID(), failures: 0};
        await this.store.replace(record.revision, next);
        if (generation !== this.generation) return 'locked';
        Object.assign(this, {key, state, record: next});
        return 'ok';
    }

    lock() {
        this.generation++;
        this.key = null;
        this.state = null;
        this.record = null;
    }

    async save(state) {
        if (!this.key || !this.record) throw new Error('Desbloqueie o aparelho.');
        const generation = this.generation;
        const previous = this.record;
        const envelope = await encrypt(this.key, state);
        const record = {...previous, ...envelope, revision: crypto.randomUUID(), pending: state.queue.length};
        await this.store.replace(previous.revision, record);
        if (generation === this.generation) Object.assign(this, {state, record});
    }

    async erase() {
        const record = await this.store.read();
        if (record) await this.store.replace(record.revision, null);
        this.lock();
    }
}

export class IdleGuard {
    // Em navegadores, os temporizadores nativos exigem Window como receptor.
    constructor(lock, clock = Date.now, schedule = (...args) => globalThis.setTimeout(...args),
        cancel = (...args) => globalThis.clearTimeout(...args)) {
        Object.assign(this, {lock, clock, schedule, cancel, timer: null, deadline: null});
    }

    touch() {
        this.stop();
        this.deadline = this.clock() + IDLE_MS;
        this.timer = this.schedule(() => this.check(), IDLE_MS);
    }

    check() {
        if (this.deadline !== null && this.clock() >= this.deadline) {
            this.stop();
            this.lock();
            return true;
        }
        return false;
    }

    stop() {
        if (this.timer !== null) this.cancel(this.timer);
        this.timer = null;
        this.deadline = null;
    }
}

export function todayIn(timezone, now = new Date()) {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit'}).formatToParts(now).map(p => [p.type, p.value]));
    return [parts.year, parts.month, parts.day].join('-');
}

export function createOperation(state, roster, marks, now = new Date()) {
    const date = todayIn(roster.timezone, now);
    const day = roster.days.find(item => item.date === date);
    if (!Number.isFinite(now.getTime()) || !Number.isFinite(Date.parse(state.device.validUntil)) || !Number.isFinite(Date.parse(roster.valid_until)) ||
        now.getTime() >= Date.parse(state.device.validUntil) || now.getTime() >= Date.parse(roster.valid_until) ||
        !day?.school_day || day.closed || !day.students.length) throw new Error('Chamada indisponível nesta data ou autorização vencida.');
    if (state.queue.concat(state.receipts).some(op => op.classId === roster.class.id && op.date === date)) {
        throw new Error('Já existe uma operação desta turma e data. Confira a fila ou use a chamada online.');
    }
    const presencas = Object.fromEntries(day.students.map(student => {
        const status = marks[student.id];
        if (!['present', 'absent', 'justified'].includes(status)) throw new Error('Marque a situação de todos os alunos.');
        return [student.id, {situacao: status}];
    }));
    return {classId: roster.class.id, schoolId: roster.school.id, date, payload: {
        operation_id: crypto.randomUUID(), device_id: state.device.id, data: date, known_version: day.version,
        declared_at: now.toISOString(), presencas,
    }};
}

export function acceptReceipt(state, operation, receipt, httpStatus) {
    const expected = {applied: [200], review: [409], refused: [403, 404, 422]};
    if (receipt?.operation_id !== operation.payload.operation_id || !Object.hasOwn(expected, receipt.status) ||
        !expected[receipt.status].includes(httpStatus) || typeof receipt.result_code !== 'string' ||
        !(receipt.result_version === null || Number.isInteger(receipt.result_version))) return null;
    return {...state, queue: state.queue.filter(item => item.payload.operation_id !== receipt.operation_id),
        receipts: [...state.receipts, {classId: operation.classId, schoolId: operation.schoolId,
            date: operation.date, id: receipt.operation_id, status: receipt.status, code: receipt.result_code, version: receipt.result_version}]};
}
