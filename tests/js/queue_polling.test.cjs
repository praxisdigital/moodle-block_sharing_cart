// Run with node --experimental-vm-modules --test tests/js/queue_polling.test.cjs.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

/** Load the real source module with only its Moodle dependencies and browser timer replaced. */
async function createQueue() {
    const requests = [];
    let tick;
    class Element {
        constructor(type) {
            this.type = type;
            this.dataset = {};
            this.children = [];
            this.classList = {
                contains: name => this.type === 'queue' && name === 'queue-item',
                toggle: () => {},
            };
        }
        matches(selector) {
            return selector === `[data-region="${this.type}"]`;
        }
        querySelector() {
            return null;
        }
        querySelectorAll(selector) {
            return selector === '.queue-item' ? this.children.filter(child => child.type === 'queue') : [];
        }
        replaceChildren(...children) {
            this.children = children;
        }
        get childElementCount() {
            return this.children.length;
        }
    }
    const failures = new Element('failures');
    const parent = new Element('parent');
    parent.querySelector = () => failures;
    const element = new Element('container');
    element.parentElement = parent;
    element.dataset.pageTime = '0';
    const context = vm.createContext({
        Element,
        M: {cfg: {contextid: 1}},
        setInterval: (callback, delay) => {
            assert.equal(delay, 4000);
            tick = callback;
        },
    });
    const dependencies = {
        'core_courseformat/courseeditor': {getCurrentCourseEditor: () => ({dispatch: () => Promise.resolve()})},
        'core/ajax': {default: {call: () => {}}},
        'core/toast': {add: () => {}},
        'core/localstorage': {default: {get: () => '', set: () => {}}},
        'core/str': {get_string: () => ''},
    };
    const source = fs.readFileSync(path.join(__dirname, '../../amd/src/app/block/queue/element.js'), 'utf8');
    const module = new vm.SourceTextModule(source, {context});
    await module.link(specifier => {
        const exports = dependencies[specifier];
        assert.ok(exports, `Unexpected dependency: ${specifier}`);
        return new vm.SyntheticModule(Object.keys(exports), function() {
            for (const [name, value] of Object.entries(exports)) {
                this.setExport(name, value);
            }
        }, {context});
    });
    await module.evaluate();
    const template = {
        createElementsFromFragment: () => new Promise((resolve, reject) => requests.push({resolve, reject})),
    };
    const factory = {moodle: () => ({template: () => template})};
    const queue = new module.namespace.default(factory, {}, element, true);
    return {queue, element, requests, tick: () => tick(), makeElement: type => new Element(type)};
}

/** Wait for the queue's promise handlers to settle without advancing its interval. */
const settle = () => new Promise(resolve => setImmediate(resolve));

test('initial failure is retried by polling, then an empty success stops idle polling', async() => {
    const {element, requests, tick, makeElement} = await createQueue();
    assert.equal(requests.length, 1);
    requests[0].reject(new Error('fragment unavailable'));
    await settle();
    tick();
    assert.equal(requests.length, 2, 'the first failed request must be retried even with no queue rows');
    requests[1].resolve([makeElement('queue')]);
    await settle();
    assert.equal(element.querySelectorAll('.queue-item').length, 1);
    tick();
    assert.equal(requests.length, 3, 'an active row continues polling');
    requests[2].resolve([makeElement('no-restores')]);
    await settle();
    assert.equal(element.querySelectorAll('.queue-item').length, 0);
    tick();
    assert.equal(requests.length, 3, 'an empty successful response stops idle polling');
});

test('a first empty success stops idle polling', async() => {
    const {requests, tick, makeElement} = await createQueue();
    requests[0].resolve([makeElement('no-restores')]);
    await settle();
    tick();
    assert.equal(requests.length, 1);
});

test('an accepted restore restarts polling after an idle queue fetch fails', async() => {
    const {queue, requests, tick, makeElement} = await createQueue();
    requests[0].resolve([makeElement('no-restores')]);
    await settle();
    const accepted = queue.restoreAccepted();
    assert.equal(requests.length, 2);
    requests[1].reject(new Error('accepted restore fragment unavailable'));
    await accepted;
    tick();
    assert.equal(requests.length, 3);
    requests[2].resolve([makeElement('no-restores')]);
    await settle();
    tick();
    assert.equal(requests.length, 3);
});

test('a stale initial success cannot cancel retries after an accepted restore fails', async() => {
    const {queue, requests, tick, makeElement} = await createQueue();
    const accepted = queue.restoreAccepted();
    assert.equal(requests.length, 2);
    requests[0].resolve([makeElement('no-restores')]);
    await settle();
    requests[1].reject(new Error('accepted restore fragment unavailable'));
    await accepted;
    tick();
    assert.equal(requests.length, 3, 'a stale success must not mark the accepted restore as loaded');
    requests[2].resolve([makeElement('no-restores')]);
    await settle();
    tick();
    assert.equal(requests.length, 3);
});
