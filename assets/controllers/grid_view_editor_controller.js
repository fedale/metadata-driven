import { ICONS, VisualEditor, h } from '../editor/visual_editor.js';
import { GridViewModel } from '../grid_view/model.js';

/* stimulusFetch: 'lazy' */
/*
 * The visual editor of a grid view (templates/admin/_grid_visual.html.twig). The YAML in the textarea
 * is all there is: this reads it into columns (grid_view/model.js) and writes each change back in it
 * through form-editor, which posts it.
 * - The columns are a list, in the order of the grid: dragged by their grip, or moved with the
 *   buttons of the one chosen, with the keyboard or on a touch screen.
 * - The panel has the settings of the column chosen or, with none, of the grid. It is drawn again
 *   when a choice changes what else there is to choose, never while a text is being typed.
 * - The preview is the first records, asked to the server a moment after the last change.
 * - What it offers comes from the catalogue (GridViewEditor). A value it does not know is kept and
 *   shown as written: only the server says what is wrong.
 */
export default class extends VisualEditor {
    static targets = ['add', 'virtual', 'broken', 'area', 'list', 'empty', 'panel', 'preview'];
    static values = { catalogue: Object, texts: Object, preview: String };

    connect() {
        this.selected = null;
        this.dragged = null;
        // The groups of settings unfolded by hand: the panel is drawn again at each choice.
        this.unfolded = new Set();
        this.startHistory();
        this.load(this.textarea.value);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.asked = null;
    }

    get columns() {
        return this.content.columns ?? [];
    }

    load(text) {
        this.source = text;
        this.model = new GridViewModel(text);
        const { valid } = this.model;
        this.brokenTarget.hidden = valid;
        this.areaTarget.hidden = !valid;
        this.content = valid ? this.model.data : {};
        if (null !== this.selected && this.selected >= this.columns.length) {
            this.selected = null;
        }
        this.draw();
        this.drawPanel();
    }

    // The columns.

    draw() {
        const { valid } = this.model;
        const focused = this.listTarget.contains(document.activeElement) ? this.rows?.findIndex((row) => row.contains(document.activeElement)) : -1;
        this.rows = this.columns.map((column, index) => this.columnRow(column, index));
        this.listTarget.replaceChildren(...this.rows);
        if (focused >= 0) {
            this.focusColumn(focused);
        }
        this.emptyTarget.hidden = !valid || this.columns.length > 0;

        const left = Object.entries(this.catalogueValue.fields).filter(([name]) => !this.columns.some((column) => column.field === name));
        this.addTarget.replaceChildren(
            h('option', { value: '' }, this.t('add')),
            ...left.map(([name, { label, type }]) => h('option', { value: name }, `${label} (${type})`)));
        this.addTarget.disabled = !valid || 0 === left.length;
        this.virtualTarget.disabled = !valid || 0 === this.joinable().length;
        this.refresh();
    }

    columnRow(column, index) {
        const chosen = index === this.selected;
        const notes = [
            column.field ? this.catalogueValue.fields[column.field]?.type : this.t('virtual'),
            true === column.hidden ? this.t('hidden_note') : null,
            this.catalogueValue.renderers[column.renderer]?.label ?? column.renderer,
        ].filter(Boolean);
        const row = h('li', { class: `md-visual__column${chosen ? ' md-visual__column--chosen' : ''}` },
            h('span', {
                class: 'md-visual__grip', draggable: 'true', title: this.t('drag'), 'aria-hidden': 'true', html: ICONS.grip,
                ondragstart: (event) => {
                    this.dragged = index;
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', this.name(column));
                    event.dataTransfer.setDragImage(row, 12, 12);
                    row.classList.add('md-visual__tile--dragged');
                },
                ondragend: () => {
                    this.dragged = null;
                    row.classList.remove('md-visual__tile--dragged');
                    this.mark(null);
                },
            }),
            h('button', { type: 'button', class: 'md-visual__choose', 'aria-pressed': String(chosen), onclick: () => this.choose(index) },
                h('strong', {}, this.name(column)),
                h('small', { class: 'gv-muted' }, notes.join(' · '))),
            this.removeButton(null, this.name(column), () => this.removeColumn(index)));

        return row;
    }

