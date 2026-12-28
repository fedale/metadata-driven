import assert from 'node:assert/strict';
import { test } from 'node:test';
import { GridViewModel } from '../../assets/grid_view/model.js';

const SOURCE = `# The list of the books.
columns:
  - title # the first
  - { field: price, label: Price }
  # Joined.
  - { name: author, template: '{first} {last}' }
sort: { author: desc, created_at: asc }
page_size: 50
`;

function changed(source, change) {
    const model = new GridViewModel(source);
    assert.equal(model.valid, true);
    change(model);

    return model.toString();
}

test('reads the columns, the sort and the page size', () => {
    assert.deepEqual(new GridViewModel(SOURCE).data, {
        columns: [{ field: 'title' }, { field: 'price', label: 'Price' }, { name: 'author', template: '{first} {last}' }],
        sort: [{ key: 'author', direction: 'desc' }, { key: 'created_at', direction: 'asc' }],
        pageSize: 50,
        board: null,
        options: {},
    });
});

test('writes nothing else than the change', () => {
    assert.equal(changed(SOURCE, (model) => model.setColumn(1, ['label'], 'Price (€)')), SOURCE.replace('label: Price', 'label: Price (€)'));
});

test('a column is a name until it has a setting', () => {
    const hidden = changed(SOURCE, (model) => model.setColumn(0, ['hidden'], true));
    assert.equal(hidden, SOURCE.replace('- title #', '- { field: title, hidden: true } #'));
    assert.equal(changed(hidden, (model) => model.setColumn(0, ['hidden'], undefined)), SOURCE);
    assert.equal(changed(SOURCE, (model) => model.setColumn(0, ['hidden'], undefined)), SOURCE);
});

test('the options go away with the last of them', () => {
    const toned = changed('columns:\n  - state\n', (model) => {
        model.setColumn(0, ['renderer'], 'badge');
        model.setColumn(0, ['options', 'tones', '1'], 'danger');
        model.setColumn(0, ['options', 'tones', 'true'], 'info');
    });
    assert.equal(toned, 'columns:\n  - { field: state, renderer: badge, options: { tones: { \'1\': danger, "true": info } } }\n');
    assert.equal(changed(toned, (model) => {
        model.setColumn(0, ['options', 'tones', 'true'], undefined);
        model.setColumn(0, ['options', 'tones', '1'], undefined);
    }), 'columns:\n  - { field: state, renderer: badge }\n');
    // Written by hand as a number, it is the same value.
    assert.equal(changed('columns:\n  - { field: state, renderer: badge, options: { tones: { 1: info } } }\n', (model) => model.setColumn(0, ['options', 'tones', '1'], 'danger')), 'columns:\n  - { field: state, renderer: badge, options: { tones: { 1: danger } } }\n');
});

test('adds, moves and removes the columns', () => {
    assert.equal(changed(SOURCE, (model) => model.addColumn({ field: 'isbn' })), SOURCE.replace("{last}' }\n", "{last}' }\n  - isbn\n"));
    assert.equal(changed('', (model) => model.addColumn({ field: 'isbn' })), 'columns:\n  - isbn\n');
    assert.equal(changed('columns: []\n', (model) => model.addColumn({ name: 'both', label: 'Both', template: '{a} {b}' })), 'columns:\n  - { name: both, label: Both, template: "{a} {b}" }\n');
    assert.equal(changed('columns: [a, b, c]\n', (model) => model.moveColumn(0, 2)), 'columns: [ b, c, a ]\n');
    assert.equal(changed('columns:\n  - a\n  - b\n', (model) => model.removeColumn(0)), 'columns:\n  - b\n');
});

test('the sort follows its column', () => {
    assert.deepEqual(Object.keys(new GridViewModel(changed(SOURCE, (model) => model.renameColumn(2, 'writer'))).document.toJS().sort), ['writer', 'created_at']);
    assert.match(changed(SOURCE, (model) => model.removeColumn(2)), /^sort: \{ created_at: asc \}$/m);
    assert.match(changed(SOURCE, (model) => model.setColumn(2, ['sortable'], false)), /^sort: \{ created_at: asc \}$/m);
    assert.doesNotMatch(changed('columns: [a, b]\nsort: { a: asc }\n', (model) => model.removeColumn(0)), /sort/);
});

test('changes the order and the page size', () => {
    assert.match(changed(SOURCE, (model) => model.changeSort('author', 'title')), /^sort: \{ title: desc, created_at: asc \}$/m);
    assert.match(changed(SOURCE, (model) => model.moveSort(1, 0)), /^sort: \{ created_at: asc, author: desc \}$/m);
    assert.match(changed(SOURCE, (model) => model.addSort('author', 'asc')), /^sort: \{ author: asc, created_at: asc \}$/m);
    assert.equal(changed('columns: [a]\n', (model) => model.addSort('a')), 'columns: [ a ]\nsort: { a: asc }\n');
    assert.doesNotMatch(changed(SOURCE, (model) => model.setPageSize(undefined)), /page_size/);
});

