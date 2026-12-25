import { Controller } from '@hotwired/stimulus';
import { DashboardModel, alone } from '../dashboard/model.js';

/* stimulusFetch: 'lazy' */
/*
 * The visual editor of a dashboard (templates/dashboard/admin/_visual.html.twig). The YAML in the
 * textarea is all there is: this reads it into tiles (model.js) and writes each change back in it
 * through form-editor, which posts it.
 * - The tiles show what their readers will see, asked to the server for one tile at a time, when it
 *   is in view and a moment after its last change. The filters of the page are not applied.
 * - A tile is dragged by its grip and made wider from its right edge; the same by the buttons and the
 *   width of its settings, with the keyboard or on a touch screen.
 * - The panel has the settings of the tile chosen or, with none, of the page. It is drawn again when a
 *   choice changes what else there is to choose, never while a text is being typed.
 * - What it offers comes from the catalogue (DashboardCatalogue). A value it does not know is kept
 *   and shown as written: only the server says what is wrong.
 */
export default class extends Controller {
    static targets = ['add', 'undo', 'status', 'broken', 'area', 'canvas', 'empty', 'panel'];
    static values = { catalogue: Object, texts: Object, preview: String };

    connect() {
        this.cards = [];
        this.selected = null;
        this.history = [];
        this.last = { key: null, at: 0 };
        this.seen = new IntersectionObserver((entries) => entries.forEach((entry) => {
            const card = this.cards.find(({ element }) => element === entry.target);
            if (card) {
                card.visible = entry.isIntersecting;
                this.refresh(card, 0);
            }
        }));
        this.canvasTarget.replaceChildren();
        this.canvasTarget.addEventListener('dragover', this.dragOver);
        this.canvasTarget.addEventListener('drop', this.drop);
        this.load(this.textarea.value);
        this.initial = this.source;
    }

    disconnect() {
        this.canvasTarget.removeEventListener('dragover', this.dragOver);
        this.canvasTarget.removeEventListener('drop', this.drop);
        this.seen.disconnect();
        this.cards.forEach((card) => this.forget(card));
        this.cards = [];
    }

    get textarea() {
        return this.element.querySelector('[data-form-editor-target~="textarea"]');
    }

    get tiles() {
        return this.content.tiles ?? [];
    }

    /** The Visual tab is chosen: the YAML may have been changed in its own. */
    open() {
        const text = this.textarea.value;
        if (text !== this.source) {
            this.remember(null);
            this.load(text);
        }
    }

    load(text) {
        this.source = text;
        this.model = new DashboardModel(text);
        const { valid } = this.model;
        this.brokenTarget.hidden = valid;
        this.areaTarget.hidden = !valid;
        this.addTarget.disabled = !valid;
        this.content = valid ? this.model.data : {};
        if (null !== this.selected && this.selected >= this.tiles.length) {
            this.selected = null;
        }
        this.draw();
        this.drawPanel();
    }

    /**
     * Makes a change and writes it. The changes with the same key made one after the other, as the
     * letters of a title, are undone together.
     */
    change(make, { key = null, panel = true } = {}) {
        const before = this.source;
        try {
            make(this.model);
            this.source = this.model.toString();
            this.content = this.model.data;
        } catch (error) {
            // Something written by hand the change can't be made in, such as an alias of what goes away.
            console.error(error);
            this.load(before);
            this.say(this.t('failed_change'));

            return false;
        }
        if (this.source !== before) {
            this.remember(key, before);
            this.dispatch('write', { detail: { text: this.source } });
        }
        this.draw();
        if (panel) {
            this.drawPanel();
        }

        return true;
    }

    remember(key, text = this.source) {
        const now = Date.now();
        if (null === key || key !== this.last.key || now - this.last.at > 1500) {
            this.history = [...this.history.slice(-99), text];
        }
        this.last = { key, at: now };
        this.undoTarget.disabled = false;
    }

    undo() {
        const text = this.history.pop();
        this.undoTarget.disabled = 0 === this.history.length;
        this.last = { key: null, at: 0 };
        if (undefined !== text) {
            this.dispatch('write', { detail: { text } });
            this.load(text);
        }
    }

    /** A dashboard is asked for to start from: once something is written, Turbo asks first. */
    start({ target }) {
        if (this.textarea.value === this.initial) {
            delete target.dataset.turboConfirm;
        } else {
            target.dataset.turboConfirm = target.dataset.confirm;
        }
    }

    // The tiles.

    /**
     * Brings the cards in line with the tiles. A tile unchanged keeps its card wherever it is now, so
     * that nothing is asked or drawn again; a changed one takes, in order, a card left over.
     */
    draw() {
        const signatures = this.tiles.map((tile) => JSON.stringify({ ...tile, width: null }));
        const old = [...this.cards];
        const cards = signatures.map((signature) => {
            const found = old.findIndex((card) => card.signature === signature);

            return found < 0 ? null : old.splice(found, 1)[0];
        });
        this.cards = cards.map((card) => card ?? old.shift() ?? this.card());
        old.forEach((card) => {
            this.forget(card);
            card.element.remove();
        });
        this.cards.forEach((card, index) => {
            const tile = this.tiles[index];
            const place = this.canvasTarget.children[index] ?? null;
            if (place !== card.element) {
                this.canvasTarget.insertBefore(card.element, place);
            }
            this.dress(card, tile, index);
            if (card.signature !== signatures[index]) {
                const wait = undefined === card.signature ? 0 : 400;
                card.signature = signatures[index];
                card.tile = tile;
                card.stale = true;
                this.refresh(card, wait);
            }
        });
        this.emptyTarget.hidden = this.tiles.length > 0;
        this.addTarget.disabled = !this.model.valid || this.tiles.length >= this.catalogueValue.maxTiles;
    }

