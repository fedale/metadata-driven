import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FormViewModel } from '../../assets/form_view/model.js';

const SOURCE = `<div class="md-columns">
    <fieldset>
        <legend>Book &amp; more</legend>
        {title}
        {isbn}
    </fieldset>
    <fieldset>
        <div class="md-columns">
            {price}
            {published_on}
        </div>
    </fieldset>
</div>
{summary}`;

function changed(source, change) {
    const model = new FormViewModel(source);
    assert.equal(model.valid, true);
    change(model);
    const text = model.toString();
    // What it writes, it reads back.
    assert.equal(new FormViewModel(text).valid, true, text);

    return text;
}

const outline = (source) => new FormViewModel(source).groups.map(({ title, beside, fields }) => `${beside ? '+' : ''}${title}:${fields.join(',')}`);

test('reads the groups, and writes them as they were', () => {
    const model = new FormViewModel(SOURCE);
    assert.deepEqual(model.data.groups, [
        { title: 'Book & more', framed: true, columns: false, beside: false, fields: ['title', 'isbn'] },
        { title: '', framed: true, columns: true, beside: true, fields: ['price', 'published_on'] },
        { title: '', framed: false, columns: false, beside: false, fields: ['summary'] },
    ]);
    assert.equal(model.toString(), SOURCE);
});

test('reads what is written by hand on one line, and what the sanitizer encodes', () => {
    assert.deepEqual(outline('<DIV class=\'md-columns\'><fieldset><legend> {t:who} &#43; L&#39;altro</legend>{ a } {b}</fieldset></DIV>{c}'), ["{t:who} + L'altro:a,b", ':c']);
    assert.deepEqual(new FormViewModel('').groups, []);
    assert.equal(changed('<div class="md-columns">{a}{b}</div>', () => {}), '<div class="md-columns">\n    {a}\n    {b}\n</div>');
});

test('leaves alone what it could not write back', () => {
    for (const source of [
        '<h2>Title</h2>{a}', 'Text {a}', '{a}<!-- note -->', '<div>{a}</div>', '<div class="md-columns wide">{a}</div>', '<fieldset id="x">{a}</fieldset>',
        '<fieldset>{a}<legend>Late</legend></fieldset>', '<fieldset><legend><strong>A</strong></legend>{a}</fieldset>', '<fieldset><legend>{b}</legend>{a}</fieldset>',
        '<fieldset><legend>A &hearts;</legend>{a}</fieldset>', '<div class="md-columns"><fieldset>{a}</fieldset>{b}</div>', '<fieldset><fieldset>{a}</fieldset></fieldset>',
        '{t:kind}{a}', '{a}{a}', '<fieldset>{a}', '{a}</div>', 'columns:\n  - a',
    ]) {
        assert.equal(new FormViewModel(source).valid, false, source);
    }
});

test('moves a field within its group, to another and out of all', () => {
    const three = '<fieldset>{a}{b}{c}</fieldset><fieldset>{d}</fieldset>';
    assert.deepEqual(outline(changed(three, (model) => model.place('a', 0, 2))), [':b,a,c', ':d']);
    assert.deepEqual(outline(changed(three, (model) => model.place('c', 0, 0))), [':c,a,b', ':d']);
    assert.deepEqual(outline(changed(three, (model) => model.place('a', 0))), [':b,c,a', ':d']);
    assert.deepEqual(outline(changed(three, (model) => model.place('b', 1, 0))), [':a,c', ':b,d']);
    assert.deepEqual(outline(changed(three, (model) => model.place('new', 1))), [':a,b,c', ':d,new']);
    assert.deepEqual(outline(changed(three, (model) => model.unplace('d'))), [':a,b,c', ':']);
});

test('the rows of groups stay whole', () => {
    const row = '<div class="md-columns"><fieldset><legend>A</legend>{a}</fieldset><fieldset><legend>B</legend>{b}</fieldset></div><fieldset><legend>C</legend>{c}</fieldset>';
    assert.deepEqual(outline(changed(row, (model) => model.removeGroup(0))), ['B:b', 'C:c']);
    assert.deepEqual(outline(changed(row, (model) => model.moveGroup(1, 0))), ['B:b', '+A:a', 'C:c']);
    assert.deepEqual(outline(changed(row, (model) => model.moveGroup(1, 2))), ['A:a', '+C:c', 'B:b']);
    assert.deepEqual(outline(changed(row, (model) => model.setGroup(2, 'beside', true))), ['A:a', '+B:b', '+C:c']);
    assert.deepEqual(outline(changed(row, (model) => model.setGroup(0, 'beside', true))), ['A:a', '+B:b', 'C:c']);
    assert.deepEqual(outline(changed(row, (model) => model.setGroup(0, 'framed', false))), [':a', 'B:b', 'C:c']);
});

test('a title is a text, whatever is typed', () => {
    assert.deepEqual(outline(changed('', (model) => model.addGroup('a < b & {name} {t:who}'))), ['a < b & name {t:who}:']);
    assert.equal(changed('<fieldset><legend>A</legend>{a}</fieldset>', (model) => model.setGroup(0, 'title', ' ')), '<fieldset>\n    {a}\n</fieldset>');
});

test('places a block as a field, by the name of its token', () => {
    const text = changed(SOURCE, (model) => model.place('block:help', 0, 1));
    assert.match(text, /\{title\}\n\s+\{block:help\}\n\s+\{isbn\}/);
    assert.deepEqual(new FormViewModel(text).data.groups[0].fields, ['title', 'block:help', 'isbn']);
    assert.doesNotMatch(changed(text, (model) => model.unplace('block:help')), /block/);
    // Not in a title, where a menu can't be.
    assert.match(changed(SOURCE, (model) => model.setGroup(0, 'title', 'A {block:help}')), /<legend>A block:help<\/legend>/);
    assert.equal(new FormViewModel('<fieldset><legend>{block:help}</legend>{title}</fieldset>').valid, false);
});
