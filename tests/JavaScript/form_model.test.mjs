import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FormModel } from '../../assets/form/model.js';

const SOURCE = `# Who signs up.
label: User registration
object: account # the root
fields: [ username, email, city ]
required: [ city ]
service_fields:
  - { name: terms, type: boolean, label: I accept, required: true }
layout: |
  <fieldset><legend>Sign-in</legend>{username} {email}</fieldset>
  {city}
  <p>{ terms }</p>
sections:
  # One each.
  - name: profile
    label: Profile
    object: profile
    via: account
    layout: '<div class="md-columns">{city} {zipcode}</div> {phones}'
    sections:
      - { name: phones, label: Phones, object: phone, via: profile, mode: many, min: 1, inline: true }
  - name: qualifications
    label: Qualifications
    object: qualification
    via: account
    mode: many
`;
const ALL = ['username', 'email', 'city', 'notes'];

function changed(source, change) {
    const model = new FormModel(source);
    assert.equal(model.valid, true);
    change(model);
    const text = model.toString();
    assert.equal(new FormModel(text).valid, true, text);

    return text;
}

test('reads the nodes', () => {
    const { data } = new FormModel(SOURCE);
    assert.deepEqual(data.fields, ['username', 'email', 'city']);
    assert.deepEqual(data.sections.map(({ name }) => name), ['profile', 'qualifications']);
    assert.equal(data.sections[0].fields, undefined);
    assert.deepEqual(data.sections[0].sections[0], { name: 'phones', label: 'Phones', object: 'phone', via: 'profile', mode: 'many', min: 1, inline: true, required: [], service_fields: [], sections: [] });
});

test('writes nothing else than the change', () => {
    assert.equal(changed(SOURCE, () => {}), SOURCE);
    assert.equal(changed(SOURCE, (model) => model.set([], 'label', 'Sign up')), SOURCE.replace('User registration', 'Sign up'));
    assert.equal(changed(SOURCE, (model) => model.set([0, 0], 'min', 2)), SOURCE.replace('min: 1', 'min: 2'));
    assert.equal(changed(SOURCE, (model) => model.set([0], 'label', '2026-01-01')), SOURCE.replace('label: Profile', "label: '2026-01-01'"));
});

test('a new key goes where the reference lists it', () => {
    assert.equal(changed(SOURCE, (model) => model.set([], 'description', 'Data.')), SOURCE.replace('object: account', 'description: Data.\nobject: account'));
    assert.equal(changed(SOURCE, (model) => model.set([1], 'max', 3)), `${SOURCE}    max: 3\n`);
    assert.equal(changed(SOURCE, (model) => model.set([0], 'mode', 'many')), SOURCE.replace("via: account\n    layout", "via: account\n    mode: many\n    layout"));
});

test('lists the fields once one is changed', () => {
    const plain = 'label: A\nobject: a\nsections: []\n';
    assert.equal(changed(plain, (model) => model.removeField([], 'email', ALL)), 'label: A\nobject: a\nfields: [ username, city, notes ]\nsections: []\n');
    assert.equal(changed(plain, (model) => model.moveField([], 3, 0, ALL)), 'label: A\nobject: a\nfields: [ notes, username, email, city ]\nsections: []\n');
    assert.equal(changed(plain, (model) => model.showAll([], ALL, false)), 'label: A\nobject: a\nfields: [ username, email, city, notes ]\nsections: []\n');
    assert.equal(changed(SOURCE, (model) => model.addField([], 'notes', ALL)), SOURCE.replace('city ]\nreq', 'city, notes ]\nreq'));
    // One a line, with their comments.
    assert.equal(changed('object: a\nfields:\n  - username # who\n  - email\n', (model) => model.moveField([], 1, 0, ALL)), 'object: a\nfields:\n  - email\n  - username # who\n');
});

