import { ICONS, VisualEditor, h } from '../editor/visual_editor.js';
import { FormViewModel } from '../form_view/model.js';

/* stimulusFetch: 'lazy' */
/*
 * The visual editor of a form view (templates/admin/_form_visual.html.twig). The HTML in the textarea
 * is all there is: this reads it into groups of fields (form_view/model.js) and writes each change
 * back in it through form-editor, which posts it.
 * - The groups are laid out as in the form, each with its fields; under them the fields the layout
 *   does not place, which the form shows after it.
 * - A field is dragged within its group, to another one or out of all; the same by the settings of
 *   the group chosen, with the keyboard or on a touch screen.
 * - A layout holding anything the editor does not write is changed in its HTML tab only.
 */
export default class extends VisualEditor {
    static targets = ['add', 'broken', 'area', 'canvas', 'empty', 'panel', 'tray', 'trayEmpty'];
    static values = { catalogue: Object, texts: Object };

    connect() {
        this.selected = null;
        this.dragged = null;
        this.startHistory();
        this.load(this.textarea.value);
    }

    get groups() {
        return this.content.groups;
    }

    /** The fields the layout does not place, in the order of the form. */
    get left() {
        const placed = this.groups.flatMap(({ fields }) => fields);

        return Object.keys(this.catalogueValue.fields).filter((name) => !placed.includes(name));
    }

    load(text) {
        this.source = text;
        this.model = new FormViewModel(text);
        const { valid } = this.model;
        this.brokenTarget.hidden = valid;
        this.areaTarget.hidden = !valid;
        this.addTarget.disabled = !valid;
        this.content = this.model.data;
        if (null !== this.selected && this.selected >= this.groups.length) {
            this.selected = null;
        }
        this.draw();
        this.drawPanel();
    }

    draw() {
        this.boxes = this.groups.map((group, index) => this.box(group, index));
        const rows = [];
        this.groups.forEach(({ beside }, index) => {
            if (beside) {
                rows.at(-1).push(this.boxes[index]);
            } else {
                rows.push([this.boxes[index]]);
            }
        });
        this.canvasTarget.replaceChildren(...rows.map((row) => (row.length > 1 ? h('div', { class: 'md-columns' }, ...row) : row[0])));
        this.emptyTarget.hidden = this.groups.length > 0;
        this.trayTarget.replaceChildren(...this.left.map((name) => this.chip(name)));
        this.trayEmptyTarget.hidden = this.left.length > 0;
    }

    box(group, index) {
        const chosen = index === this.selected;

        return h('section', { class: `md-visual__box${group.framed ? '' : ' md-visual__box--bare'}${chosen ? ' md-visual__box--chosen' : ''}`, 'data-group': index, 'aria-label': this.name(group), onclick: () => this.choose(index) },
            h('button', { type: 'button', class: 'md-visual__choose', 'aria-pressed': String(chosen) },
                group.title ? h('strong', {}, group.title) : h('span', { class: 'gv-muted' }, this.name(group))),
            h('ul', { class: `md-visual__fields${group.columns ? ' md-columns' : ''}` }, ...group.fields.map((name) => this.chip(name))),
            0 === group.fields.length ? h('p', { class: 'gv-muted' }, this.t('drop')) : null);
    }

    chip(name) {
        const field = this.catalogueValue.fields[name];
        const chip = h('li', {
            class: 'md-visual__field', draggable: 'true', title: this.t('drag'), 'data-field': name,
            ondragstart: (event) => {
                this.dragged = name;
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', this.label(name));
                chip.classList.add('md-visual__tile--dragged');
            },
            ondragend: () => {
                this.dragged = null;
                chip.classList.remove('md-visual__tile--dragged');
                this.mark(null);
            },
        }, h('span', { 'aria-hidden': 'true', class: 'md-visual__grip', html: ICONS.grip }),
        h('span', {}, this.label(name), field?.required ? h('abbr', { class: 'gv-form-required', title: this.t('required') }, ' *') : null),
        h('small', { class: 'gv-muted' }, field?.type ?? ''));

        return chip;
    }

    label(name) {
        return this.catalogueValue.fields[name]?.label ?? name;
    }

    name({ title, framed }) {
        return title || this.t(framed ? 'untitled' : 'bare');
    }

    choose(index) {
        if (index !== this.selected) {
            const focused = this.boxes.findIndex((box) => box.contains(document.activeElement));
            this.selected = index;
            this.last = { key: null, at: 0 };
            this.draw();
            this.drawPanel();
            if (focused >= 0) {
                this.focusGroup(focused);
            }
        }
    }

    focusGroup(index) {
        (this.boxes[Math.min(index, this.boxes.length - 1)]?.querySelector('.md-visual__choose') ?? this.addTarget).focus();
    }

    add() {
        this.selected = this.groups.length;
        if (this.change((model) => model.addGroup(this.t('new_group')))) {
            const title = this.panelTarget.querySelector('[data-key="title"]');
            title?.focus();
            title?.select();
        }
    }

    removeGroup(index) {
        this.selected = null;
        if (this.change((model) => model.removeGroup(index))) {
            this.say(this.t('group_removed'));
            this.focusGroup(index);
        }
    }

