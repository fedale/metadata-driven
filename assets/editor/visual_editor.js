import { Controller } from '@hotwired/stimulus';

/*
 * What the visual editors of a YAML definition have in common (a dashboard's, a grid view's): the
 * text in the textarea is all there is, and each change is written back in it through form-editor,
 * which posts it; the changes can be undone; the controls of the settings.
 * A subclass has load(text), which reads the text into "source", "model" and "content", draw() and
 * drawPanel(), and the value "texts".
 */
export class VisualEditor extends Controller {
    static targets = ['undo', 'status'];

    startHistory() {
        this.history = [];
        this.last = { key: null, at: 0 };
    }

    get textarea() {
        return this.element.querySelector('[data-form-editor-target~="textarea"]');
    }

    /** The Visual tab is chosen: the YAML may have been changed in its own. */
    open() {
        const text = this.textarea.value;
        if (text !== this.source) {
            this.remember(null);
            this.load(text);
        }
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

    entry(key, label, value, write, attributes = {}, help = null) {
        const input = h('input', { type: 'text', class: 'gv-form-control', 'data-key': key, autocomplete: 'off', value: value ?? '', ...attributes, oninput: () => write(input.value) });

        return this.row(key, label, input, help);
    }

    /** A button of an icon, its label one of the texts about "tile". */
    tool(key, action, tile, icon, run, disabled = false) {
        const label = this.t(action, { tile });

        return h('button', { type: 'button', class: 'gv-btn md-icon-btn', title: label, 'aria-label': label, disabled, 'data-key': key, html: ICONS[icon], onclick: run });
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

    withUnknown(options, values) {
        return [...options, ...values.filter((value) => !options.some((option) => option.value === String(value))).map((value) => ({ value: String(value), label: String(value) }))];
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

    /** Enter in a setting is no reason to save the definition. */
    keep(event) {
        if (['INPUT', 'SELECT'].includes(event.target.tagName)) {
            event.preventDefault();
        }
    }

    say(text) {
        this.statusTarget.textContent = text;
    }

    t(key, values = {}) {
        return Object.entries(values).reduce((text, [name, value]) => text.replaceAll(`%${name}%`, () => value), this.textsValue[key] ?? key);
    }
}

/** An element; "on…" are listeners, "html" its content as markup (the icons below only). */
export function h(tag, attributes = {}, ...children) {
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
export const ICONS = {
    grip: icon('M9 6h.01M15 6h.01M9 12h.01M15 12h.01M9 18h.01M15 18h.01'),
    edit: icon('M4 20h4L19 9l-4-4L4 16zM13 7l4 4'),
    earlier: icon('M19 12H5M11 6l-6 6 6 6'),
    later: icon('M5 12h14M13 6l6 6-6 6'),
    up: icon('M12 19V5M6 11l6-6 6 6'),
    down: icon('M12 5v14M6 13l6 6 6-6'),
    duplicate: icon('M9 9h11v11H9zM5 15H4V4h11v1'),
    remove: icon('M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13'),
    close: icon('M6 6l12 12M18 6L6 18'),
};
