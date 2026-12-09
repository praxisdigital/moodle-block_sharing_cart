// Run with node --experimental-vm-modules --test tests/js/restore_fragment.test.cjs.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

/** Load the real block class with its UI and transport dependencies controlled. */
async function createFixture(html, kind, method) {
    const calls = {modals: [], notifications: [], requests: [], templateJs: 0, binds: 0};
    const source = {isConnected: true, getClientRects: () => [1]};
    const target = {isConnected: true};
    const item = {
        getItemId: () => 12,
        getItemName: () => 'Cart item',
        getItemOldInstanceId: () => 34,
        getItemChildrenRecursively: () => [],
        isModule: () => kind === 'activity',
        isSection: () => kind === 'section',
        isSubsection: () => false,
    };
    const course = {
        clipboard: null,
        getClipboardSource: () => source,
        getSectionName: () => 'Destination',
        setClipboard: async selected => { course.clipboard = selected; },
        clearClipboard: () => { course.clipboard = null; },
    };
    const rootElement = {querySelector: () => null};
    const handlers = {};
    const root = {0: rootElement, on: (event, handler) => { handlers[event] = handler; }};
    const modal = {
        getRoot: () => root,
        setReturnElement: () => {},
        show: async() => { calls.shown = true; },
    };
    let resolveFragment;
    const template = {
        renderFragment: (...args) => {
            calls.fragmentArgs = args;
            return new Promise(resolve => { resolveFragment = resolve; });
        },
        runTemplateJS: () => { calls.templateJs++; },
    };
    const factory = {
        block: () => ({course: () => ({element: () => course})}),
        moodle: () => ({template: () => template}),
    };
    const dependencies = {
        '../../lib/sortablejs': {default: class {}},
        'core/modal_save_cancel': {default: {create: async config => { calls.modals.push(config); return modal; }}},
        'core/modal_delete_cancel': {default: {}},
        'core/modal_events': {default: {shown: 'shown', save: 'save'}},
        'core/str': {
            get_string: async key => key,
            get_strings: async strings => strings.map(string => string.key),
        },
        'core/ajax': {default: {call: requests => { calls.requests.push(...requests); }}},
        'core/notification': {default: {exception: error => { throw error; }}},
        'core/toast': {add: async(message, options) => { calls.notifications.push({message: await message, options}); }},
        './restore_selection': {default: {
            bind: () => { calls.binds++; },
            read: () => ({courseModuleIds: kind === 'section' ? [34] : [], sectionIds: [], replaceSectionDetails: false}),
        }},
    };
    const context = vm.createContext({document: {
        querySelector: () => ({}),
        getElementById: () => ({getAttribute: () => '7'}),
    }});
    const code = fs.readFileSync(path.join(__dirname, '../../amd/src/app/block/element.js'), 'utf8');
    const module = new vm.SourceTextModule(code, {context});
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
    const block = new module.namespace.default(factory, {closest: () => null});
    block.setupCourse();
    await block.setClipboard(item, source, false);
    const event = {
        currentTarget: target,
        preventDefault: () => { calls.prevented = true; },
        stopPropagation: () => { calls.stopped = true; },
    };
    const dropTarget = method === 'drag' ? {asNewSection: kind === 'section', beforeCourseModuleId: 0} : null;
    const pending = block.confirmImportBackupFromSharingCart(item, 19, {}, event, dropTarget);
    // getStrings resolves before the fragment request starts.
    await new Promise(resolve => setImmediate(resolve));
    return {calls, course, handlers, item, target, pending, resolve: () => resolveFragment({html, js: 'fragment js'})};
}

for (const kind of ['activity', 'section']) {
    for (const method of ['clipboard', 'drag']) {
        for (const html of ['', ' \n\t ']) {
            test(`${kind} ${method} rejects ${html ? 'whitespace' : 'empty'} fragment without losing clipboard`, async() => {
                const fixture = await createFixture(html, kind, method);
                fixture.resolve();
                await fixture.pending;
                const {calls, course, item} = fixture;
                assert.equal(calls.fragmentArgs[1], 'item_restore_form');
                assert.equal(calls.fragmentArgs[3].itemid, 12);
                assert.equal(calls.fragmentArgs[3].clipboardtargetid, 19);
                assert.equal(calls.modals.length, 0);
                assert.equal(calls.binds, 0);
                assert.equal(calls.templateJs, 0);
                assert.equal(calls.requests.length, 0);
                assert.equal(course.clipboard, item);
                assert.equal(calls.notifications.length, 1);
                assert.equal(calls.notifications[0].message, 'restore_destination_unavailable');
                assert.equal(calls.notifications[0].options.type, 'warning');
                assert.equal(calls.notifications[0].options.autohide, false);
                assert.equal(calls.prevented, true);
                assert.equal(calls.stopped, true);
            });
        }

        test(`${kind} ${method} still opens and submits a valid fragment`, async() => {
            const html = kind === 'activity' ? 'Confirm copy?' : '<div class="import_form">Selection</div>';
            const fixture = await createFixture(html, kind, method);
            fixture.resolve();
            await fixture.pending;
            const {calls, course, handlers, item} = fixture;
            assert.equal(calls.modals.length, 1);
            assert.equal(calls.modals[0].body, html);
            assert.equal(calls.shown, true);
            assert.equal(calls.binds, 1);
            assert.equal(calls.notifications.length, 0);
            assert.equal(course.clipboard, item);
            handlers.shown();
            assert.equal(calls.templateJs, 1);
            handlers.save({preventDefault: () => assert.fail('valid selection was rejected')});
            assert.equal(calls.requests.length, 1);
            assert.equal(calls.requests[0].methodname, 'block_sharing_cart_restore_item_from_sharing_cart_into_section');
            assert.equal(calls.requests[0].args.itemid, 12);
            assert.equal(course.clipboard, null);
        });
    }
}

test('blank response still warns after the clipboard target is disconnected', async() => {
    const fixture = await createFixture('', 'activity', 'clipboard');
    fixture.target.isConnected = false;
    fixture.resolve();
    await fixture.pending;
    assert.equal(fixture.calls.notifications.length, 1);
    assert.equal(fixture.calls.modals.length, 0);
    assert.equal(fixture.calls.requests.length, 0);
    assert.equal(fixture.course.clipboard, fixture.item);
});

test('valid response from a disconnected clipboard target does not open a stale modal', async() => {
    const fixture = await createFixture('Confirm copy?', 'activity', 'clipboard');
    fixture.target.isConnected = false;
    fixture.resolve();
    await fixture.pending;
    assert.equal(fixture.calls.notifications.length, 0);
    assert.equal(fixture.calls.modals.length, 0);
    assert.equal(fixture.calls.requests.length, 0);
    assert.equal(fixture.course.clipboard, fixture.item);
});