test('a field taken away leaves the required ones and the layout', () => {
    const text = changed(SOURCE, (model) => model.removeField([], 'city', ALL));
    assert.equal(text, SOURCE.replace(', city ]', ' ]').replace('required: [ city ]\n', '').replace('  {city}\n', ''));
    assert.match(changed(SOURCE, (model) => model.removeField([], 'email', ALL)), /\{username\}<\/fieldset>/);
    assert.match(changed(SOURCE, (model) => model.removeField([0], 'city', ['city', 'zipcode'])), /<div class="md-columns"> \{zipcode\}<\/div>/);
    assert.doesNotMatch(changed('object: a\nlayout: "{email}"\n', (model) => model.removeField([], 'email', ALL)), /layout/);
});

test('every field again, but the system ones', () => {
    assert.equal(changed('object: a\nfields: [ email, active ]\nlayout: "{active} {email}"\n', (model) => model.showAll([], ALL, true)), 'object: a\nlayout: " {email}"\n');
});

test('requires a field', () => {
    assert.equal(changed(SOURCE, (model) => model.require([], 'email', true)), SOURCE.replace('required: [ city ]', 'required: [ city, email ]'));
    assert.equal(changed(SOURCE, (model) => model.require([], 'city', false)), SOURCE.replace('required: [ city ]\n', ''));
    assert.equal(changed('object: a\nsections: []\n', (model) => model.require([], 'city', true)), 'object: a\nrequired: [ city ]\nsections: []\n');
});

test('changes the service fields', () => {
    assert.equal(changed(SOURCE, (model) => model.setService([], 0, 'ask', 'create')), SOURCE.replace('required: true }', 'required: true, ask: create }'));
    assert.equal(changed(SOURCE, (model) => model.renameService([], 0, 'privacy')), SOURCE.replace('name: terms', 'name: privacy').replace('{ terms }', '{privacy}'));
    assert.equal(changed(SOURCE, (model) => model.removeService([], 0)), SOURCE.replace(/service_fields:\n.*\n/, '').replace('{ terms }', ''));
    assert.equal(changed('object: a\nsections: []\n', (model) => model.addService([], { name: 'ok', type: 'boolean', label: 'Ok' })), 'object: a\nservice_fields:\n  - { name: ok, type: boolean, label: Ok }\nsections: []\n');
    // What it has of its own stays.
    const own = 'object: a\nservice_fields:\n  - { name: code, type: text, settings: { pattern: "[A-Z]{2}" } }\n  - { name: ok, type: boolean }\n';
    assert.equal(changed(own, (model) => model.setService([], 0, 'label', 'Code')), own.replace('type: text,', 'type: text, label: Code,'));
    assert.match(changed(own, (model) => model.moveService([], 1, 0)), /ok, type: boolean \}\n.*code/);
});

test('adds, moves and removes the sections', () => {
    const section = { name: 'notes', label: 'Notes', object: 'note', via: 'account', mode: 'many' };
    const added = '- name: notes\n    label: Notes\n    object: note\n    via: account\n    mode: many\n';
    assert.equal(changed(SOURCE, (model) => model.addSection([], section)), `${SOURCE}  ${added}`);
    assert.equal(changed('object: a\n', (model) => model.addSection([], section)), `object: a\nsections:\n  ${added}`);
    assert.equal(changed('object: a\nsections: []\n', (model) => model.addSection([], section)), `object: a\nsections:\n  ${added}`);
    // Inside a section written on one line.
    assert.deepEqual(new FormModel(changed(SOURCE, (model) => model.addSection([0, 0], section))).data.sections[0].sections[0].sections[0].name, 'notes');
    assert.deepEqual(new FormModel(changed(SOURCE, (model) => model.moveSection([1], 0))).data.sections.map(({ name }) => name), ['qualifications', 'profile']);
    const without = changed(SOURCE, (model) => model.removeSection([0, 0]));
    assert.doesNotMatch(without, /phones/);
    assert.equal(new FormModel(without).data.sections.length, 2);
    assert.doesNotMatch(changed('object: a\nsections:\n  - { name: b }\n', (model) => model.removeSection([0])), /sections/);
});

test('renames a section in the layout that places it', () => {
    const text = changed(SOURCE, (model) => model.renameSection([0, 0], 'numbers'));
    assert.equal(text, SOURCE.replace('{phones}', '{numbers}').replace('name: phones', 'name: numbers'));
});