    card() {
        const card = { visible: false, stale: true };
        const index = () => this.cards.indexOf(card);
        card.title = h('h2', { class: 'md-dashboard__title' });
        card.edit = h('button', { type: 'button', class: 'md-visual__edit', html: ICONS.edit, onclick: () => this.choose(index(), true) });
        card.grip = h('span', {
            class: 'md-visual__grip', draggable: 'true', title: this.t('drag'), 'aria-hidden': 'true', html: ICONS.grip,
            ondragstart: (event) => {
                this.dragged = index();
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', card.title.textContent);
                event.dataTransfer.setDragImage(card.element, 12, 12);
                card.element.classList.add('md-visual__tile--dragged');
            },
            ondragend: () => {
                this.dragged = null;
                card.element.classList.remove('md-visual__tile--dragged');
                this.mark(null);
            },
        });
        // What it shows can't be used: it is a picture of the page.
        card.content = h('div', { class: 'md-visual__content', inert: '' }, h('p', { class: 'gv-muted' }, this.t('loading')));
        card.resize = h('span', { class: 'md-visual__resize', role: 'slider', tabindex: '0', 'aria-label': this.t('width'), title: this.t('width'), 'aria-valuemin': '1', 'aria-valuemax': '12' });
        card.resize.addEventListener('pointerdown', (event) => this.startResize(event, card));
        card.resize.addEventListener('keydown', (event) => {
            const width = this.width(this.tiles[index()]);
            const to = { ArrowLeft: width - 1, ArrowDown: width - 1, ArrowRight: width + 1, ArrowUp: width + 1, Home: 1, End: 12 }[event.key];
            if (undefined !== to) {
                event.preventDefault();
                this.setWidth(index(), to);
            }
        });
        card.element = h('section', { onclick: () => this.choose(index()) }, h('div', { class: 'md-dashboard__head' }, card.grip, card.title, card.edit), card.content, card.resize);
        this.seen.observe(card.element);

        return card;
    }

    dress(card, tile, index) {
        const name = this.name(tile);
        const width = this.width(tile);
        const chosen = index === this.selected;
        card.element.className = `md-dashboard__tile md-dashboard__tile--${tile.type in this.catalogueValue.types ? tile.type : 'unknown'} md-visual__tile${chosen ? ' md-visual__tile--chosen' : ''}`;
        card.element.style.setProperty('--span', width);
        card.element.setAttribute('aria-label', name);
        card.title.textContent = name;
        card.edit.setAttribute('aria-label', this.t('edit', { tile: name }));
        card.edit.title = this.t('edit', { tile: name });
        card.edit.setAttribute('aria-pressed', String(chosen));
        card.resize.setAttribute('aria-valuenow', width);
    }

    forget(card) {
        clearTimeout(card.timer);
        card.request?.abort();
        this.seen.unobserve(card.element);
    }

    /** Asks for the tile's preview, once it is in view and nothing has changed for a while. */
    refresh(card, wait) {
        clearTimeout(card.timer);
        if (card.stale && card.visible) {
            card.timer = setTimeout(() => this.fetch(card), wait);
        }
    }

    async fetch(card) {
        card.stale = false;
        // An answer to what the tile was before must not come after the last one.
        card.request?.abort();
        const request = new AbortController();
        card.request = request;
        card.content.setAttribute('aria-busy', 'true');
        let answer = null;
        try {
            const response = await fetch(this.previewValue, {
                method: 'POST',
                body: new URLSearchParams({ definition: alone(card.tile) }),
                signal: request.signal,
            });
            // Signed out, the answer would be the login page.
            if ((response.ok || 422 === response.status) && !response.redirected) {
                answer = await response.text();
            }
        } catch (error) {
            if (request.signal.aborted) {
                return;
            }
            console.error(error);
        }
        if (request.signal.aborted) {
            return;
        }
        card.content.removeAttribute('aria-busy');
        if (null === answer) {
            card.content.replaceChildren(h('p', { class: 'gv-muted' }, this.t('failed')));
        } else {
            card.content.innerHTML = answer;
        }
    }

    add() {
        const [first] = Object.keys(this.catalogueValue.objects);
        const object = this.tiles.at(-1)?.object ?? first;
        const tile = { type: 'number', label: this.t('new_tile'), ...(object ? { object } : {}), value: 'count' };
        this.selected = this.tiles.length;
        if (this.change((model) => model.addTile(tile))) {
            this.focusPanel();
        }
    }

    choose(index, focus = false) {
        if (index !== this.selected) {
            this.selected = index;
            this.last = { key: null, at: 0 };
            this.draw();
            this.drawPanel();
        }
        if (focus) {
            this.focusPanel();
        }
    }

    choosePage() {
        this.choose(null, true);
    }

