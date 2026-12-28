import { ICONS, VisualEditor, h } from './visual_editor.js';

/*
 * What the visual editors of a list have in common (the columns of a grid view, the items of a menu),
 * over the visual editor of any definition:
 * - the list, in its order: dragged by the grip of each, or moved with the buttons of the one chosen,
 *   with the keyboard or on a touch screen; "selected" is the position of that one, null for none;
 * - the preview, asked to the server a moment after the last change.
 * A subclass has read(text), the model of the text; "items", itemRow(item, index), moveItem() and
 * removeItem() on the model; draw(), which calls drawList() and refresh(); drawPanel(), which calls
 * showPanel(); and the target "add", for the focus once the last one goes.
 */
export class ListEditor extends VisualEditor {
    static targets = ['broken', 'area', 'list', 'empty', 'panel', 'preview'];
    static values = { catalogue: Object, texts: Object, preview: String };

    connect() {
        this.selected = null;
        this.dragged = null;
        this.startHistory();
        this.load(this.textarea.value);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.asked = null;
    }

    load(text) {
        this.source = text;
        this.model = this.read(text);
        const { valid } = this.model;
        this.brokenTarget.hidden = valid;
        this.areaTarget.hidden = !valid;
        this.content = valid ? this.model.data : {};
        if (null !== this.selected && this.selected >= this.items.length) {
            this.selected = null;
        }
        this.draw();
        this.drawPanel();
    }

    // The list.

    drawList() {
        const focused = this.listTarget.contains(document.activeElement) ? this.rows?.findIndex((row) => row.contains(document.activeElement)) : -1;
        this.rows = this.items.map((item, index) => this.itemRow(item, index));
        this.listTarget.replaceChildren(...this.rows);
        if (focused >= 0) {
            this.focusItem(focused);
        }
        this.emptyTarget.hidden = !this.model.valid || this.items.length > 0;
    }

    /** A line of the list: its grip, its name with the notes about it, the button that removes it. */
    listRow(index, name, notes) {
        const chosen = index === this.selected;
        const row = h('li', { class: `md-visual__column${chosen ? ' md-visual__column--chosen' : ''}` },
            h('span', {
                class: 'md-visual__grip', draggable: 'true', title: this.t('drag'), 'aria-hidden': 'true', html: ICONS.grip,
                ondragstart: (event) => {
                    this.dragged = index;
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', name);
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
                h('strong', {}, name),
                h('small', { class: 'gv-muted' }, notes.filter(Boolean).join(' · '))),
            this.removeButton(null, name, () => this.remove(index)));

        return row;
    }

    /** The buttons over the settings of the one chosen. */
    itemTools(index, name) {
        return h('div', { class: 'md-visual__panel-tools' },
            this.tool('earlier', 'earlier', name, 'up', () => this.move(index, index - 1), 0 === index),
            this.tool('later', 'later', name, 'down', () => this.move(index, index + 1), index === this.items.length - 1),
            this.tool('remove', 'remove', name, 'remove', () => this.remove(index)),
            h('button', { type: 'button', class: 'md-text-btn', 'data-key': 'done', onclick: () => {
                this.choose(null);
                this.focusItem(index);
            } }, this.t('done')));
    }

    focusItem(index) {
        this.rows[Math.min(index, this.rows.length - 1)]?.querySelector('.md-visual__choose').focus();
    }

    choose(index) {
        this.selected = index;
        this.last = { key: null, at: 0 };
        this.draw();
        this.drawPanel();
    }

    remove(index) {
        if (this.selected === index) {
            this.selected = null;
        } else if (null !== this.selected && this.selected > index) {
            this.selected -= 1;
        }
        if (this.change((model) => this.removeItem(model, index))) {
            this.say(this.t('removed'));
            if (this.rows.length > 0) {
                this.focusItem(index);
            } else {
                this.addTarget.focus();
            }
        }
    }

    move(from, to) {
        if (to < 0 || to >= this.items.length || from === to) {
            return;
        }
        if (this.selected === from) {
            this.selected = to;
        } else if (null !== this.selected) {
            this.selected += (from < this.selected && to >= this.selected ? -1 : 0) + (from > this.selected && to <= this.selected ? 1 : 0);
        }
        if (this.change((model) => this.moveItem(model, from, to))) {
            this.say(this.t('moved', { place: to + 1 }));
        }
    }

    // Dragging: where one would go is above or below the one under the pointer.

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

    /** The position it would be put before, the number of them for the end. */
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

    showPanel(...parts) {
        const focused = this.panelTarget.contains(document.activeElement) ? document.activeElement.dataset.key : null;
        this.panelTarget.replaceChildren(...parts);
        if (focused) {
            [...this.panelTarget.querySelectorAll('[data-key]')].find((control) => control.dataset.key === focused)?.focus();
        }
    }

    focusPanel() {
        this.panelTarget.querySelector('.md-visual__settings input, .md-visual__settings select')?.focus();
    }

    // The preview.

    /** What the server is asked, "definition" and whatever else tells previews of it apart. */
    question() {
        return { definition: this.source };
    }

    refresh() {
        const question = new URLSearchParams(this.question()).toString();
        // Back to what was asked last, before asking for what it was meanwhile.
        clearTimeout(this.timer);
        if (!this.model.valid || question === this.asked) {
            return;
        }
        this.timer = setTimeout(() => this.fetch(question), undefined === this.asked ? 0 : 400);
    }

    async fetch(question) {
        // An answer to what it was before must not come after the last one.
        this.request?.abort();
        const request = new AbortController();
        this.request = request;
        this.asked = question;
        this.previewTarget.setAttribute('aria-busy', 'true');
        let answer = null;
        try {
            const response = await fetch(this.previewValue, {
                method: 'POST',
                body: new URLSearchParams(question),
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