test('one record or many, and how the fields are laid out', () => {
    assert.equal(changed(SOURCE, (model) => model.setMany([0, 0], false)), SOURCE.replace(', mode: many, min: 1', ''));
    assert.equal(changed(SOURCE, (model) => model.setMany([0], true)), SOURCE.replace("via: account\n    layout", "via: account\n    mode: many\n    layout"));
    assert.equal(changed(SOURCE, (model) => model.arrange([0, 0], '3')), SOURCE.replace('inline: true', 'columns: 3'));
    assert.equal(changed(SOURCE, (model) => model.arrange([0, 0], '1')), SOURCE.replace(', inline: true', ''));
    assert.equal(changed('object: a\ncolumns: 2\n', (model) => model.arrange([], 'inline')), 'object: a\ninline: true\n');
});

test('lays a node out in groups, and back', () => {
    const plain = 'object: a # it\ncolumns: 2\nsections: []\n';
    const grouped = `object: a # it
layout: |
  <fieldset>
      <legend>Data</legend>
      <div class="md-columns">
          {email}
          {city}
      </div>
  </fieldset>
sections: []
`;
    assert.equal(changed(plain, (model) => model.startGroups([], 'Data', ['email', 'city'])), grouped);
    // One excludes the others.
    assert.equal(changed(grouped, (model) => model.arrange([], '3')), 'object: a # it\ncolumns: 3\nsections: []\n');
    assert.doesNotMatch(changed(SOURCE, (model) => model.startGroups([0, 0], 'Data', ['number'])), /inline/);
});

test('changes the groups of a layout, and only those', () => {
    const source = `# Kept.
object: a
sections:
  - name: b
    object: b # this too
    layout: "{one} {two}" # and this
    sections:
      - { name: rows, object: c }
`;
    const text = changed(source, (model) => model.changeGroups([0], (groups) => {
        groups.addGroup('Rows');
        groups.place('rows', 1);
        groups.place('two', 1, 0);
    }));
    assert.deepEqual(new FormModel(text).data.sections[0].layout, '{one}\n<fieldset>\n    <legend>Rows</legend>\n    {two}\n    {rows}\n</fieldset>\n');
    for (const comment of ['# Kept.', '# this too', '# and this']) {
        assert.ok(text.includes(comment), text);
    }
    // A section placed is renamed and taken away with its token, whatever group it is in.
    assert.match(changed(text, (model) => model.renameSection([0, 0], 'lines')), /\{lines\}/);
    assert.doesNotMatch(changed(text, (model) => model.removeSection([0, 0])), /\{rows\}/);
    // Without groups there is no layout.
    assert.doesNotMatch(changed(text, (model) => model.changeGroups([0], (groups) => {
        groups.removeGroup(1);
        groups.removeGroup(0);
    })), /layout/);
});

test('another relation is no field of the section any more', () => {
    assert.equal(changed('object: a\nsections:\n  - { name: b, object: b, via: a, fields: [ c, other ], required: [ other ] }\n', (model) => model.setVia([0], 'other')),
        'object: a\nsections:\n  - { name: b, object: b, via: other, fields: [ c ] }\n');
});

test('starts over with an object', () => {
    assert.equal(changed(SOURCE, (model) => model.begin({ label: 'Pet', object: 'pet' })), 'label: Pet\nobject: pet\n');
    assert.equal(changed('', (model) => model.begin({ label: 'Pet', object: 'pet' })), 'label: Pet\nobject: pet\n');
});

test('tells what it cannot edit', () => {
    for (const source of ['label: [a', '- a', 'a', 'fields: a', 'fields: [[a]]', 'sections: a', 'sections: [a]', 'sections: [{ sections: a }]', 'service_fields: [a]', 'required: [1]', 'label: { a: b }', 'fields: [&x a, *x]']) {
        assert.equal(new FormModel(source).valid, false, source);
    }
    for (const source of ['', '# nothing\n', 'label: A\nobject:\n', 'object: a\nother: 1\n', 'object: a\nsections:\nfields:\n']) {
        assert.equal(new FormModel(source).valid, true, source);
    }
});