    /** Of its label, else of its field's; a virtual one has its name. */
    name(column) {
        return String(column.label || (this.catalogueValue.fields[column.field]?.label ?? column.field ?? column.name ?? this.t('column')));
    }

    focusColumn(index) {
        this.rows[Math.min(index, this.rows.length - 1)]?.querySelector('.md-visual__choose').focus();
    }

    choose(index) {
        this.selected = index;
        this.last = { key: null, at: 0 };
        this.draw();
        this.drawPanel();
    }

    chooseGrid() {
        this.choose(null);
        this.focusPanel();
    }

    add() {
        const field = this.addTarget.value;
        if ('' === field) {
            return;
        }
        this.selected = this.columns.length;
        this.change((model) => model.addColumn({ field }));
        this.say(this.t('added', { tile: this.name({ field }) }));
    }

    /** One of the first field there is: a template must place one. */
    addVirtual() {
        const taken = [...Object.keys(this.catalogueValue.fields), ...this.columns.map((column) => column.name)];
        let number = 1;
        while (taken.includes(`column_${number}`)) {
            number += 1;
        }
        this.selected = this.columns.length;
        if (this.change((model) => model.addColumn({ name: `column_${number}`, label: this.t('new_virtual'), template: `{${this.joinable()[0]}}` }))) {
            this.focusPanel();
        }
    }

    removeColumn(index) {
        if (this.selected === index) {
            this.selected = null;
        } else if (this.selected > index) {
            this.selected -= 1;
        }
        if (this.change((model) => model.removeColumn(index))) {
            this.say(this.t('removed'));
            if (this.rows.length > 0) {
                this.focusColumn(index);
            } else {
                this.addTarget.focus();
            }
        }
    }

