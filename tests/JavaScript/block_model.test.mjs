import assert from 'node:assert/strict';
import { test } from 'node:test';
import { BlockModel } from '../../assets/block/model.js';

const MENU = `# The sales people's.
type: menu
label: Sales
items:
  - { object: deal } # first
  - { view: deal.won, label: Won }
  - page: members
    visible_to: [ ROLE_BOSS, admin.members ]
`;

function changed(source, change) {
    const model = new BlockModel(source);
    assert.equal(model.valid, true);
    change(model);

    return model.toString();
}

test('reads a menu and its items', () => {
    assert.deepEqual(new BlockModel(MENU).data, {
        type: 'menu', label: 'Sales', folds: false, text: undefined, dashboard: undefined, tile: undefined, visibleTo: [],
        items: [
            { kind: 'object', target: 'deal', label: undefined, visibleTo: [] },
            { kind: 'view', target: 'deal.won', label: 'Won', visibleTo: [] },
            { kind: 'page', target: 'members', label: undefined, visibleTo: ['ROLE_BOSS', 'admin.members'] },
        ],
    });
});

test('is not edited by its parts without the shape of a block', () => {
    for (const source of ['', '- a', 'type: hologram', 'type: menu\nitems: deal', 'type: menu\nitems: [deal]', 'type: menu\nvisible_to: ROLE_BOSS', 'type: [']) {
        assert.equal(new BlockModel(source).valid, false, source);
    }
    assert.equal(new BlockModel('type: menu').valid, true);
});

test('writes nothing else than the change', () => {
    assert.equal(changed(MENU, (model) => model.set('label', 'Won deals', 1)), MENU.replace('label: Won', 'label: Won deals'));
    assert.equal(changed(MENU, (model) => model.moveItem(1, 0)), MENU.replace(/(.*first\n)(.*Won.*\n)/, '$2$1'));
    assert.equal(changed(MENU, (model) => model.removeItem(1)), MENU.replace(/.*Won.*\n/, ''));
});

test('a key goes where the reference lists it', () => {
    assert.equal(changed(MENU, (model) => model.set('folds', true)), MENU.replace('items:', 'folds: true\nitems:'));
    assert.equal(changed(MENU, (model) => model.set('label', 'People', 2)), MENU.replace('    visible_to', '    label: People\n    visible_to'));
});

test('adds an item, the first one too', () => {
    assert.equal(changed(MENU, (model) => model.addItem({ kind: 'form', target: 'order' })), `${MENU}  - { form: order }\n`);
    const url = "  - { url: 'https://example.com/a,b', label: Help }\n";
    assert.equal(changed('type: menu\nlabel: A\n', (model) => model.addItem({ kind: 'url', target: 'https://example.com/a,b', label: 'Help' })), `type: menu\nlabel: A\nitems:\n${url}`);
    assert.equal(changed('type: menu\nlabel: A\nitems: []\n', (model) => model.addItem({ kind: 'url', target: 'https://example.com/a,b', label: 'Help' })), `type: menu\nlabel: A\nitems:\n${url}`);
});

test('an item opens another thing and keeps the rest', () => {
    assert.equal(changed(MENU, (model) => model.open(1, 'form', 'order')), MENU.replace('view: deal.won', 'form: order'));
});

test('is for everyone once the last name is taken away', () => {
    const one = changed(MENU, (model) => model.unshow('ROLE_BOSS', 2));
    assert.equal(one, MENU.replace('ROLE_BOSS, ', ''));
    assert.equal(changed(one, (model) => model.unshow('admin.members', 2)), MENU.replace(/ {4}visible_to.*\n/, ''));
    const block = changed(MENU, (model) => model.show('ROLE_BOSS'));
    assert.equal(block, MENU.replace('items:', 'visible_to: [ ROLE_BOSS ]\nitems:'));
    assert.equal(changed(block, (model) => model.show('admin.members')), block.replace('[ ROLE_BOSS ]', '[ ROLE_BOSS, admin.members ]'));
});

test('writes a text of several lines under a bar', () => {
    const source = 'type: text\nlabel: Welcome\ntext: Hello\n';
    assert.equal(changed(source, (model) => model.setText('**Hi**\n\n- one: 1')), 'type: text\nlabel: Welcome\ntext: |\n  **Hi**\n\n  - one: 1\n');
    assert.equal(changed(source, (model) => model.setText('Bye')), 'type: text\nlabel: Welcome\ntext: Bye\n');
});

test('changes the tile it shows, the keys in their order', () => {
    const tile = 'type: tile\nlabel: Deals\n';
    assert.equal(changed(tile, (model) => {
        model.set('tile', 'Open: now');
        model.set('dashboard', 'sales');
    }), 'type: tile\nlabel: Deals\ndashboard: sales\ntile: "Open: now"\n');
    assert.equal(new BlockModel(`${tile}dashboard: sales\ntile: Won\n`).data.tile, 'Won');
});
