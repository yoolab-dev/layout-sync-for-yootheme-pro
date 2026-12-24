// Unit tests for assets/panel.js (node --test): list requests and the restore dialog, with minimal
// stand-ins for the DOM, UIkit and YOOtheme's HTTP client.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const SOURCE = readFileSync(new URL('../../modules/layoutsync/assets/panel.js', import.meta.url), 'utf8');
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

class Node {
    constructor(tag) {
        Object.assign(this, { tag, attrs: {}, children: [], listeners: {}, textContent: '' });
    }
    setAttribute(key, value) { this.attrs[key] = value; }
    removeAttribute(key) { delete this.attrs[key]; }
    toggleAttribute(key, on) { on ? (this.attrs[key] = '') : delete this.attrs[key]; }
    append(...nodes) { nodes.forEach((n) => n instanceof Node && (n.parent = this)); this.children.push(...nodes); }
    replaceChildren(...nodes) { this.children = []; this.append(...nodes); }
    remove() { this.parent.children = this.parent.children.filter((n) => n !== this); }
    addEventListener(name, fn) { (this.listeners[name] ??= []).push(fn); }
    all() { return this.children.flatMap((n) => (n instanceof Node ? [n, ...n.all()] : [])); }
    querySelector(selector) { return this.all().find((n) => selector.slice(1, -1) in n.attrs) ?? null; }
    fire(name, event = {}) { (this.listeners[name] ?? []).forEach((fn) => fn({ target: this, preventDefault() {}, ...event })); }
}

function load() {
    const requests = [];
    const body = new Node('body');
    const modal = {
        open: false,
        show() { this.open = true; },
        // Like UIkit: a cancelled `beforehide` keeps the dialog open.
        hide() {
            let cancelled = false;
            body.children[0].fire('beforehide', { preventDefault: () => (cancelled = true) });
            if (!cancelled) this.open = false;
        },
        $destroy() {},
    };
    const window = {
        $fields: { FieldText: {} },
        UIkit: { modal: () => modal, util: { on: (node, name, fn) => node.addEventListener(name, fn) } },
        yootheme: {
            http: (route) => ({
                post: (data) => ({
                    json: (then) => new Promise((resolve, reject) => requests.push({ route, data, resolve, reject })).then(then),
                }),
            }),
        },
    };
    const context = { window, console, document: { createElement: (tag) => new Node(tag), body } };
    vm.createContext(context);
    vm.runInContext(SOURCE, context);
    const field = window.$fields.FieldLayoutSyncHistory;
    const panel = { ...field.data(), ...field.methods, $t: (text) => text, $set: (object, key, value) => (object[key] = value) };
    return { ctx: context, panel, requests, modal, body };
}

const group = (id, ...ids) => ({ id, author: 1, authorName: 'Ana', events: ids.map((n) => ({ id: n })) });
const ids = (groups) => groups.map((g) => `${g.id}:${g.events.map((e) => e.id).join(',')}`).join(' ');

test('a page of saves joins split halves and drops repeated events', () => {
    const { ctx } = load();
    assert.equal(ids(ctx.mergeGroups([group('a', 9, 8)], [group('a', 7), group('b', 6)])), 'a:9,8,7 b:6');
    assert.equal(ids(ctx.mergeGroups([group('a', 9), group('b', 8, 7)], [group('b', 8, 7), group('c', 6)])), 'a:9 b:8,7 c:6');
});

test('a slow answer for an older filter does not replace the newer list', async () => {
    const { panel, requests } = load();
    panel.setFilter({ kind: 'page' });
    panel.setFilter({ kind: 'library' });
    requests[1].resolve({ groups: [group('new', 2)], more: false, next: 1, wiped: null });
    await tick();
    requests[0].resolve({ groups: [group('old', 1)], more: true, next: 1, wiped: null });
    await tick();
    assert.equal(ids(panel.groups), 'new:2');
    assert.equal(panel.more, false);
    assert.equal(panel.loading, false);
});

test('a failed older request shows no error and does not stop the spinner of the newer one', async () => {
    const { panel, requests } = load();
    panel.setFilter({ kind: 'page' });
    panel.setFilter({ kind: 'library' });
    requests[0].reject(new Error('gone'));
    await tick();
    assert.equal(panel.error, '');
    assert.equal(panel.loading, true);
});

async function openDialog() {
    const env = load();
    env.panel.openRestore({ id: 5, side: 'after', kind: 'library', item: 'x', name: 'Hero' });
    env.requests[0].resolve({ changes: [{ op: 'changed', label: 'name', before: 'a', after: 'b' }], total: 1 });
    await tick();
    env.confirm = env.body.querySelector('[data-layout-sync-confirm]');
    return env;
}

test('the restore dialog cannot be closed while the restore runs, then reports it', async () => {
    const { panel, requests, modal, confirm } = await openDialog();
    confirm.fire('click');
    assert.ok('disabled' in confirm.attrs);
    modal.hide();
    assert.equal(modal.open, true);
    requests[1].resolve({});
    await tick();
    assert.equal(modal.open, false);
    assert.equal(panel.restored, 'Library: Hero');
});

test('after a failed restore the dialog can be closed or retried', async () => {
    const { body, requests, modal, confirm } = await openDialog();
    confirm.fire('click');
    requests[1].reject(new Error('No connection'));
    await tick();
    assert.equal(body.querySelector('[data-layout-sync-failed]').textContent, 'No connection');
    assert.ok(!('disabled' in confirm.attrs));
    confirm.fire('click');
    assert.equal(requests[2].route, 'layout-sync/restore');
    assert.equal(body.querySelector('[data-layout-sync-failed]'), null);
    requests[2].reject(new Error('Again'));
    await tick();
    modal.hide();
    assert.equal(modal.open, false);
});
