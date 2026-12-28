import { h } from './visual_editor.js';

/*
 * The groups of a layout (form_view/model.js) as the visual editors draw them: a form view's, a
 * node's of a form. "t" gives their texts, "label" the name of a field to show.
 */

/** Each group in its row, those side by side in one. */
export function groupRows(groups, boxes) {
    const rows = [];
    groups.forEach(({ beside }, index) => {
        if (beside) {
            rows.at(-1).push(boxes[index]);
        } else {
            rows.push([boxes[index]]);
        }
    });

    return rows.map((row) => (row.length > 1 ? h('div', { class: 'md-columns' }, ...row) : row[0]));
}

export function groupBox(group, index, { chosen, choose, chip, t }) {
    return h('section', {
        class: `md-visual__box${group.framed ? '' : ' md-visual__box--bare'}${chosen ? ' md-visual__box--chosen' : ''}`, 'data-group': index, 'aria-label': groupName(group, t),
        onclick: (event) => {
            // The box may be inside another one to choose.
            event.stopPropagation();
            choose(index);
        },
    },
    h('button', { type: 'button', class: 'md-visual__choose', 'aria-pressed': String(chosen) },
        group.title ? h('strong', {}, group.title) : h('span', { class: 'gv-muted' }, groupName(group, t))),
    h('ul', { class: `md-visual__fields${group.columns ? ' md-columns' : ''}` }, ...group.fields.map(chip)),
    0 === group.fields.length ? h('p', { class: 'gv-muted' }, t('drop')) : null);
}

export function groupName({ title, framed }, t) {
    return title || t(framed ? 'untitled' : 'bare');
}

/** The blocks no group places yet, by the name of their token. */
export function blocksLeft(blocks, groups, group) {
    const placed = groups.flatMap(({ fields }) => fields);

    return Object.entries(blocks).map(([name, label]) => ({ value: `block:${name}`, label, group })).filter(({ value }) => !placed.includes(value));
}

/** The name of the block a token places, null for a field's. */
export function blockOf(token) {
    return token.startsWith('block:') ? token.slice('block:'.length) : null;
}

/** Among the chips of a group, the one the pointer is before; their number, after them all. */
export function positionAt(chips, columns, event) {
    const position = chips.findIndex((chip) => {
        const box = chip.getBoundingClientRect();
        const before = columns ? event.clientX < box.left + box.width / 2 : event.clientY < box.top + box.height / 2;

        return event.clientY < box.top || (event.clientY <= box.bottom && before);
    });

    return position < 0 ? chips.length : position;
}

export function chipsOf(box) {
    return [...box.querySelectorAll('[data-field]')];
}

/** Marks where the field dragged would go: a group and a position, the tray (group null) or nowhere (null). */
export function markGroups(boxes, tray, place) {
    boxes.forEach((box, group) => {
        const here = group === place?.group;
        box.classList.toggle('md-visual__box--over', here);
        const chips = chipsOf(box);
        chips.forEach((chip, index) => {
            chip.classList.toggle('md-visual__column--before', here && index === place.position);
            chip.classList.toggle('md-visual__column--after', here && index === chips.length - 1 && place.position === chips.length);
        });
    });
    tray?.classList.toggle('md-visual__box--over', null !== place && null === place.group);
}

/**
 * The settings of a group, for the panel of an editor.
 * - left: the fields in no group;
 * - blocks: those that may be placed too, as options;
 * - canUnframe: whether it may lose its frame;
 * - set, place, unplace, move, remove, done: what its controls do.
 */
export function groupPanel(editor, { groups, index, left, blocks = [], label, t, canUnframe = true, set, place, unplace, move, remove, done }) {
    const group = groups[index];
    const name = groupName(group, t);
    const flag = (key, disabled = false) => h('label', { class: 'md-visual__check' },
        h('input', { type: 'checkbox', 'data-key': key, checked: group[key], disabled, onchange: ({ target }) => set(key, target.checked) }), ` ${t(key)}`);
    const title = h('input', { type: 'text', class: 'gv-form-control', 'data-key': 'title', autocomplete: 'off', value: group.title, oninput: () => set('title', title.value, { key: `title-${index}`, panel: false }) });
    const elsewhere = groups.flatMap((other, i) => (i === index ? [] : other.fields.map((field) => ({ value: field, label: label(field), group: groupName(other, t) }))));
    const options = [...left.map((field) => ({ value: field, label: label(field) })), ...elsewhere, ...blocks];

    return [
        h('div', { class: 'md-visual__panel-head' }, h('h2', {}, name)),
        h('div', { class: 'md-visual__panel-tools' },
            editor.tool('earlier', 'earlier', name, 'up', () => move(index - 1), 0 === index),
            editor.tool('later', 'later', name, 'down', () => move(index + 1), index === groups.length - 1),
            editor.tool('remove', 'remove', name, 'remove', remove),
            h('button', { type: 'button', class: 'md-text-btn', 'data-key': 'done', onclick: done }, t('done'))),
        h('div', { class: 'md-visual__settings' },
            group.framed ? editor.row('title', t('title'), title, t('title_help')) : null,
            h('fieldset', { class: 'md-visual__group' },
                flag('framed', group.framed && !canUnframe),
                group.framed && true === groups[index - 1]?.framed ? flag('beside') : null,
                flag('columns')),
            h('fieldset', { class: 'md-visual__group' },
                h('legend', { class: 'gv-form-label' }, t('fields')),
                ...group.fields.map((field, i) => h('div', { class: 'md-visual__item md-visual__item--labelled' },
                    h('span', {}, label(field)),
                    // Its key follows the field, and so does the focus.
                    editor.tool(`up-${field}`, 'earlier', label(field), 'up', () => place(field, i - 1), 0 === i),
                    editor.tool(`down-${field}`, 'later', label(field), 'down', () => place(field, i + 2), i === group.fields.length - 1),
                    editor.removeButton(`out-${field}`, label(field), () => unplace(field)))),
                options.length > 0 ? editor.select('add-field', t('add_field'), options, '', (field) => place(field), t('add_field'), true) : null)),
    ];
}