test('sets the board, and takes it away with its lanes', () => {
    const grouped = changed('columns: [name]\n', (model) => model.setBoard(['group_by'], 'stage'));
    assert.equal(grouped, 'columns: [ name ]\nboard:\n  group_by: stage\n');
    const full = changed(grouped, (model) => {
        model.setBoard(['title'], 'name');
        model.setBoard(['total', 'field'], 'amount');
        model.setBoard(['total', 'by'], 'currency');
        model.setBoard(['default'], true);
    });
    assert.equal(full, 'columns: [ name ]\nboard:\n  group_by: stage\n  title: name\n  total: { field: amount, by: currency }\n  default: true\n');
    assert.deepEqual(new GridViewModel(full).data.board, { group_by: 'stage', title: 'name', total: { field: 'amount', by: 'currency' }, default: true });
    assert.equal(changed(full, (model) => model.setBoard(['total', 'by'], undefined)), full.replace(', by: currency', ''));
    assert.equal(changed(full, (model) => model.setBoard(['total', 'field'], undefined)), full.replace('  total: { field: amount, by: currency }\n', ''));
    assert.equal(changed(full, (model) => model.setBoard(['group_by'], undefined)), 'columns: [ name ]\n');
    assert.equal(changed('columns: [name]\n', (model) => model.setBoard(['title'], undefined)), changed('columns: [name]\n', () => {}));
});

test('the title of the board follows its column', () => {
    const source = `${SOURCE}board: { group_by: stage, title: author } # the pipeline\n`;
    assert.equal(changed(source, (model) => model.renameColumn(2, 'writer')).match(/^board.*$/m)[0], 'board: { group_by: stage, title: writer } # the pipeline');
    assert.equal(changed(source, (model) => model.removeColumn(2)).match(/^board.*$/m)[0], 'board: { group_by: stage } # the pipeline');
    assert.equal(changed(source, (model) => model.removeColumn(0)).match(/^board.*$/m)[0], 'board: { group_by: stage, title: author } # the pipeline');
});

test('sets the options of the grid, and takes them away with the last', () => {
    const full = changed('columns: [ name ]\n', (model) => {
        model.setOption('show_export', false);
        model.setOption('page_sizes', [10, 50]);
    });
    assert.equal(full, 'columns: [ name ]\noptions:\n  show_export: false\n  page_sizes: [ 10, 50 ]\n');
    assert.deepEqual(new GridViewModel(full).data.options, { show_export: false, page_sizes: [10, 50] });
    assert.equal(changed(full, (model) => {
        model.setOption('show_export', undefined);
        model.setOption('page_sizes', undefined);
    }), 'columns: [ name ]\n');
    const board = 'columns: [ name ]\nboard: { group_by: stage }\noptions: { renderer: board }\n';
    assert.equal(changed(board, (model) => model.setBoard(['group_by'], undefined)), 'columns: [ name ]\n');
});

test('a text of the grid is a map of the languages', () => {
    const one = changed('columns: [ name ]\n', (model) => model.setText('empty_text', 'it', 'Niente', 'en'));
    assert.equal(one, 'columns: [ name ]\noptions:\n  empty_text: { it: Niente }\n');
    assert.equal(changed(one, (model) => model.setText('empty_text', 'it', undefined, 'en')), 'columns: [ name ]\n');
    const plain = 'columns: [ name ]\noptions: { empty_text: Nothing }\n';
    assert.equal(changed(plain, (model) => model.setText('empty_text', 'it', 'Niente', 'en')), 'columns: [ name ]\noptions: { empty_text: { en: Nothing, it: Niente } }\n');
    assert.equal(changed(plain, (model) => model.setText('empty_text', 'en', undefined, 'en')), 'columns: [ name ]\n');
});

test('quotes a text the server would read as something else', () => {
    assert.equal(changed('columns:\n  - a\n', (model) => model.setColumn(0, ['label'], '2026-01-01')), "columns:\n  - { field: a, label: '2026-01-01' }\n");
});

test('tells what it cannot edit', () => {
    for (const source of ['columns: [a', 'columns: a', 'columns: [[a]]', '- a', 'columns: [1]', 'sort: name', 'board: stage', 'options: a', 'board: { group_by: a, total: b }', 'columns: [&x a, *x]']) {
        assert.equal(new GridViewModel(source).valid, false, source);
    }
    for (const source of ['', '# nothing\n', 'columns:\n', 'columns: [a]\nother: 1\n', 'columns: [a]\nboard:\n']) {
        assert.equal(new GridViewModel(source).valid, true, source);
    }
});
