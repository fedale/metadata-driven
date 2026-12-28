import { blockOf, blocksLeft, chipsOf, groupBox, groupName, groupPanel, groupRows, markGroups, positionAt } from '../editor/groups.js';
import { ICONS, VisualEditor, h } from '../editor/visual_editor.js';
import { FormModel } from '../form/model.js';
import { FormViewModel } from '../form_view/model.js';

/* stimulusFetch: 'lazy' */
/*
 * The visual editor of a form (templates/admin/_form_structure_visual.html.twig). The YAML in the textarea
 * is all there is: this reads it into nodes, the root and its sections (form/model.js), and writes
 * each change back in it through form-editor, which posts it.
 * - The nodes are cards nested as in the form, each with its fields; under each, the sections it may
 *   have: the objects with a relation pointing at its own.
 * - The panel has the settings of the node chosen. A field is dragged within its node, or moved with
 *   the buttons of the panel, with the keyboard or on a touch screen.
 * - A node laid out in groups shows them in its card, as the editor of the form views does, with its
 *   service fields and its sections among what they place. A layout with other HTML is only told.
 * - A node is named by its path, the position of each section from the root down.
 * - What it offers comes from the catalogue (FormEditor). A value it does not know is kept and shown
 *   as written: only the server says what is wrong.
 */
const NAME = /^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/;

export default class extends VisualEditor {
    static targets = ['broken', 'area', 'start', 'canvas', 'panel'];
    static values = { catalogue: Object, texts: Object };

    connect() {
        this.selected = [];
        this.dragged = null;
        this.startHistory();
        this.load(this.textarea.value);
    }

    /** The path of the node chosen; "group" is the one chosen of its groups, none on another node. */
    get selected() {
        return this.path;
    }

    set selected(path) {
        this.path = path;
        this.group = null;
    }

    load(text) {
        this.source = text;
        this.model = new FormModel(text);
        const { valid } = this.model;
        this.brokenTarget.hidden = valid;
        this.content = valid ? this.model.data : null;
        this.draw();
        this.drawPanel();
    }

    // What the nodes are.

    node(path) {
        return path.reduce((node, index) => node?.sections[index], this.content);
    }

    object(node) {
        return this.catalogueValue.objects[node?.object];
    }

    /** The fields a node shows when it lists none: those of its object, but the system ones and its "via". */
    all(node) {
        return Object.entries(this.object(node)?.fields ?? {}).filter(([name, { system }]) => !system && name !== node.via).map(([name]) => name);
    }

    shown(node) {
        return node.fields ?? this.all(node);
    }

    field(node, name) {
        return this.object(node)?.fields[name];
    }

    label(node, name) {
        return this.field(node, name)?.label ?? name;
    }

    name(node) {
        return String(node.label || node.name || node.object || this.t('section'));
    }

    /** The groups of a node, null when it has no layout, or one with other HTML. */
    groups(node) {
        const { groups } = node.layout ? new FormViewModel(String(node.layout)) : { groups: [] };

        return groups.length > 0 ? groups : null;
    }

    /** What the groups of a node may place: the sections of the root are cards of their own. */
    placeable(node, path) {
        return [...this.shown(node), ...node.service_fields.map(({ name }) => name), ...(0 === path.length ? [] : node.sections.map(({ name }) => name))].filter(Boolean);
    }

    left(node, path) {
        const placed = this.groups(node).flatMap(({ fields }) => fields);

        return this.placeable(node, path).filter((name) => !placed.includes(name));
    }

    /** What a name of a layout stands for. */
    thing(node, name) {
        const named = (list) => list.find((one) => one.name === name);
        const field = this.field(node, name);
        if (field) {
            return { label: field.label, note: field.type, required: field.required || node.required.includes(name) };
        }
        const service = named(node.service_fields);
        if (service) {
            return { label: service.label || name, note: this.t('service'), required: true === service.required };
        }
        const block = blockOf(name);
        if (null !== block) {
            return { label: this.catalogueValue.blocks[block] ?? block, note: this.g('block') };
        }
        const section = named(node.sections);

        return section ? { label: this.name(section), note: this.t('section') } : { label: name, note: '' };
    }

    /** The relation fields of an object pointing at another. */
    relations(object, target) {
        return Object.entries(this.catalogueValue.objects[object]?.fields ?? {}).filter(([, field]) => field.target === target);
    }

