import { BlockModel } from '../block/model.js';
import { ListEditor } from '../editor/list_editor.js';
import { h } from '../editor/visual_editor.js';

/* stimulusFetch: 'lazy' */
/*
 * The visual editor of a workspace's block (templates/admin/_block_visual.html.twig). The YAML in the
 * textarea is all there is: this reads it (block/model.js) and writes each change back in it through
 * form-editor, which posts it.
 * - The items of a menu are a list, in its order, and the preview is the block as the admin sees it,
 *   or as a member of the role chosen would (editor/list_editor.js). A text or a tile has no list.
 * - The panel has the settings of the item chosen or, with none, of the block.
 * - What it offers comes from the catalogue (BlockEditorController). A name it does not know is kept
 *   and shown as written: only the server says what is wrong.
 */
const ADDRESS = 'https://';

export default class extends ListEditor {
    static targets = ['add', 'address', 'menu', 'role'];

    read(text) {
        return new BlockModel(text);
    }

    get items() {
        return this.content.items ?? [];
    }

    moveItem(model, from, to) {
        model.moveItem(from, to);
    }

    removeItem(model, index) {
        model.removeItem(index);
    }

    draw() {
        const { valid } = this.model;
        const { maxItems } = this.catalogueValue;
        this.drawList();
        const isMenu = 'menu' === this.content.type;
        this.menuTargets.forEach((element) => {
            element.hidden = !isMenu;
        });
        this.panelTarget.parentElement.classList.toggle('md-visual__area--alone', !isMenu);

        const full = !valid || this.items.length >= maxItems;
        const options = this.openable();
        this.addTarget.replaceChildren(h('option', { value: '' }, this.t('add')), ...grouped(options));
        this.addTarget.disabled = full || 0 === options.length;
        this.addressTarget.disabled = full;
        this.refresh();
    }

    itemRow(item, index) {
        return this.listRow(index, this.name(item), [
            null === item.kind ? null : this.t(`kind.${item.kind}`),
            this.isGone(item) ? this.t('gone') : null,
            item.visibleTo.length > 0 ? this.t('limited') : null,
        ]);
    }

    /** Of its label, else of what it opens. */
    name(item) {
        return String(item.label || this.catalogueValue.targets[item.kind]?.[item.target] || item.target || this.t('item'));
    }

    isGone({ kind, target }) {
        return null === kind || ('url' !== kind && undefined === this.catalogueValue.targets[kind]?.[target]);
    }

    /** What an item may open: a menu opens each thing once. */
    openable(but = null) {
        const taken = this.items.filter((item) => item !== but).map(({ kind, target }) => `${kind} ${target}`);

        return Object.entries(this.catalogueValue.targets).flatMap(([kind, names]) => Object.entries(names)
            .filter(([name]) => !taken.includes(`${kind} ${name}`))
            .map(([name, label]) => ({ value: `${kind} ${name}`, label, group: this.t(`kinds.${kind}`) })));
    }

    chooseBlock() {
        this.choose(null);
        this.focusPanel();
    }

    add() {
        const { value } = this.addTarget;
        if ('' === value) {
            return;
        }
        const [kind, target] = opened(value);
        this.selected = this.items.length;
        if (this.change((model) => model.addItem({ kind, target }))) {
            this.say(this.t('added', { tile: this.name(this.items[this.selected]) }));
        }
    }

    addAddress() {
        this.selected = this.items.length;
        if (this.change((model) => model.addItem({ kind: 'url', target: ADDRESS, label: this.t('new_address') }))) {
            this.panelTarget.querySelector('[data-key="address"]')?.focus();
        }
    }

    // The preview.

    question() {
        return { definition: this.source, role: this.roleTarget.value };
    }

    showAs() {
        this.refresh();
    }

    // The panel.

    drawPanel() {
        const item = null === this.selected ? null : this.items[this.selected];
        this.showPanel(...(this.model.valid ? (item ? this.itemPanel(item, this.selected) : this.blockPanel()) : []));
    }