    moveGroup(from, to) {
        this.selected = to;
        if (this.change((model) => model.moveGroup(from, to))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    place(field, index, position) {
        if (this.change((model) => model.place(field, index, position))) {
            this.say(this.t('placed', { tile: this.label(field), group: this.name(this.groups[index]) }));
        }
    }

    unplace(field) {
        if (this.change((model) => model.unplace(field))) {
            this.say(this.t('unplaced', { tile: this.label(field) }));
        }
    }

    // Dragging: to a group, before one of its fields or after them all; to the fields left out.

    dragOver(event) {
        if (null !== this.dragged) {
            const place = this.placeAt(event);
            this.mark(place);
            if (null !== place) {
                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
            }
        }
    }

    dragLeave(event) {
        if (!event.currentTarget.contains(event.relatedTarget)) {
            this.mark(null);
        }
    }

    drop(event) {
        const place = null === this.dragged ? null : this.placeAt(event);
        const field = this.dragged;
        this.dragged = null;
        this.mark(null);
        if (null === place) {
            return;
        }
        event.preventDefault();
        if (null !== place.group) {
            this.place(field, place.group, place.position);
        } else if (!this.left.includes(field)) {
            this.unplace(field);
        }
    }

    placeAt(event) {
        if (this.trayTarget.parentElement.contains(event.target)) {
            return { group: null };
        }
        const group = this.boxes.findIndex((box) => box.contains(event.target));
        if (group < 0) {
            return null;
        }
        const position = this.chips(group).findIndex((chip) => {
            const box = chip.getBoundingClientRect();
            const before = this.groups[group].columns ? event.clientX < box.left + box.width / 2 : event.clientY < box.top + box.height / 2;

            return event.clientY < box.top || (event.clientY <= box.bottom && before);
        });

        return { group, position: position < 0 ? this.groups[group].fields.length : position };
    }

    chips(group) {
        return [...this.boxes[group].querySelectorAll('[data-field]')];
    }

    mark(place) {
        this.boxes.forEach((box, group) => {
            const here = group === place?.group;
            box.classList.toggle('md-visual__box--over', here);
            const chips = this.chips(group);
            chips.forEach((chip, index) => {
                chip.classList.toggle('md-visual__column--before', here && index === place.position);
                chip.classList.toggle('md-visual__column--after', here && index === chips.length - 1 && place.position === chips.length);
            });
        });
        this.trayTarget.parentElement.classList.toggle('md-visual__box--over', null === (place?.group ?? null) && null !== place);
    }

    // The panel: the settings of the group chosen.

    drawPanel() {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        const group = null === this.selected ? null : this.groups[this.selected];
        this.panelTarget.replaceChildren(...(group ? this.groupPanel(group, this.selected) : [h('p', { class: 'gv-muted' }, this.t('hint'))]));
        if (focused) {
            const again = [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused && !control.disabled);
            (again ?? this.panelTarget.querySelector('[data-key="done"]'))?.focus();
        }
    }

    groupPanel(group, index) {
        const name = this.name(group);
        const set = (key, value, options) => this.change((model) => model.setGroup(index, key, value), options);
        const tool = (key, action, tile, icon, run, disabled = false) => {
            const label = this.t(action, { tile });

            return h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: label, 'aria-label': label, disabled, 'data-key': key, html: ICONS[icon], onclick: run });
        };
        const flag = (key, label) => h('label', { class: 'md-visual__check' },
            h('input', { type: 'checkbox', 'data-key': key, checked: group[key], onchange: ({ target }) => set(key, target.checked) }), ` ${label}`);
        const title = h('input', { type: 'text', class: 'gv-form-control', 'data-key': 'title', autocomplete: 'off', value: group.title, oninput: () => set('title', title.value, { key: `title-${index}`, panel: false }) });
        const elsewhere = this.groups.flatMap((other, i) => (i === index ? [] : other.fields.map((field) => ({ value: field, label: this.label(field), group: this.name(other) }))));
        const options = [...this.left.map((field) => ({ value: field, label: this.label(field) })), ...elsewhere];

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, name)),
            h('div', { class: 'md-visual__panel-tools' },
                tool('earlier', 'earlier', name, 'up', () => this.moveGroup(index, index - 1), 0 === index),
                tool('later', 'later', name, 'down', () => this.moveGroup(index, index + 1), index === this.groups.length - 1),
                tool('remove', 'remove', name, 'remove', () => this.removeGroup(index)),
                h('button', { type: 'button', class: 'md-text-btn', 'data-key': 'done', onclick: () => {
                    this.choose(null);
                    this.focusGroup(index);
                } }, this.t('done'))),
            h('div', { class: 'md-visual__settings' },
                group.framed ? this.row('title', this.t('title'), title, this.t('title_help')) : null,
                h('fieldset', { class: 'md-visual__group' },
                    flag('framed', this.t('framed')),
                    group.framed && true === this.groups[index - 1]?.framed ? flag('beside', this.t('beside')) : null,
                    flag('columns', this.t('columns'))),
                h('fieldset', { class: 'md-visual__group' },
                    h('legend', { class: 'gv-form-label' }, this.t('fields')),
                    ...group.fields.map((field, i) => h('div', { class: 'md-visual__item md-visual__item--labelled' },
                        h('span', {}, this.label(field)),
                        // Its key follows the field, and so does the focus.
                        tool(`up-${field}`, 'earlier', this.label(field), 'up', () => this.place(field, index, i - 1), 0 === i),
                        tool(`down-${field}`, 'later', this.label(field), 'down', () => this.place(field, index, i + 2), i === group.fields.length - 1),
                        this.removeButton(`out-${field}`, this.label(field), () => this.unplace(field)))),
                    options.length > 0 ? this.select('add-field', this.t('add_field'), options, '', (field) => this.place(field, index), this.t('add_field'), true) : null)),
        ];
    }
}