    close() {
        const card = this.cards[this.selected];
        this.choose(null);
        card?.edit.focus();
    }

    move(from, to) {
        if (to < 0 || to >= this.tiles.length || from === to) {
            return;
        }
        if (this.selected === from) {
            this.selected = to;
        } else if (null !== this.selected) {
            this.selected += (from < this.selected && to >= this.selected ? -1 : 0) + (from > this.selected && to <= this.selected ? 1 : 0);
        }
        if (this.change((model) => model.moveTile(from, to))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    duplicate(index) {
        this.selected = index + 1;
        this.change((model) => model.duplicateTile(index, this.t('copy', { label: this.name(this.tiles[index]) })));
    }

    removeTile(index) {
        this.selected = null;
        if (this.change((model) => model.remove(['tiles', index]))) {
            this.say(this.t('removed'));
            (this.cards[Math.min(index, this.cards.length - 1)]?.edit ?? this.addTarget).focus();
        }
    }

    // Dragging. Where a tile would go is before or after the one under the pointer.

    dragOver = (event) => {
        if (null === (this.dragged ?? null)) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        this.mark(this.placeAt(event));
    };

    drop = (event) => {
        if (null === (this.dragged ?? null)) {
            return;
        }
        event.preventDefault();
        const place = this.placeAt(event);
        const from = this.dragged;
        this.dragged = null;
        this.mark(null);
        if (place) {
            const to = place.index + (place.after ? 1 : 0);
            this.move(from, to > from ? to - 1 : to);
        }
    };

    placeAt(event) {
        const index = this.cards.findIndex(({ element }) => element.contains(event.target));
        if (index < 0) {
            // Between two tiles, what was last marked; past the last one, the end.
            const last = this.cards.length - 1;

            return event.clientY > (this.cards[last]?.element.getBoundingClientRect().bottom ?? Infinity) ? { index: last, after: true } : this.marked;
        }
        const box = this.cards[index].element.getBoundingClientRect();

        return { index, after: event.clientX > box.left + box.width / 2 };
    }

    mark(place) {
        this.marked = place;
        this.cards.forEach(({ element }, index) => {
            element.classList.toggle('md-visual__tile--before', index === place?.index && !place.after);
            element.classList.toggle('md-visual__tile--after', index === place?.index && place.after);
        });
    }

    startResize(event, card) {
        if (0 !== event.button) {
            return;
        }
        event.preventDefault();
        const index = this.cards.indexOf(card);
        const from = this.width(this.tiles[index]);
        const gap = parseFloat(getComputedStyle(this.canvasTarget).columnGap) || 0;
        const column = (this.canvasTarget.clientWidth + gap) / 12;
        let to = from;
        const follow = (move) => {
            to = Math.min(12, Math.max(1, Math.round(from + (move.clientX - event.clientX) / column)));
            card.element.style.setProperty('--span', to);
        };
        const end = (last) => {
            card.resize.removeEventListener('pointermove', follow);
            card.resize.removeEventListener('pointerup', end);
            card.resize.removeEventListener('pointercancel', end);
            card.element.classList.remove('md-visual__tile--resized');
            card.element.style.setProperty('--span', from);
            if ('pointerup' === last.type) {
                this.setWidth(index, to);
            }
        };
        card.element.classList.add('md-visual__tile--resized');
        card.resize.setPointerCapture(event.pointerId);
        card.resize.addEventListener('pointermove', follow);
        card.resize.addEventListener('pointerup', end);
        card.resize.addEventListener('pointercancel', end);
    }

    setWidth(index, width) {
        const to = Math.min(12, Math.max(1, width));
        if (to !== this.width(this.tiles[index])) {
            this.change((model) => model.set(['tiles', index, 'width'], to), { key: `width-${index}` });
        }
    }

    width(tile) {
        const width = tile.width ?? this.catalogueValue.types[tile.type]?.width ?? 6;

        return Number.isInteger(width) && width >= 1 && width <= 12 ? width : 6;
    }

    // The panel.

    drawPanel() {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        const tile = null === this.selected ? null : this.tiles[this.selected];
        this.panelTarget.replaceChildren(...(this.model.valid ? (tile ? this.tilePanel(tile, this.selected) : this.pagePanel()) : []));
        if (focused) {
            [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused)?.focus();
        }
    }

    focusPanel() {
        this.panelTarget.querySelector('.md-visual__settings input, .md-visual__settings select')?.focus();
    }

    tilePanel(tile, index) {
        const { types } = this.catalogueValue;
        const at = (...path) => ['tiles', index, ...path];
        const type = types[tile.type];
        const fields = this.fieldsOf(tile.object);
        const name = this.name(tile);
        const takes = (key) => type?.keys.includes(key);
        const tool = (action, icon, run, disabled = false) => {
            const label = this.t(action, { tile: name });

            return h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: label, 'aria-label': label, disabled, 'data-key': action, html: ICONS[icon], onclick: run });
        };
        const rows = [
            this.select('type', this.t('type'), Object.keys(types).map((value) => ({ value, label: this.t(`type.${value}`) })), tile.type, (value) => this.setType(index, value)),
            this.text('label', this.t('label'), tile.label, at('label')),
            this.select('object', this.t('object'), this.objectOptions(), tile.object, (value) => this.setObject(index, value)),
        ];
        if (takes('group_by')) {
            const options = this.fieldOptions(tile.object, (field) => field.groupable && ('line' !== tile.type || field.date), true);
            rows.push(this.select('group_by', this.t('group_by'), options, tile.group_by, (value) => this.change((model) => {
                model.set(at('group_by'), value);
                if (value === tile.split_by) {
                    model.set(at('split_by'), undefined);
                }
                if (!this.fieldAt(tile.object, value)?.date) {
                    model.set(at('period'), undefined);
                }
            })));
            if (this.fieldAt(tile.object, tile.group_by)?.date || tile.period) {
                rows.push(this.select('period', this.t('period'), this.catalogueValue.periods.map((value) => ({ value, label: this.t(`period.${value}`) })), tile.period ?? 'month', (value) => this.put(at('period'), value)));
            }
        }
        if (takes('split_by')) {
            const options = this.fieldOptions(tile.object, (field) => field.groupable && !field.date, true).filter(({ value }) => value !== tile.group_by);
            rows.push(this.select('split_by', this.t('split_by'), options, tile.split_by, (value) => this.put(at('split_by'), value || undefined), this.t('no_split')));
        }
        if (takes('value')) {
            rows.push(this.select('value', this.t('value'), this.valueOptions(tile), tile.value ?? 'count', (value) => this.change((model) => {
                model.set(at('value'), value);
                this.dropSort(model, index, tile, [value]);
            })));
        }
        if (takes('values')) {
            rows.push(this.list('values', this.t('values'), this.valueOptions(tile), list(tile.values ?? ['count']), (values) => this.change((model) => {
                model.set(at('values'), values);
                this.dropSort(model, index, tile, values);
            })));
        }
        if (takes('fields')) {
            rows.push(this.list('fields', this.t('fields'), this.fieldOptions(tile.object, (field) => field.shown), list(tile.fields), (names) => this.put(at('fields'), names)));
        }
        if (takes('sort')) {
            const by = 'records' === tile.type
                ? this.fieldOptions(tile.object, (field) => field.groupable)
                : [{ value: 'group', label: this.t('by_group') }, ...[...new Set(['count', ...(takes('values') ? list(tile.values) : [tile.value ?? 'count'])])].map((value) => ({ value, label: this.valueLabel(tile.object, value) }))];
            const options = by.flatMap(({ value, label }) => [{ value: `-${value}`, label: this.t('descending', { by: label }) }, { value, label: this.t('ascending', { by: label }) }]);
            rows.push(this.select('sort', this.t('sort'), options, tile.sort, (value) => this.put(at('sort'), value || undefined), this.t('default_sort')));
        }
        if (takes('limit')) {
            rows.push(this.number('limit', this.t('limit'), tile.limit, type.limit, type.maxLimit, at('limit')));
        }
        rows.push(this.number('width', this.t('width'), tile.width, type?.width ?? 6, 12, at('width')));
        rows.push(this.filters(tile, index, fields));

        return [
            h('div', { class: 'md-visual__panel-head' },
                h('h2', {}, name),
                h('div', { class: 'md-visual__panel-tools' },
                    tool('earlier', 'earlier', () => this.move(index, index - 1), 0 === index),
                    tool('later', 'later', () => this.move(index, index + 1), index === this.tiles.length - 1),
                    tool('duplicate', 'duplicate', () => this.duplicate(index), this.tiles.length >= this.catalogueValue.maxTiles),
                    tool('remove', 'remove', () => this.removeTile(index)),
                    h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: this.t('done'), 'aria-label': this.t('done'), html: ICONS.close, onclick: () => this.close() }))),
            h('div', { class: 'md-visual__settings' }, ...rows),
        ];
    }

    /** Another type: what both take stays, the rest goes, and what it needs is chosen. */
    setType(index, value) {
        const tile = this.tiles[index];
        const { keys, maxLimit } = this.catalogueValue.types[value];
        const known = Object.values(this.catalogueValue.types).flatMap((type) => type.keys);
        const next = { ...tile, type: value };
        const shown = list(tile.values)[0] ?? tile.value ?? 'count';
        next.value = 'pie' === value && !/^(count$|sum\.)/.test(shown) ? 'count' : shown;
        next.values = list(tile.values).length > 0 ? tile.values : [shown];
        if (tile.limit > maxLimit) {
            next.limit = undefined;
        }
        // The records are in the order of a field, the groups in that of their values.
        if (('records' === value) !== ('records' === tile.type) || ('table' === value) !== ('table' === tile.type)) {
            next.sort = undefined;
        }
        known.filter((key) => !keys.includes(key)).forEach((key) => {
            next[key] = undefined;
        });
        this.rewrite(index, tile, this.completed(next));
    }

    /** Another object: none of the fields chosen is its own. */
    setObject(index, object) {
        const tile = this.tiles[index];
        this.rewrite(index, tile, this.completed({ type: tile.type, label: tile.label, object, width: tile.width, limit: tile.limit }));
    }

    completed(tile) {
        const keys = this.catalogueValue.types[tile.type]?.keys ?? [];
        const fields = this.fieldsOf(tile.object);
        if (keys.includes('group_by')) {
            const line = 'line' === tile.type;
            if (undefined === tile.group_by || (line && !this.fieldAt(tile.object, tile.group_by)?.date)) {
                const named = (test) => fields.find(([, field]) => field.groupable && test(field))?.[0];
                tile.group_by = named((field) => line ? field.date : field.choices.length > 0) ?? named((field) => field.date) ?? (line ? undefined : named(() => true));
                tile.period = undefined;
            }
        }
        if (tile.split_by === tile.group_by) {
            tile.split_by = undefined;
        }
        if (keys.includes('fields') && 0 === list(tile.fields).length) {
            tile.fields = fields.filter(([, field]) => field.shown).slice(0, 3).map(([name]) => name);
        }

        return tile;
    }

    rewrite(index, before, after) {
        this.change((model) => [...new Set([...Object.keys(before), ...Object.keys(after)])].forEach((key) => {
            if (JSON.stringify(before[key]) !== JSON.stringify(after[key])) {
                model.set(['tiles', index, key], after[key]);
            }
        }));
    }

    /** A table or bars in the order of a value they no longer show. */
    dropSort(model, index, tile, values) {
        if (tile.sort && !['group', 'count', ...values].includes(String(tile.sort).replace(/^-/, ''))) {
            model.set(['tiles', index, 'sort'], undefined);
        }
    }

    filters(tile, index, fields) {
        const at = (...path) => ['tiles', index, 'filters', ...path];
        const options = this.fieldOptions(tile.object, (field) => field.groupable, true);
        const rows = list(tile.filters).map((filter, i) => {
            const field = this.fieldAt(tile.object, filter?.field);
            const operator = filter?.operator ?? 'eq';
            const key = `filter-${i}`;

            return h('fieldset', { class: 'md-visual__filter' },
                h('legend', { class: 'md-visually-hidden' }, `${this.t('filters')} ${i + 1}`),
                this.select(`${key}-field`, this.t('field'), options, filter?.field, (value) => this.change((model) => {
                    // The value was of the other field's type.
                    model.set(at(i), this.filterOn(tile.object, value));
                }), null, true),
                this.select(`${key}-operator`, this.t('operator'), this.operators(field).map((value) => ({ value, label: this.t(`operator.${value}`) })), operator, (value) => this.change((model) => {
                    model.set(at(i, 'operator'), value);
                    model.set(at(i, 'value'), this.convertedValue(filter?.value, operator, value));
                }), null, true),
                ...this.filterValue(`${key}-value`, field, operator, filter?.value, at(i, 'value')),
                this.removeButton(`${key}-remove`, `${this.t('filters')} ${i + 1}`, () => this.change((model) => model.remove(at(i)))));
        });

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, this.t('filters')),
            ...rows,
            h('button', { type: 'button', class: 'md-text-btn', 'data-key': 'add-filter', disabled: 0 === fields.length, onclick: () => this.change((model) => {
                const first = fields.find(([, field]) => field.choices.length > 0) ?? fields.find(([, field]) => field.groupable) ?? fields[0];
                model.push(at(), this.filterOn(tile.object, first[0]));
            }) }, this.t('add_filter')));
    }

    filterOn(object, name) {
        const [choice] = this.fieldAt(object, name)?.choices ?? [];

        if (choice) {
            return { field: name, operator: 'eq', value: typed(choice.value, this.fieldAt(object, name)) };
        }

        return this.fieldAt(object, name)?.date ? { field: name, operator: 'period', value: 'this_month' } : { field: name, operator: 'not_empty' };
    }

    /** The value after a change of operator: a period's is none of the others', nor theirs a period's. */
    convertedValue(value, from, to) {
        if ('period' === to) {
            return 'this_month';
        }

        return converted('period' === from ? undefined : value, to);
    }

    operators(field) {
        const none = ['empty', 'not_empty'];
        if (field?.choices.length > 0 || field?.target) {
            return ['eq', 'neq', 'in', ...none];
        }

        const compared = ['eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'in', ...none];
        if (field?.date) {
            return ['period', ...compared];
        }

        return field?.number ? compared : this.catalogueValue.operators;
    }

    filterValue(key, field, operator, value, path) {
        if (['empty', 'not_empty'].includes(operator)) {
            return [];
        }
        if ('period' === operator) {
            const presets = this.catalogueValue.presets.map((preset) => ({ value: preset, label: this.t(`preset.${preset}`) }));

            return [this.select(key, this.t('filter_value'), presets, value, (chosen) => this.put(path, chosen), null, true)];
        }
        const choices = field?.choices ?? [];
        const many = ['in', 'between'].includes(operator);
        if (choices.length > 0 && !many) {
            return [this.select(key, this.t('filter_value'), choices, undefined === value ? undefined : String(value), (chosen) => this.put(path, typed(chosen, field)), null, true)];
        }
        if (choices.length > 0) {
            const chosen = list(value).map(String);

            return [h('div', { class: 'md-visual__checks', role: 'group', 'aria-label': this.t('filter_value') }, ...this.checks(key, choices, chosen, (values) => this.put(path, values.map((one) => typed(one, field)))))];
        }
        const help = many ? this.t('between' === operator ? 'range_help' : 'list_help') : this.t('variable_help');
        const variables = h('datalist', { id: `md-visual-${key}-list` }, ...this.catalogueValue.variables.map((variable) => h('option', { value: variable })));
        const input = h('input', {
            type: 'text', class: 'gv-form-control', 'data-key': key, autocomplete: 'off', list: many ? null : variables.id, 'aria-label': this.t('filter_value'), title: help, placeholder: help,
            value: list(many ? value : [value]).filter((one) => null !== (one ?? null)).join(', '),
            oninput: () => {
                const parts = many ? input.value.split(',').map((part) => part.trim()).filter(Boolean).map((part) => typed(part, field)) : typed(input.value.trim(), field);
                this.put(path, parts, { key, panel: false });
            },
        });

        return many ? [input] : [input, variables];
    }

    pagePanel() {
        const objects = [...new Set(this.tiles.map((tile) => tile.object).filter((name) => name in this.catalogueValue.objects))];

        return [
            h('div', { class: 'md-visual__panel-head' }, h('h2', {}, this.t('page'))),
            h('div', { class: 'md-visual__settings' },
                this.text('page-label', this.t('label'), this.content.label, ['label']),
                this.text('page-description', this.t('description'), this.content.description, ['description'], true),
                // None for a dashboard of one's own.
                null === this.catalogueValue.roles ? null : h('fieldset', { class: 'md-visual__group' },
                    h('legend', { class: 'gv-form-label' }, this.t('roles')),
                    h('p', { class: 'gv-muted' }, this.t('roles_help')),
                    ...this.checks('roles', this.withUnknown(this.catalogueValue.roles.map((role) => ({ value: role, label: role })), list(this.content.roles)), list(this.content.roles), (roles) => this.put(['roles'], roles))),
                this.select('page-refresh', this.t('refresh'), this.catalogueValue.refreshes.map((minutes) => ({ value: String(minutes), label: this.t(`refresh.${minutes}`) })), this.content.refresh,
                    (value) => this.put(['refresh'], '' === value ? undefined : Number(value)), this.t('refresh_never')),
                h('fieldset', { class: 'md-visual__group' },
                    h('legend', { class: 'gv-form-label' }, this.t('page_filters')),
                    h('p', { class: 'gv-muted' }, this.t('page_filters_help')),
                    ...list(this.content.filters).map((filter, i) => this.pageFilter(filter ?? {}, i, objects)),
                    h('button', {
                        type: 'button', class: 'md-text-btn', 'data-key': 'add-page-filter', disabled: 0 === objects.length || list(this.content.filters).length >= this.catalogueValue.maxFilters,
                        onclick: () => this.change((model) => {
                            const names = list(this.content.filters).map((filter) => filter?.name);
                            let number = names.length + 1;
                            while (names.includes(`filter_${number}`)) {
                                number += 1;
                            }
                            const type = this.catalogueValue.filterTypes.find((candidate) => Object.keys(this.filterFields(candidate, null, objects)).length > 0) ?? 'period';
                            model.push(['filters'], this.newFilter(`filter_${number}`, type, objects), false);
                        }),
                    }, this.t('add_filter')))),
        ];
    }

    pageFilter(filter, i, objects) {
        const at = (...path) => ['filters', i, ...path];
        const key = `page-filter-${i}`;
        const used = Object.entries(filter.fields ?? {});
        const rows = [
            this.select(`${key}-type`, this.t('type'), this.catalogueValue.filterTypes.map((value) => ({ value, label: this.t(`filter.${value}`) })), filter.type, (type) => this.change((model) => {
                const next = this.newFilter(filter.name, type, objects);
                ['type', 'object', 'fields', 'default'].forEach((name) => model.set(at(name), next[name]));
                // The title given when it was added, not one written since.
                if (filter.label === this.t(`filter.${filter.type}`)) {
                    model.set(at('label'), next.label);
                }
            })),
            this.text(`${key}-label`, this.t('label'), filter.label, at('label')),
            this.text(`${key}-name`, this.t('filter_name'), filter.name, at('name'), false, this.t('filter_name_help')),
        ];
        if ('record' === filter.type) {
            rows.push(this.select(`${key}-object`, this.t('object'), this.objectOptions(), filter.object, (object) => this.change((model) => {
                model.set(at('object'), object);
                model.set(at('fields'), this.filterFields('record', object, objects));
            })));
        }
        [...new Set([...objects, ...used.map(([object]) => object)])].forEach((object) => {
            const options = this.fieldOptions(object, (field) => suits(field, filter.type, filter.object), true);
            const label = `${this.t('field')} · ${this.catalogueValue.objects[object]?.label ?? object}`;
            rows.push(this.select(`${key}-field-${object}`, label, options, filter.fields?.[object], (value) => this.put(at('fields', object), value || undefined), this.t('not_filtered')));
        });
        if ('period' === filter.type) {
            rows.push(this.select(`${key}-default`, this.t('default'), this.catalogueValue.presets.map((value) => ({ value, label: this.t(`preset.${value}`) })), filter.default, (value) => this.put(at('default'), value || undefined), this.t('none')));
        } else if ('choice' === filter.type) {
            const choices = used.flatMap(([object, name]) => this.fieldAt(object, name)?.choices ?? []);
            const options = [...new Map(choices.map((choice) => [choice.value, choice])).values()];
            rows.push(this.select(`${key}-default`, this.t('default'), options, undefined === filter.default ? undefined : String(filter.default), (value) => this.put(at('default'), value || undefined), this.t('none')));
        }

        return h('fieldset', { class: 'md-visual__filter md-visual__filter--page' },
            h('legend', {}, filter.label || filter.name || `${i + 1}`),
            ...rows,
            this.removeButton(`${key}-remove`, filter.label || filter.name || '', () => this.change((model) => model.remove(at(i)))));
    }

    newFilter(name, type, objects) {
        const object = 'record' === type
            ? objects.flatMap((one) => this.fieldsOf(one)).find(([, field]) => field.target)?.[1].target ?? Object.keys(this.catalogueValue.objects)[0]
            : null;

        return { name, type, label: this.t(`filter.${type}`), ...(object ? { object } : {}), fields: this.filterFields(type, object, objects) };
    }

    /** For each object the first field a filter may be on. */
    filterFields(type, target, objects) {
        return Object.fromEntries(objects
            .map((object) => [object, this.fieldsOf(object).find(([, field]) => suits(field, type, target))?.[0]])
            .filter(([, name]) => undefined !== name));
    }

    // What there is to choose from.

    fieldsOf(object) {
        return Object.entries(this.catalogueValue.objects[object]?.fields ?? {});
    }

    /** The field of a path: "amount", or "customer.city" through a relation. */
    fieldAt(object, path) {
        const [first, second] = String(path ?? '').split('.');
        const field = this.catalogueValue.objects[object]?.fields[first];

        return undefined === second ? field : this.catalogueValue.objects[field?.target]?.fields[second];
    }

    objectOptions() {
        return Object.entries(this.catalogueValue.objects).map(([value, { label }]) => ({ value, label }));
    }

    fieldOptions(object, test, related = false) {
        const fields = this.fieldsOf(object);
        const options = fields.filter(([, field]) => test(field)).map(([value, { label }]) => ({ value, label }));
        if (related) {
            fields.filter(([, field]) => field.target).forEach(([name, { label, target }]) => {
                this.fieldsOf(target).filter(([, field]) => test(field)).forEach(([value, field]) => options.push({ value: `${name}.${value}`, label: field.label, group: label }));
            });
        }

        return options;
    }

    valueOptions(tile) {
        const functions = 'pie' === tile.type ? ['sum'] : ['sum', 'avg', 'min', 'max'];
        const dates = ['number', 'table'].includes(tile.type) ? ['min', 'max'] : [];

        return [{ value: 'count', label: this.t('value.count') }, ...this.fieldsOf(tile.object).flatMap(([name, field]) => functions
            .filter((one) => field.number || (field.date && dates.includes(one)))
            .map((one) => ({ value: `${one}.${name}`, label: this.valueLabel(tile.object, `${one}.${name}`) })))];
    }

    valueLabel(object, value) {
        const [name, field] = String(value).split('.');

        return `value.${name}` in this.textsValue ? this.t(`value.${name}`, { field: this.fieldAt(object, field)?.label ?? field ?? '' }) : String(value);
    }

    withUnknown(options, values) {
        return [...options, ...values.filter((value) => !options.some((option) => option.value === String(value))).map((value) => ({ value: String(value), label: String(value) }))];
    }

    // The controls. None has a name: the YAML alone is posted.

    put(path, value, options) {
        return this.change((model) => model.set(path, value), options);
    }

    row(key, label, control, help = null) {
        control.id = `md-visual-${key}`;
        if (help) {
            control.setAttribute('aria-describedby', `${control.id}-help`);
        }

        return h('div', { class: 'gv-form-row' },
            h('label', { class: 'gv-form-label', for: control.id }, label),
            control,
            help ? h('small', { id: `${control.id}-help`, class: 'gv-muted' }, help) : null);
    }

    text(key, label, value, path, long = false, help = null) {
        const input = h(long ? 'textarea' : 'input', {
            type: long ? null : 'text', rows: long ? 2 : null, class: 'gv-form-control', 'data-key': key, autocomplete: 'off', value: value ?? '',
            // A description is left out when empty; a title must be there, and the server says so.
            oninput: () => this.put(path, '' === input.value && 'description' === path[0] ? undefined : input.value.replaceAll('\n', ' '), { key: path.join('.'), panel: false }),
        });

        return this.row(key, label, input, help);
    }

    number(key, label, value, standard, max, path) {
        const input = h('input', {
            type: 'number', min: 1, max, step: 1, class: 'gv-form-control', 'data-key': key, value: value ?? '', placeholder: standard,
            oninput: () => this.put(path, '' === input.value ? undefined : Number(input.value), { key: path.join('.'), panel: false }),
        });

        return this.row(key, label, input);
    }

    /** With "empty", a first option for no choice; bare, the label is for screen readers only. */
    select(key, label, options, value, change, empty = null, bare = false) {
        const known = this.withUnknown(options, null === (value ?? null) || '' === value ? [] : [value]);
        const first = empty ?? (null === (value ?? null) || '' === value ? this.t('choose') : null);
        const groups = new Map();
        const control = h('select', { class: 'gv-form-control', 'data-key': key, onchange: () => change(control.value) });
        if (null !== first) {
            control.append(h('option', { value: '', disabled: null === empty }, first));
        }
        known.forEach((option) => {
            const element = h('option', { value: option.value }, option.label);
            if (!option.group) {
                control.append(element);

                return;
            }
            if (!groups.has(option.group)) {
                groups.set(option.group, h('optgroup', { label: option.group }));
                control.append(groups.get(option.group));
            }
            groups.get(option.group).append(element);
        });
        control.value = value ?? '';
        if (bare) {
            control.setAttribute('aria-label', label);

            return control;
        }

        return this.row(key, label, control);
    }

    /** Several of the options, in their own order. */
    list(key, label, options, values, change) {
        const others = (value) => options.filter((option) => option.value === value || !values.includes(option.value));
        const replaced = (index, ...items) => values.toSpliced(index, 1, ...items);

        return h('fieldset', { class: 'md-visual__group' },
            h('legend', { class: 'gv-form-label' }, label),
            ...values.map((value, i) => h('div', { class: 'md-visual__item' },
                this.select(`${key}-${i}`, `${label} ${i + 1}`, others(value), value, (chosen) => change(replaced(i, chosen)), null, true),
                h('button', { type: 'button', class: 'gv-btn md-icon-btn', disabled: 0 === i, 'data-key': `${key}-${i}-up`, title: this.t('earlier', { tile: this.labelIn(options, value) }), 'aria-label': this.t('earlier', { tile: this.labelIn(options, value) }), html: ICONS.up, onclick: () => change(replaced(i).toSpliced(i - 1, 0, value)) }),
                this.removeButton(`${key}-${i}-remove`, this.labelIn(options, value), () => change(replaced(i)), 1 === values.length))),
            values.length < this.catalogueValue.maxColumns && others(null).length > 0
                ? this.select(`${key}-add`, `${this.t('add_row')}: ${label}`, others(null), '', (chosen) => change([...values, chosen]), this.t('add_row'), true)
                : null);
    }

    labelIn(options, value) {
        return options.find((option) => option.value === value)?.label ?? String(value);
    }

    checks(key, options, chosen, change) {
        return options.map(({ value, label }) => {
            const box = h('input', { type: 'checkbox', value, checked: chosen.includes(value), 'data-key': `${key}-${value}`, onchange: () => {
                change(options.map((option) => option.value).filter((one) => (one === value ? box.checked : chosen.includes(one))));
            } });

            return h('label', { class: 'md-visual__check' }, box, ` ${label}`);
        });
    }

    removeButton(key, name, run, disabled = false) {
        const label = this.t('remove', { tile: name });

        return h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: label, 'aria-label': label, disabled, 'data-key': key, html: ICONS.close, onclick: run });
    }

    /** Enter in a setting is no reason to save the dashboard. */
    keep(event) {
        if (['INPUT', 'SELECT'].includes(event.target.tagName)) {
            event.preventDefault();
        }
    }

    name(tile) {
        return String(tile.label || this.t('tile'));
    }

    say(text) {
        this.statusTarget.textContent = text;
    }

    t(key, values = {}) {
        return Object.entries(values).reduce((text, [name, value]) => text.replaceAll(`%${name}%`, () => value), this.textsValue[key] ?? key);
    }
}