    // The cards.

    draw() {
        const known = null !== this.content && undefined !== this.object(this.content);
        this.areaTarget.hidden = !known;
        this.startTarget.hidden = null === this.content || known;
        if (!known) {
            this.drawStart();
            this.canvasTarget.replaceChildren();

            return;
        }
        while (undefined === this.node(this.selected)) {
            this.selected = this.selected.slice(0, -1);
        }
        const groups = this.groups(this.node(this.selected));
        this.group = null === groups || null === this.group ? null : Math.min(this.group, groups.length - 1);
        const { sections } = this.content;
        this.canvasTarget.replaceChildren(
            this.card(this.content, []),
            ...sections.map((section, index) => this.card(section, [index])),
            this.adder(this.content, []));
    }

    /** With no object there is nothing to choose from: that first. */
    drawStart() {
        if (null === this.content) {
            return;
        }
        const objects = Object.entries(this.catalogueValue.objects).map(([value, { plural }]) => ({ value, label: `${plural} (${value})` }));
        this.startTarget.replaceChildren(
            h('p', {}, this.content.object ? this.t('object_unknown', { object: this.content.object }) : this.t('object_none')),
            0 === objects.length ? '' : this.select('start', this.t('start'), objects, '', (object) => this.begin(object)));
    }

    /** Another form altogether: what was written was about nothing there is. */
    begin(object) {
        this.selected = [];
        const { label } = this.catalogueValue.objects[object];
        if (this.change((model) => model.begin({ label, object }))) {
            this.panelTarget.querySelector('[data-key="label"]')?.focus();
        }
    }

    card(node, path) {
        const chosen = same(path, this.selected) && null === this.group;
        const groups = this.groups(node);
        const facts = [node.object, node.via ? this.t('via', { field: this.label(node, node.via) }) : null, 'many' === node.mode ? this.t('many_note') : null, node.layout && null === groups ? this.t('layout_note') : null];
        const columns = node.inline || node.layout ? 1 : node.columns ?? 1;

        return h('section', { class: `md-visual__box${chosen ? ' md-visual__box--chosen' : ''}`, 'data-path': path.join('.'), 'aria-label': this.name(node), onclick: (event) => {
            // Of the cards one inside the other, the one under the pointer.
            event.stopPropagation();
            this.choose(path);
        } },
        h('button', { type: 'button', class: 'md-visual__choose', 'aria-pressed': String(chosen) },
            h('strong', {}, this.name(node)), h('small', { class: 'gv-muted' }, facts.filter(Boolean).join(' · '))),
        ...(null !== groups ? this.grouped(node, path, groups) : [h('ul', { class: `md-visual__fields${node.inline ? ' md-visual__fields--inline' : ''}`, style: columns > 1 ? `--columns: ${columns}` : null },
            ...this.shown(node).map((name, index) => this.chip(node, name, { path, index })),
            ...node.service_fields.map((field) => h('li', { class: 'md-visual__field md-visual__field--service' },
                h('span', {}, field.label || field.name || '', true === field.required ? this.star() : null),
                h('small', { class: 'gv-muted' }, this.t('service')))))]),
        // The sections of the root are cards of their own, after it.
        ...(0 === path.length ? [] : [
            ...node.sections.map((section, index) => this.card(section, [...path, index])),
            this.adder(node, path),
        ]));
    }

    /** The groups of a node, and under them what they leave out. */
    grouped(node, path, groups) {
        const chip = (name) => this.chip(node, name, { path, name });
        const left = this.left(node, path);

        return [
            h('div', { class: 'md-visual__boxes md-visual__groups' }, ...groupRows(groups, groups.map((group, index) => groupBox(group, index, {
                chosen: index === this.group && same(path, this.selected), choose: (one) => this.choose(path, one), chip, t: (key) => this.g(key),
            })))),
            h('button', { type: 'button', class: 'gv-btn md-visual__add-group', onclick: (event) => {
                event.stopPropagation();
                this.addGroup(path);
            } }, this.g('add')),
            h('section', { class: 'md-visual__box md-visual__box--left', 'aria-label': this.g('left') },
                h('h3', {}, this.g('left')),
                h('p', { class: 'gv-muted' }, 0 === left.length ? this.g('left_none') : this.t('left_help')),
                h('ul', { class: 'md-visual__fields md-visual__fields--left' }, ...left.map(chip))),
        ];
    }