    itemPanel(item, index) {
        const name = this.name(item);
        const { targets, maxLabel, maxAddress } = this.catalogueValue;
        const isAddress = 'url' === item.kind;

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, name)),
            this.itemTools(index, name),
            h('div', { class: 'md-visual__settings' },
                isAddress
                    ? this.entry('address', this.t('address'), item.target, (value) => this.change((model) => model.open(index, 'url', value.trim()), { key: `address-${index}`, panel: false }), { type: 'url', maxlength: maxAddress, placeholder: 'https://example.com' }, this.t('address_help'))
                    : this.select('opens', this.t('opens'), this.openable(item), null === item.kind ? '' : `${item.kind} ${item.target}`, (value) => this.change((model) => model.open(index, ...opened(value)))),
                this.entry('label', this.t('label'), item.label, (value) => this.change((model) => model.set('label', '' === value.trim() ? undefined : value, index), { key: `label-${index}`, panel: false }), { maxlength: maxLabel, placeholder: targets[item.kind]?.[item.target] ?? '' }, this.t(isAddress ? 'address_label_help' : 'label_help')),
                this.audience(item.visibleTo, index, isAddress ? 'everyone' : 'everyone_able')),
        ];
    }

    blockPanel() {
        const { type, label, folds, visibleTo } = this.content;
        const { maxLabel } = this.catalogueValue;
        const isMenu = 'menu' === type;

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, this.t('block'))),
            h('div', { class: 'md-visual__settings' },
                this.entry('label', this.t('title'), label, (value) => this.change((model) => model.set('label', value), { key: 'label', panel: false }), { maxlength: maxLabel }, isMenu ? null : this.t('title_help')),
                ...('text' === type ? this.textRows() : []),
                'tile' === type ? this.tileRow() : null,
                !isMenu ? null : h('label', { class: 'md-visual__check' },
                    h('input', { type: 'checkbox', 'data-key': 'folds', checked: folds, onchange: ({ target }) => this.change((model) => model.set('folds', target.checked ? true : undefined)) }), ` ${this.t('folds')}`),
                this.audience(visibleTo, null)),
        ];
    }

    /** The Markdown, and the other blocks it may place: each on a line of its own, where the caret is. */
    textRows() {
        const { blocks, maxText } = this.catalogueValue;
        const box = this.textBox(this.content.text, maxText);
        const options = Object.entries(blocks).map(([value, label]) => ({ value, label }));

        return [
            this.row('text', this.t('text'), box, this.t('text_help')),
            0 === options.length ? null : this.select('place', this.t('place'), options, '', (name) => {
                const caret = box.selectionStart;
                const [before, after] = [box.value.slice(0, caret).trimEnd(), box.value.slice(box.selectionEnd).trimStart()];
                const text = [before, `{block:${name}}`, after].filter(Boolean).join('\n\n');
                if (this.change((model) => model.setText(text))) {
                    this.say(this.t('added', { tile: blocks[name] }));
                }
            }, this.t('place_choose'), true),
        ];
    }

    tileRow() {
        const { tiles } = this.catalogueValue;
        const { dashboard, tile, label: title } = this.content;
        const options = Object.entries(tiles).flatMap(([name, { label, tiles: labels }]) => labels.map((one) => ({ value: `${name} ${one}`, label: one, group: label })));

        return this.select('tile', this.t('tile'), options, dashboard && tile ? `${dashboard} ${tile}` : '', (value) => {
            const [name, one] = opened(value);
            this.change((model) => {
                model.set('dashboard', name);
                model.set('tile', one);
                // The title it had from the tile goes with it.
                if (title === tile) {
                    model.set('label', one);
                }
            });
        });
    }

    textBox(text, max) {
        const box = h('textarea', { class: 'gv-form-control', rows: 10, maxlength: max, 'data-key': 'text', oninput: () => this.change((model) => model.setText(box.value), { key: 'text', panel: false }) });
        box.value = text ?? '';

        return box;
    }

    /** Who sees it: everyone or, once a role or a permission is added, whoever holds one of them. */
    audience(names, index, unlimited = 'everyone') {
        const { roles, permissions } = this.catalogueValue;
        const options = [
            ...Object.entries(roles).map(([value, description]) => ({ value, label: described(value, description), group: this.t('roles') })),
            ...Object.entries(permissions).map(([value, description]) => ({ value, label: described(value, description), group: this.t('permissions') })),
        ].filter(({ value }) => !names.includes(value));

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, this.t('visible_to')),
            0 === names.length ? h('p', {}, this.t(unlimited)) : null,
            ...names.map((name) => h('div', { class: 'md-visual__item md-visual__item--labelled' },
                h('span', { title: roles[name] ?? permissions[name] ?? null }, name),
                this.removeButton(`visible-${name}`, name, () => this.change((model) => model.unshow(name, index))))),
            this.select('visible-add', this.t('visible_add'), options, '', (name) => this.change((model) => model.show(name, index)), this.t('visible_add'), true),
            h('p', { class: 'gv-muted' }, this.t('visible_help')));
    }
}

/** The kind and the name of a choice, or a dashboard and its tile: the first of them has no space. */
function opened(value) {
    const [kind, ...name] = value.split(' ');

    return [kind, name.join(' ')];
}

function described(name, description) {
    return description ? `${name} (${description})` : name;
}

function grouped(options) {
    const groups = new Map();
    options.forEach(({ value, label, group }) => {
        if (!groups.has(group)) {
            groups.set(group, h('optgroup', { label: group }));
        }
        groups.get(group).append(h('option', { value }, label));
    });

    return [...groups.values()];
}