function list(value) {
    return Array.isArray(value) ? value : [];
}

/** Whether a filter of the page may be on the field. */
function suits(field, type, object) {
    return { period: field.date, choice: field.choices.length > 0, record: null !== field.target && field.target === object }[type] ?? false;
}

/** A value as the field keeps it: a number for one, true and false for a yes/no; a variable as it is. */
function typed(text, field) {
    if (field?.number && '' !== text && Number.isFinite(Number(text))) {
        return Number(text);
    }
    if (2 === field?.choices.length && field.choices.every(({ value }) => ['true', 'false'].includes(value))) {
        return 'true' === text;
    }

    return text;
}

/** The value of a filter whose operator changes: one, several or none. */
function converted(value, operator) {
    if (['empty', 'not_empty'].includes(operator)) {
        return undefined;
    }
    const values = list(value ?? null);
    const all = values.length > 0 ? values : [value ?? ''];

    return ['in', 'between'].includes(operator) ? all.filter((one) => '' !== one) : all[0];
}

/** An element; "on…" are listeners, "html" its content as markup (the icons below only). */
function h(tag, attributes = {}, ...children) {
    const element = document.createElement(tag);
    Object.entries(attributes).forEach(([name, value]) => {
        if ('html' === name) {
            element.innerHTML = value;
        } else if (name.startsWith('on')) {
            element.addEventListener(name.slice(2), value);
        } else if (['value', 'checked', 'disabled'].includes(name)) {
            element[name] = value;
        } else if (null !== value) {
            element.setAttribute(name, value);
        }
    });
    element.append(...children.filter((child) => null !== child));

    return element;
}

const icon = (path) => `<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${path}"/></svg>`;
const ICONS = {
    grip: icon('M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01'),
    edit: icon('M4 20h4L19 9l-4-4L4 16zM13 7l4 4'),
    earlier: icon('M19 12H5M11 6l-6 6 6 6'),
    later: icon('M5 12h14M13 6l6 6-6 6'),
    up: icon('M12 19V5M6 11l6-6 6 6'),
    duplicate: icon('M9 9h11v11H9zM5 15H4V4h11v1'),
    remove: icon('M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13'),
    close: icon('M6 6l12 12M18 6L6 18'),
};