    /** A text about the groups. */
    g(key, values = {}) {
        return this.t(`groups.${key}`, values);
    }

    /** What is dragged tells where it is: a position among the fields, or a name among the groups. */
    chip(node, name, dragged) {
        const { label, note, required } = this.thing(node, name);
        const chip = h('li', {
            class: 'md-visual__field', draggable: 'true', title: this.t('drag'), 'data-field': name,
            ondragstart: (event) => {
                event.stopPropagation();
                this.dragged = dragged;
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', label);
                chip.classList.add('md-visual__tile--dragged');
            },
            ondragend: () => {
                this.dragged = null;
                chip.classList.remove('md-visual__tile--dragged');
                this.mark(null);
            },
        }, h('span', { 'aria-hidden': 'true', class: 'md-visual__grip', html: ICONS.grip }),
        h('span', {}, label, required ? this.star() : null),
        h('small', { class: 'gv-muted' }, note));

        return chip;
    }

    star() {
        return h('abbr', { class: 'gv-form-required', title: this.t('required') }, ' *');
    }

    /** The sections a node may have; nothing when there is none, or too many levels of them. */
    adder(node, path) {
        const { objects, maxLevels } = this.catalogueValue;
        const options = path.length >= maxLevels ? [] : Object.keys(objects).flatMap((object) => this.relations(object, node.object).map(([via, { label }]) => ({ value: `${object}.${via}`, label: `${objects[object].plural} (${this.t('via', { field: label })})` })));
        if (0 === options.length) {
            return 0 === path.length ? h('p', { class: 'gv-muted' }, this.t('no_section')) : null;
        }
        const select = this.select(`section-${path.join('.')}`, this.t('add_section', { node: this.name(node) }), options, '', (value) => this.addSection(path, ...value.split('.')), this.t(0 === path.length ? 'add_card' : 'add_inside'), true);
        select.classList.add('md-visual__add-section');
        select.addEventListener('click', (event) => event.stopPropagation());

        return select;
    }

    cardOf(path) {
        return this.canvasTarget.querySelector(`[data-path="${path.join('.')}"]`);
    }

    focusCard(path) {
        this.cardOf(path)?.querySelector('.md-visual__choose').focus();
    }

    focusGroup(path, index) {
        (this.boxes(path)[index]?.querySelector('.md-visual__choose') ?? this.cardOf(path)?.querySelector('.md-visual__choose'))?.focus();
    }

    choose(path, group = null) {
        if (same(path, this.selected) && group === this.group) {
            return;
        }
        const focused = this.canvasTarget.contains(document.activeElement);
        this.selected = path;
        this.group = group;
        this.last = { key: null, at: 0 };
        this.draw();
        this.drawPanel();
        if (focused) {
            this.focusGroup(path, group ?? -1);
        }
    }

    // The sections.

    addSection(path, object, via) {
        const node = this.node(path);
        const { label, plural, fields } = this.catalogueValue.objects[object];
        // A relation no two records share is one record each.
        const many = !fields[via].unique;
        this.selected = [...path, node.sections.length];
        if (this.change((model) => model.addSection(path, { name: this.free(node, object), label: many ? plural : label, object, via, ...(many ? { mode: 'many' } : {}) }))) {
            this.say(this.t('section_added', { tile: many ? plural : label }));
            const input = this.panelTarget.querySelector('[data-key="label"]');
            input?.focus();
            input?.select();
        }
    }

    /** A name nothing else in the node has: a layout places them all by name. */
    free(node, like) {
        const taken = this.names(node);
        const base = like.slice(0, 46);
        let name = base;
        for (let number = 2; taken.includes(name); number += 1) {
            name = `${base}_${number}`;
        }

        return name;
    }

    names(node) {
        return [...Object.keys(this.object(node)?.fields ?? {}), ...node.service_fields.map(({ name }) => name), ...node.sections.map(({ name }) => name)];
    }

