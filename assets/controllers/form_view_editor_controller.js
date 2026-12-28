import { blockOf, blocksLeft, chipsOf, groupBox, groupName, groupPanel, groupRows, markGroups, positionAt } from '../editor/groups.js';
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
 * - A block is placed from the settings of a group, then as a field; taken out, it is nowhere.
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
        this.canvasTarget.replaceChildren(...groupRows(this.groups, this.boxes));
        this.emptyTarget.hidden = this.groups.length > 0;
        this.trayTarget.replaceChildren(...this.left.map((name) => this.chip(name)));
        this.trayEmptyTarget.hidden = this.left.length > 0;
    }

    box(group, index) {
        return groupBox(group, index, { chosen: index === this.selected, choose: (one) => this.choose(one), chip: (name) => this.chip(name), t: (key) => this.t(key) });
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
        h('small', { class: 'gv-muted' }, field?.type ?? (null === blockOf(name) ? '' : this.t('block'))));

        return chip;
    }

    label(name) {
        return this.catalogueValue.fields[name]?.label ?? this.catalogueValue.blocks[blockOf(name)] ?? blockOf(name) ?? name;
    }

    name(group) {
        return groupName(group, (key) => this.t(key));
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
            this.say(null === blockOf(field) ? this.t('unplaced', { tile: this.label(field) }) : this.t('removed'));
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

        return { group, position: positionAt(chipsOf(this.boxes[group]), this.groups[group].columns, event) };
    }

    mark(place) {
        markGroups(this.boxes, this.trayTarget.parentElement, place);
    }

    // The panel: the settings of the group chosen.

    drawPanel() {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        const group = null === this.selected ? null : this.groups[this.selected];
        this.panelTarget.replaceChildren(...(group ? this.groupPanel(this.selected) : [h('p', { class: 'gv-muted' }, this.t('hint'))]));
        if (focused) {
            const again = [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused && !control.disabled);
            (again ?? this.panelTarget.querySelector('[data-key="done"]'))?.focus();
        }
    }

    groupPanel(index) {
        return groupPanel(this, {
            groups: this.groups,
            index,
            left: this.left,
            blocks: blocksLeft(this.catalogueValue.blocks, this.groups, this.t('blocks')),
            label: (field) => this.label(field),
            t: (key) => this.t(key),
            set: (key, value, options) => this.change((model) => model.setGroup(index, key, value), options),
            place: (field, position) => this.place(field, index, position),
            unplace: (field) => this.unplace(field),
            move: (to) => this.moveGroup(index, to),
            remove: () => this.removeGroup(index),
            done: () => {
                this.choose(null);
                this.focusGroup(index);
            },
        });
    }
}