    move(from, to) {
        if (to < 0 || to >= this.columns.length || from === to) {
            return;
        }
        if (this.selected === from) {
            this.selected = to;
        } else if (null !== this.selected) {
            this.selected += (from < this.selected && to >= this.selected ? -1 : 0) + (from > this.selected && to <= this.selected ? 1 : 0);
        }
        if (this.change((model) => model.moveColumn(from, to))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    // Dragging: where the column would go is above or below the one under the pointer.

    dragOver(event) {
        if (null !== this.dragged) {
            event.preventDefault();
            event.dataTransfer.dropEffect = 'move';
            this.mark(this.placeAt(event));
        }
    }

    drop(event) {
        if (null === this.dragged) {
            return;
        }
        event.preventDefault();
        const place = this.placeAt(event);
        const from = this.dragged;
        this.dragged = null;
        this.mark(null);
        if (null !== place) {
            this.move(from, place > from ? place - 1 : place);
        }
    }

    /** The position it would be put before, the number of columns for the end. */
    placeAt(event) {
        const below = this.rows.findIndex((row) => {
            const box = row.getBoundingClientRect();

            return event.clientY < box.top + box.height / 2;
        });

        return below < 0 ? this.rows.length : below;
    }

    mark(place) {
        this.rows.forEach((row, index) => {
            row.classList.toggle('md-visual__column--before', index === place);
            row.classList.toggle('md-visual__column--after', index === this.rows.length - 1 && place === this.rows.length);
        });
    }

    // The panel.

    drawPanel() {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        const column = null === this.selected ? null : this.columns[this.selected];
        this.panelTarget.replaceChildren(...(this.model.valid ? (column ? this.columnPanel(column, this.selected) : this.gridPanel()) : []));
        if (focused) {
            [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused)?.focus();
        }
    }

    focusPanel() {
        this.panelTarget.querySelector('.md-visual__settings input, .md-visual__settings select')?.focus();
    }

    columnPanel(column, index) {
        const { fields, renderers, maxLabel, maxPriority } = this.catalogueValue;
        const field = fields[column.field];
        const name = this.name(column);
        const set = (key, value, options) => this.change((model) => model.setColumn(index, [key], value), options);
        const tool = (action, icon, run, disabled) => {
            const label = this.t(action, { tile: name });

            return h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: label, 'aria-label': label, disabled, 'data-key': action, html: ICONS[icon], onclick: run });
        };
        // A flag at its default is not written.
        const flag = (key, standard, label, value = column[key] ?? standard) => h('label', { class: 'md-visual__check' },
            h('input', { type: 'checkbox', 'data-key': key, checked: value, onchange: ({ target }) => set(key, target.checked === standard ? undefined : target.checked) }), ` ${label}`);
        const hidden = true === column.hidden;

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, name)),
            h('div', { class: 'md-visual__panel-tools' },
                tool('earlier', 'up', () => this.move(index, index - 1), 0 === index),
                tool('later', 'down', () => this.move(index, index + 1), index === this.columns.length - 1),
                tool('remove', 'remove', () => this.removeColumn(index), false),
                h('button', { type: 'button', class: 'md-text-btn', 'data-key': 'done', onclick: () => {
                    this.choose(null);
                    this.focusColumn(index);
                } }, this.t('done'))),
            h('div', { class: 'md-visual__settings' },
                this.entry('label', this.t('label'), column.label, (value) => set('label', '' === value.trim() ? undefined : value, { key: `label-${index}`, panel: false }), { maxlength: maxLabel, placeholder: field?.label ?? column.field ?? column.name ?? '' }),
                ...(column.field ? [] : this.virtualRows(column, index)),
                h('fieldset', { class: 'md-visual__group' },
                    h('label', { class: 'md-visual__check' },
                        h('input', { type: 'checkbox', 'data-key': 'visible', checked: !hidden, onchange: ({ target }) => set('hidden', target.checked ? undefined : true) }), ` ${this.t('visible')}`),
                    h('p', { class: 'gv-muted' }, this.t('visible_help')),
                    // A field with no order of its own never sorts: nothing to choose.
                    column.field && field && !field.sortable ? null : flag('sortable', true, this.t('sortable')),
                    flag('filter', true, this.t('filter'))),
                this.entry('priority', this.t('priority'), column.priority, (text) => set('priority', '' === text ? undefined : Number(text), { key: `priority-${index}`, panel: false }), { type: 'number', min: 0, max: maxPriority, step: 1, placeholder: index }, this.t('priority_help')),
                this.select('renderer', this.t('renderer'), Object.entries(renderers).map(([value, { label }]) => ({ value, label })), column.renderer, (value) => this.change((model) => {
                    // The options are those of the renderer they were written for.
                    model.setColumn(index, ['options'], undefined);
                    model.setColumn(index, ['renderer'], value || undefined);
                }), this.t('renderer_none')),
                ...(renderers[column.renderer]?.options ?? []).map((option) => this.option(option, column, index))),
        ];
    }

    virtualRows(column, index) {
        const template = this.entry('template', this.t('template'), column.template, (value) => this.change((model) => model.setColumn(index, ['template'], value), { key: `template-${index}`, panel: false }), { maxlength: this.catalogueValue.maxTemplate }, this.t('template_help'));
        const input = template.querySelector('input');
        const fields = this.joinable().map((name) => ({ value: name, label: this.catalogueValue.fields[name].label }));

        return [
            this.entry('name', this.t('name'), column.name, (value) => this.change((model) => model.renameColumn(index, value), { key: `name-${index}`, panel: false }), { maxlength: 50 }, this.t('name_help')),
            template,
            this.select('insert', this.t('insert'), fields, '', (name) => {
                const [start, end] = [input.selectionStart ?? input.value.length, input.selectionEnd ?? input.value.length];
                const token = `{${name}}`;
                this.change((model) => model.setColumn(index, ['template'], input.value.slice(0, start) + token + input.value.slice(end)));
                const written = this.panelTarget.querySelector('[data-key="template"]');
                written?.focus();
                written?.setSelectionRange(start + token.length, start + token.length);
            }, this.t('choose'), true),
        ];
    }

    option(option, column, index) {
        const key = `option-${option.name}`;
        const value = column.options?.[option.name];
        const set = (one) => this.change((model) => model.setColumn(index, ['options', option.name], one), { key: `${key}-${index}`, panel: false });
        if ('integer' === option.kind) {
            return this.entry(key, option.label, value, (text) => set('' === text ? undefined : Number(text)), { type: 'number', min: 1, max: option.max, step: 1, placeholder: option.default });
        }
        if ('by_value' === option.kind) {
            return this.byValue(key, option, value, column, index);
        }

        return this.entry(key, option.label, value, (text) => set('' === text ? undefined : text), { placeholder: option.default });
    }

    /** A choice for each value of the field; the values are typed when it has no list of them. */
    byValue(key, option, given, column, index) {
        const map = given && 'object' === typeof given ? given : {};
        const known = this.catalogueValue.fields[column.field]?.choices ?? [];
        const values = this.withUnknown(known, Object.keys(map));
        const choices = option.choices.map((choice) => ({ value: choice, label: this.textsValue[`choice.${choice}`] ?? choice }));
        const [standard] = option.choices;
        const set = (value, choice) => this.change((model) => model.setColumn(index, ['options', option.name, value], choice));
        const add = h('input', { type: 'text', class: 'gv-form-control', 'data-key': `${key}-add`, autocomplete: 'off', placeholder: this.t('value'), 'aria-label': this.t('value') });
        const append = () => {
            const value = add.value.trim();
            if ('' !== value && !(value in map)) {
                set(value, standard);
            }
        };

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, option.label),
            // One of the field's own is written only when it is not as it would be anyway.
            ...values.map(({ value, label }) => {
                const own = known.some((one) => one.value === value);

                return h('div', { class: 'md-visual__item md-visual__item--labelled' },
                    h('span', {}, label),
                    this.select(`${key}-${value}`, `${option.label}: ${label}`, choices, map[value] ?? standard, (choice) => set(value, own && choice === standard ? undefined : choice), null, true),
                    own ? null : this.removeButton(`${key}-${value}-remove`, label, () => set(value, undefined)));
            }),
            known.length > 0 ? null : h('div', { class: 'md-visual__item' }, add,
                h('button', { type: 'button', class: 'gv-btn', 'data-key': `${key}-add-button`, onclick: append }, this.t('add_value'))));
    }

    gridPanel() {
        const { sort, pageSize } = this.content;
        const { sortColumns, maxPageSize } = this.catalogueValue;
        const options = [
            ...this.columns.filter((column) => false !== column.sortable && (!column.field || false !== this.catalogueValue.fields[column.field]?.sortable))
                .map((column) => ({ value: String(column.field ?? column.name), label: this.name(column) })),
            ...sortColumns.filter((name) => !this.columns.some((column) => column.field === name)).map((name) => ({ value: name, label: this.t(`sort.${name}`) })),
        ];
        const others = (key) => options.filter(({ value }) => value === key || !sort.some((one) => one.key === value));
        const directions = [{ value: 'asc', label: this.t('ascending') }, { value: 'desc', label: this.t('descending') }];
        const labelOf = (key) => options.find(({ value }) => value === key)?.label ?? key;

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, this.t('grid'))),
            h('div', { class: 'md-visual__settings' },
                h('fieldset', { class: 'md-visual__group' },
                    h('legend', { class: 'gv-form-label' }, this.t('sort')),
                    ...sort.map(({ key, direction }, i) => h('fieldset', { class: 'md-visual__filter', 'aria-label': labelOf(key) },
                        this.select(`sort-${i}`, `${this.t('sort')} ${i + 1}`, others(key), key, (chosen) => this.change((model) => model.changeSort(key, chosen)), null, true),
                        h('div', { class: 'md-visual__item' },
                            this.select(`sort-${i}-direction`, this.t('direction'), directions, direction, (chosen) => this.change((model) => model.addSort(key, chosen)), null, true),
                            h('button', { type: 'button', class: 'gv-btn md-icon-btn', disabled: 0 === i, 'data-key': `sort-${i}-up`, title: this.t('earlier', { tile: labelOf(key) }), 'aria-label': this.t('earlier', { tile: labelOf(key) }), html: ICONS.up, onclick: () => this.change((model) => model.moveSort(i, i - 1)) }),
                            this.removeButton(`sort-${i}-remove`, labelOf(key), () => this.change((model) => model.unsort(key)))))),
                    others(null).length > 0
                        ? this.select('sort-add', this.t('sort_add'), others(null), '', (chosen) => this.change((model) => model.addSort(chosen)), this.t('sort_add'), true)
                        : null),
                this.entry('page-size', this.t('page_size'), pageSize, (text) => this.change((model) => model.setPageSize('' === text ? undefined : Number(text)), { key: 'page-size', panel: false }), { type: 'number', min: 1, max: maxPageSize, step: 1, placeholder: this.t('page_size_settings') }),
                this.boardGroup(),
                ...this.optionGroups()),
        ];
    }

    /** The records in lanes: what makes them, then the rest once something does. */
    boardGroup() {
        const { board, options } = this.content;
        const having = (trait) => Object.entries(this.catalogueValue.fields).filter(([, field]) => field[trait]).map(([value, { label }]) => ({ value, label }));
        const lanes = having('lanes');
        if (!board && 0 === lanes.length) {
            return null;
        }
        const numbers = having('numeric');
        const set = (...path) => (value) => this.change((model) => model.setBoard(path, value || undefined));
        const { total } = board ?? {};

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, this.t('board')),
            h('p', { class: 'gv-muted' }, this.t('board_help')),
            this.select('board-group', this.t('board_group_by'), lanes, board?.group_by, set('group_by'), this.t('board_none')),
            ...(!board ? [] : [
                this.select('board-title', this.t('board_title'), this.columns.map((column) => ({ value: String(column.field ?? column.name), label: this.name(column) })), board.title, set('title'), this.t('board_title_first')),
                numbers.length > 0 || total ? this.select('board-total', this.t('board_total'), numbers, total?.field, set('total', 'field'), this.t('board_total_none')) : null,
                // Without it, amounts of several currencies would be one total.
                total ? this.select('board-total-by', this.t('board_total_by'), having('unit'), total.by, set('total', 'by'), this.t('board_total_by_none')) : null,
                // Three answers: "a table" is not the same as saying nothing, which leaves it to the settings.
                undefined !== options.renderer && undefined === board.default ? null : this.select('board-default', this.t('board_default'), [
                    { value: 'board', label: this.t('board_default_board') },
                    { value: 'table', label: this.t('board_default_table') },
                ], { true: 'board', false: 'table' }[board.default], (chosen) => this.change((model) => model.setBoard(['default'], '' === chosen ? undefined : 'board' === chosen)), this.t('board_default_settings')),
            ]));
    }

    /** The settings this grid decides itself, folded: with none, they are those of its object. */
    optionGroups() {
        const { options, board } = this.content;
        // With a board that says how it opens, there is no second answer to give.
        const offered = ({ name }) => 'renderer' !== name || undefined === board?.default || undefined !== options.renderer;

        return [
            h('p', { class: 'gv-muted' }, this.t('options_help')),
            ...this.catalogueValue.gridOptions.map((group) => {
                const chosen = group.options.filter(({ name }) => undefined !== options[name]).length;
                const details = h('details', { class: 'md-visual__options' },
                    // On the click, a key's too: "toggle" comes later, when a quick choice has drawn the panel again.
                    h('summary', { 'data-key': `options-${group.name}`, onclick: () => this.unfolded[details.open ? 'delete' : 'add'](group.name) }, group.label, chosen > 0 ? h('span', { class: 'gv-muted' }, ` (${chosen})`) : null),
                    h('div', { class: 'md-visual__settings' }, ...group.options.filter(offered).map((option) => this.gridOption(option, options[option.name]))));
                details.open = this.unfolded.has(group.name);

                return details;
            }),
        ];
    }

    gridOption({ name, label, help, kind, choices, min, max }, value) {
        const key = `grid-${name}`;
        const set = (one, options) => this.change((model) => model.setOption(name, one), options);
        const typing = { key, panel: false };
        const inherits = this.t('option_settings');
        if ('integer' === kind) {
            return this.entry(key, label, value, (text) => set('' === text ? undefined : Number(text), typing), { type: 'number', min, max, step: 1, placeholder: inherits }, help);
        }
        if ('numbers' === kind) {
            // What is no number is kept as typed, for the server to refuse.
            const read = (text) => text.split(',').map((one) => one.trim()).filter((one) => '' !== one).map((one) => (/^\d+$/.test(one) ? Number(one) : one));

            return this.entry(key, label, Array.isArray(value) ? value.join(', ') : value, (text) => set('' === text.trim() ? undefined : read(text), typing), { placeholder: inherits }, help);
        }
        if ('names' === kind) {
            // A board only where there is one, unless it is written already.
            const names = choices.filter((choice) => 'board' !== choice.value || this.content.board || value?.includes?.('board'));

            return this.fieldset(label, help, this.checks(key, names, Array.isArray(value) ? value : [], (chosen) => set(chosen.length > 0 ? chosen : undefined)));
        }
        if ('texts' === kind) {
            const { mainLocale } = this.catalogueValue;
            const texts = value && 'object' === typeof value ? value : { [mainLocale]: value };

            return this.fieldset(label, help, choices.map((locale) => this.entry(`${key}-${locale.value}`, locale.label, texts[locale.value],
                (text) => this.change((model) => model.setText(name, locale.value, '' === text.trim() ? undefined : text, mainLocale), { key: `${key}-${locale.value}`, panel: false }), { maxlength: max, lang: locale.value })));
        }
        const options = choices.filter((choice) => 'renderer' !== name || 'board' !== choice.value || this.content.board);
        const control = this.select(key, label, options.map((choice) => ({ value: String(choice.value), label: choice.label })), undefined === value ? undefined : String(value),
            (chosen) => set('' === chosen ? undefined : options.find((choice) => String(choice.value) === chosen)?.value ?? chosen), inherits);
        if (help) {
            control.append(h('small', { class: 'gv-muted' }, help));
        }

        return control;
    }

    fieldset(label, help, controls) {
        return h('fieldset', { class: 'md-visual__group' }, h('legend', { class: 'gv-form-label' }, label), ...controls, help ? h('p', { class: 'gv-muted' }, help) : null);
    }

    /** The fields the template of a virtual column may place. */
    joinable() {
        return Object.entries(this.catalogueValue.fields).filter(([, field]) => field.joinable).map(([name]) => name);
    }

    // The preview.

    refresh() {
        if (!this.model.valid || this.source === this.asked) {
            return;
        }
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.fetch(), undefined === this.asked ? 0 : 400);
    }

    async fetch() {
        // An answer to what the grid was before must not come after the last one.
        this.request?.abort();
        const request = new AbortController();
        this.request = request;
        this.asked = this.source;
        this.previewTarget.setAttribute('aria-busy', 'true');
        let answer = null;
        try {
            const response = await fetch(this.previewValue, {
                method: 'POST',
                body: new URLSearchParams({ definition: this.source }),
                signal: request.signal,
            });
            // Signed out, the answer would be the login page.
            if ((response.ok || 422 === response.status) && !response.redirected) {
                answer = await response.text();
            }
        } catch (error) {
            if (!request.signal.aborted) {
                console.error(error);
            }
        }
        if (request.signal.aborted) {
            return;
        }
        this.previewTarget.removeAttribute('aria-busy');
        if (null === answer) {
            this.previewTarget.replaceChildren(h('p', { class: 'gv-muted' }, this.t('failed')));
        } else {
            this.previewTarget.innerHTML = answer;
        }
    }
}