    moveSection(path, to) {
        this.selected = [...path.slice(0, -1), to];
        if (this.change((model) => model.moveSection(path, to))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    removeSection(path) {
        this.selected = path.slice(0, -1);
        if (this.change((model) => model.removeSection(path))) {
            this.say(this.t('removed'));
            this.focusCard(this.selected);
        }
    }

    // The groups of a node.

    /** Changes them; the one chosen is followed by a field of its, since two without a frame become one. */
    regroup(path, change, anchor, options) {
        return this.change((model) => {
            model.changeGroups(path, change);
            if (undefined !== anchor) {
                const groups = this.groups(model.node(path).toJS(model.document)) ?? [];
                const index = groups.findIndex(({ fields }) => fields.includes(anchor));
                this.group = index < 0 ? null : index;
            }
        }, options);
    }

    addGroup(path) {
        const { length } = this.groups(this.node(path));
        this.selected = path;
        this.group = length;
        if (this.regroup(path, (groups) => groups.addGroup(this.g('new_group')))) {
            const title = this.panelTarget.querySelector('[data-key="title"]');
            title?.focus();
            title?.select();
        }
    }

    removeGroup(path, index) {
        this.group = null;
        if (this.regroup(path, (groups) => groups.removeGroup(index))) {
            this.say(this.g('group_removed'));
            this.focusGroup(path, index);
        }
    }

    moveGroup(path, from, to) {
        const anchor = this.groups(this.node(path))[from].fields[0];
        this.group = to;
        if (this.regroup(path, (groups) => groups.moveGroup(from, to), anchor)) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    place(path, name, index, position) {
        const node = this.node(path);
        const groups = this.groups(node);
        const group = groupName(groups[index], (key) => this.g(key));
        if (this.regroup(path, (all) => all.place(name, index, position), this.anchor(path, groups, name, index))) {
            this.say(this.g('placed', { tile: this.thing(node, name).label, group }));
        }
    }

    unplace(path, name) {
        const node = this.node(path);
        if (this.regroup(path, (all) => all.unplace(name), this.anchor(path, this.groups(node), name))) {
            this.say(null === blockOf(name) ? this.g('unplaced', { tile: this.thing(node, name).label }) : this.t('removed'));
        }
    }

    /** A field that stays in the group chosen while another one moves. */
    anchor(path, groups, moving, to = null) {
        if (null === this.group || !same(path, this.selected)) {
            return undefined;
        }

        return this.group === to ? moving : groups[this.group].fields.find((name) => name !== moving);
    }

    // Dragging: a field before another one of its node, or after them all; with groups, as in a form view.

    dragOver(event) {
        const place = this.placeAt(event);
        if (null !== this.dragged) {
            this.mark(place);
        }
        if (null !== place) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
        }
    }

    dragLeave(event) {
        if (!event.currentTarget.contains(event.relatedTarget)) {
            this.mark(null);
        }
    }

    drop(event) {
        const place = this.placeAt(event);
        const from = this.dragged;
        this.dragged = null;
        this.mark(null);
        if (null === place) {
            return;
        }
        event.preventDefault();
        if (undefined !== from.name) {
            if (null !== place.group) {
                this.place(from.path, from.name, place.group, place.position);
            } else if (!this.left(this.node(from.path), from.path).includes(from.name)) {
                this.unplace(from.path, from.name);
            }
        } else {
            this.selected = from.path;
            this.moveField(from.path, from.index, place > from.index ? place - 1 : place);
        }
    }

    placeAt(event) {
        if (null === this.dragged || !this.cardOf(this.dragged.path)?.contains(event.target)) {
            return null;
        }
        if (undefined !== this.dragged.name) {
            return this.groupAt(event);
        }
        const chips = this.chips(this.dragged.path);
        const place = chips.findIndex((chip) => {
            const box = chip.getBoundingClientRect();
            const beside = chips.some((other) => other !== chip && Math.abs(other.getBoundingClientRect().top - box.top) < 2);
            const before = beside ? event.clientX < box.left + box.width / 2 : event.clientY < box.top + box.height / 2;

            return event.clientY < box.top || (event.clientY <= box.bottom && before);
        });

        return place < 0 ? chips.length : place;
    }

    groupAt(event) {
        const { path } = this.dragged;
        if (this.tray(path)?.contains(event.target)) {
            return { group: null };
        }
        const boxes = this.boxes(path);
        const group = boxes.findIndex((box) => box.contains(event.target));

        return group < 0 ? null : { group, position: positionAt(chipsOf(boxes[group]), this.groups(this.node(path))[group].columns, event) };
    }

    boxes(path) {
        return [...this.cardOf(path)?.querySelectorAll(':scope > .md-visual__groups [data-group]') ?? []];
    }

    tray(path) {
        return this.cardOf(path)?.querySelector(':scope > .md-visual__box--left');
    }

    chips(path) {
        return [...this.cardOf(path).querySelectorAll(':scope > .md-visual__fields > [data-field]')];
    }

    mark(place) {
        this.canvasTarget.querySelectorAll('.md-visual__box--over').forEach((box) => box.classList.remove('md-visual__box--over'));
        this.canvasTarget.querySelectorAll('.md-visual__column--before, .md-visual__column--after').forEach((chip) => chip.classList.remove('md-visual__column--before', 'md-visual__column--after'));
        if (undefined !== this.dragged?.name) {
            markGroups(this.boxes(this.dragged.path), this.tray(this.dragged.path), place);
        } else if (null !== place) {
            const chips = this.chips(this.dragged.path);
            chips[place]?.classList.add('md-visual__column--before');
            if (place === chips.length) {
                chips.at(-1)?.classList.add('md-visual__column--after');
            }
        }
    }

    moveField(path, from, to) {
        const node = this.node(path);
        if (from !== to && this.change((model) => model.moveField(path, from, to, this.all(node)))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    // The panel: the settings of the node chosen, or of the group chosen in it.

    drawPanel() {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        this.panelTarget.replaceChildren(...(this.areaTarget.hidden ? [] : null === this.group ? this.nodePanel(this.node(this.selected), this.selected) : this.groupPanel(this.node(this.selected), this.selected, this.group)));
        if (focused) {
            const again = [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused && !control.disabled);
            (again ?? this.panelTarget.querySelector('[data-key="label"], [data-key="done"]'))?.focus();
        }
    }

    groupPanel(node, path, index) {
        const groups = this.groups(node);

        return groupPanel(this, {
            groups,
            index,
            left: this.left(node, path),
            // Those of a section may have any number of rows: the server refuses a block there.
            blocks: 0 === path.length ? blocksLeft(this.catalogueValue.blocks, groups, this.g('blocks')) : [],
            label: (name) => this.thing(node, name).label,
            t: (key) => this.g(key),
            // Without a frame nor a field there would be nothing to write.
            canUnframe: groups[index].fields.length > 0,
            set: (key, value, options) => this.regroup(path, (all) => all.setGroup(index, key, value), groups[index].fields[0], options),
            place: (name, position) => this.place(path, name, index, position),
            unplace: (name) => this.unplace(path, name),
            move: (to) => this.moveGroup(path, index, to),
            remove: () => this.removeGroup(path, index),
            done: () => {
                this.choose(path);
                this.focusGroup(path, index);
            },
        });
    }

    nodePanel(node, path) {
        const name = this.name(node);
        const root = 0 === path.length;
        const { maxLabel, maxDescription } = this.catalogueValue;
        const parent = root ? null : this.node(path.slice(0, -1));
        const at = path.at(-1);
        const text = (key, max, help = null) => this.entry(key, this.t(key), node[key], (value) => this.change((model) => model.set(path, key, '' === value.trim() && 'label' !== key ? undefined : value), { key: `${key}-${path}`, panel: false }), { maxlength: max }, help);
        const relations = root ? [] : this.relations(node.object, parent.object).map(([value, { label }]) => ({ value, label }));

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, name)),
            root ? null : h('div', { class: 'md-visual__panel-tools' },
                this.tool('earlier', 'earlier', name, 'up', () => this.moveSection(path, at - 1), 0 === at),
                this.tool('later', 'later', name, 'down', () => this.moveSection(path, at + 1), at === parent.sections.length - 1),
                this.tool('remove', 'remove', name, 'remove', () => this.removeSection(path))),
            h('div', { class: 'md-visual__settings' },
                h('p', { class: 'gv-muted' }, this.t('object'), ' ', h('code', {}, node.object ?? '')),
                text('label', maxLabel),
                root ? null : this.nameEntry('name', node.name, this.names(parent), (value) => this.change((model) => model.renameSection(path, value))),
                text('description', maxDescription),
                relations.length > 1 || (!root && !relations.some(({ value }) => value === node.via))
                    ? this.select('via', this.t('relation', { object: parent.object }), relations, node.via, (via) => this.change((model) => model.setVia(path, via)))
                    : null,
                ...(root ? [] : this.countRows(node, path)),
                this.arrangement(node, path),
                this.fieldRows(node, path),
                this.serviceRows(node, path)),
        ].filter(Boolean);
    }

    /** A name: written once it is whole, since the layouts follow it. */
    nameEntry(key, value, taken, rename) {
        const problem = h('p', { class: 'gv-form-error', role: 'alert' });
        problem.hidden = true;
        const commit = (input) => {
            const name = input.value.trim();
            if (name === String(value ?? '')) {
                problem.hidden = true;

                return;
            }
            const wrong = !NAME.test(name) || name.length < 2 ? 'name_invalid' : taken.includes(name) ? 'name_taken' : null;
            problem.hidden = null === wrong;
            problem.textContent = wrong ? this.t(wrong) : '';
            input.setAttribute('aria-invalid', String(null !== wrong));
            if (null === wrong) {
                // Drawn again, the input goes away, which some browsers tell as one more change.
                value = name;
                rename(name);
            }
        };
        const row = this.entry(key, this.t('name'), value, () => {}, {
            maxlength: 50, spellcheck: 'false',
            onchange: ({ target }) => commit(target),
            // Enter, and the shortcut that saves the form, leave the focus here.
            onkeydown: (event) => {
                if ('Enter' === event.key || ((event.ctrlKey || event.metaKey) && 's' === event.key.toLowerCase())) {
                    commit(event.target);
                }
            },
        }, this.t('name_help'));
        row.append(problem);

        return row;
    }

    countRows(node, path) {
        const many = 'many' === node.mode;
        const count = (key, least, standard) => this.entry(key, this.t(key), node[key], (value) => this.change((model) => model.set(path, key, '' === value || standard === Number(value) ? undefined : Number(value)), { key: `${key}-${path}`, panel: false }), { type: 'number', min: least, step: 1, placeholder: standard ?? this.t('no_limit') });

        return [
            this.select('mode', this.t('mode'), [{ value: 'one', label: this.t('one') }, { value: 'many', label: this.t('many') }], node.mode ?? 'one', (mode) => this.change((model) => model.setMany(path, 'many' === mode))),
            ...(many ? [count('min', 0, 0), count('max', 1, null)] : []),
        ];
    }

    arrangement(node, path) {
        const options = Array.from({ length: this.catalogueValue.maxColumns }, (_, index) => ({ value: String(index + 1), label: 0 === index ? this.t('one_column') : this.t('columns', { count: index + 1 }) }));
        if (path.length > 0) {
            options.push({ value: 'inline', label: this.t('inline') });
        }
        options.push({ value: 'groups', label: this.t('groups') });
        const grouped = null !== this.groups(node);
        if (node.layout && !grouped) {
            options.push({ value: 'html', label: this.t('html') });
        }
        const now = grouped ? 'groups' : node.layout ? 'html' : true === node.inline ? 'inline' : String(node.columns ?? 1);
        const row = this.select('arrangement', this.t('arrangement'), options, now, (value) => {
            if (node.layout && !window.confirm(this.t('layout_lost'))) {
                this.drawPanel();

                return;
            }
            const fields = [...this.shown(node), ...node.service_fields.map(({ name }) => name)].filter(Boolean);
            this.change((model) => ('groups' === value ? model.startGroups(path, this.g('new_group'), fields) : model.arrange(path, value)));
        });
        if (node.layout) {
            row.append(h('small', { class: 'gv-muted' }, this.t(grouped ? 'groups_help' : 'layout_help')));
        }

        return row;
    }

    fieldRows(node, path) {
        const all = this.all(node);
        const shown = this.shown(node);
        // The groups have an order of their own.
        const ordered = null === this.groups(node);
        const left = Object.entries(this.object(node)?.fields ?? {}).filter(([name]) => name !== node.via && !shown.includes(name));

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, this.t('fields')),
            h('label', { class: 'md-visual__check' },
                h('input', { type: 'checkbox', 'data-key': 'all', checked: undefined === (node.fields ?? undefined), disabled: 0 === all.length, onchange: ({ target }) => this.change((model) => model.showAll(path, all, target.checked)) }), ` ${this.t('all_fields')}`),
            shown.length > 0 ? h('p', { class: 'gv-muted' }, this.t('required_help')) : null,
            ...shown.map((name, index) => {
                const label = this.label(node, name);
                const own = true === this.field(node, name)?.required;
                const out = this.removeButton(`out-${name}`, label, () => this.change((model) => model.removeField(path, name, all)), own || 1 === shown.length);
                if (own) {
                    out.title = this.t('required_by_object', { object: node.object });
                }

                return h('div', { class: 'md-visual__item md-visual__item--labelled' },
                    h('input', {
                        type: 'checkbox', 'data-key': `required-${name}`, checked: own || node.required.includes(name), disabled: own,
                        title: own ? this.t('required_by_object', { object: node.object }) : this.t('require', { tile: label }), 'aria-label': this.t('require', { tile: label }),
                        onchange: ({ target }) => this.change((model) => model.require(path, name, target.checked)),
                    }),
                    h('span', {}, label),
                    // Its key follows the field, and so does the focus.
                    ordered ? this.tool(`up-${name}`, 'earlier', label, 'up', () => this.moveField(path, index, index - 1), 0 === index) : null,
                    ordered ? this.tool(`down-${name}`, 'later', label, 'down', () => this.moveField(path, index, index + 1), index === shown.length - 1) : null,
                    out);
            }),
            left.length > 0 ? this.select('add-field', this.t('add_field'), left.map(([value, { label, system }]) => ({ value, label, group: system ? this.t('system') : null })), '', (name) => this.change((model) => model.addField(path, name, all)), this.t('add_field'), true) : null);
    }

    serviceRows(node, path) {
        const { serviceTypes, maxLabel } = this.catalogueValue;
        const types = Object.entries(serviceTypes).map(([value, label]) => ({ value, label }));
        const asks = ['always', 'create'].map((value) => ({ value, label: this.t(`ask_${value}`) }));
        const { service_fields: fields } = node;

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, this.t('service_fields')),
            h('p', { class: 'gv-muted' }, this.t('service_help')),
            ...fields.map((field, index) => {
                const name = String(field.label || field.name || '');
                const set = (key, value, options) => this.change((model) => model.setService(path, index, key, value), options);

                return h('fieldset', { class: 'md-visual__filter', 'aria-label': name },
                    this.entry(`service-${index}-label`, this.t('label'), field.label, (value) => set('label', value, { key: `service-${path}-${index}`, panel: false }), { maxlength: maxLabel }),
                    this.nameEntry(`service-${index}-name`, field.name, this.names(node), (value) => this.change((model) => model.renameService(path, index, value))),
                    this.select(`service-${index}-type`, this.t('type'), types, field.type, (value) => this.change((model) => {
                        // The settings are those of the type they were written for.
                        model.setService(path, index, 'settings', undefined);
                        model.setService(path, index, 'type', value);
                    })),
                    h('label', { class: 'md-visual__check' },
                        h('input', { type: 'checkbox', 'data-key': `service-${index}-required`, checked: true === field.required, onchange: ({ target }) => set('required', target.checked ? true : undefined) }), ` ${this.t('must')}`),
                    this.select(`service-${index}-ask`, this.t('ask'), asks, field.ask ?? 'always', (value) => set('ask', 'always' === value ? undefined : value)),
                    h('div', { class: 'md-visual__item' },
                        this.tool(`service-${index}-up`, 'earlier', name, 'up', () => this.change((model) => model.moveService(path, index, index - 1)), 0 === index),
                        this.tool(`service-${index}-down`, 'later', name, 'down', () => this.change((model) => model.moveService(path, index, index + 1)), index === fields.length - 1),
                        this.removeButton(`service-${index}-remove`, name, () => this.change((model) => model.removeService(path, index)))));
            }),
            h('button', { type: 'button', class: 'gv-btn', 'data-key': 'add-service', onclick: () => {
                if (this.change((model) => model.addService(path, { name: this.free(node, 'confirmation'), type: 'boolean', label: this.t('new_service') }))) {
                    const input = this.panelTarget.querySelector(`[data-key="service-${fields.length}-label"]`);
                    input?.focus();
                    input?.select();
                }
            } }, this.t('add_service')));
    }
}

function same(path, other) {
    return path.length === other.length && path.every((index, depth) => index === other[depth]);
}
