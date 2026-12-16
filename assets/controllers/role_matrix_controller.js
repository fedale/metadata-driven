import { Controller } from '@hotwired/stimulus';

/*
 * A role's permission grid (admin/_role_permissions.html.twig).
 *
 * - A click on a cell (or Space / Enter on it) opens its menu: Allow, Deny, Custom…. Custom…
 *   opens the cell's conditions page (a saved role's, for an action you hold with no condition
 *   yourself; otherwise the item is disabled and says why). Allow on a custom cell (orange:
 *   allowed, with conditions) marks it plain in the `plain` field, which drops its conditions
 *   when the form is saved; Deny on it asks first, as saving the permission off drops them too.
 *   Without JavaScript a click toggles the cell between allow and deny, as a checkbox.
 * - "all" and "none" beside an object's name allow or deny each of its actions at once. Only the
 *   row's checkboxes change, so a permission you don't hold (a greyed cell, no checkbox) stays
 *   denied; "none" asks first when the row has custom cells.
 *
 * Nothing is saved until the form is.
 */
export default class extends Controller {
    static targets = ['bulk', 'cell', 'plain', 'legend', 'help'];
    static values = { texts: Object };

    connect() {
        for (const element of [...this.bulkTargets, ...this.legendTargets]) {
            element.hidden = false;
        }
        for (const help of this.helpTargets) {
            help.hidden = true;
        }
        for (const cell of this.cellTargets) {
            cell.querySelector('input[type="checkbox"]')?.setAttribute('aria-haspopup', 'menu');
        }
        this.menu = null;
        this.dirty = false;
        this.onClick = (event) => this.click(event);
        this.onKeyDown = (event) => this.keyDown(event);
        this.onOutside = (event) => {
            if (this.menu && !this.menu.contains(event.target)) {
                this.close(false);
            }
        };
        this.element.addEventListener('click', this.onClick);
        this.element.addEventListener('keydown', this.onKeyDown);
        document.addEventListener('pointerdown', this.onOutside);
        // The rest of the form is lost too on leaving for a conditions page: the roles included,
        // the other permissions.
        this.onChange = () => { this.dirty = true; };
        this.form = this.element.closest('form');
        this.form?.addEventListener('change', this.onChange);
    }

    disconnect() {
        this.close(false);
        this.element.removeEventListener('click', this.onClick);
        this.element.removeEventListener('keydown', this.onKeyDown);
        document.removeEventListener('pointerdown', this.onOutside);
        this.form?.removeEventListener('change', this.onChange);
    }

    all(event) {
        this.tick(event, true);
    }

    none(event) {
        const row = event.currentTarget.closest('tr');
        const custom = [...row.querySelectorAll('.md-perm-matrix__cell--custom input:checked')];
        if (custom.length && !window.confirm(this.textsValue.none)) {
            return;
        }
        this.tick(event, false);
    }

    tick(event, checked) {
        const row = event.currentTarget.closest('tr');
        for (const box of row.querySelectorAll('input[type="checkbox"]')) {
            box.checked = checked;
        }
        this.dirty = true;
    }

    // The form's reset brings the checkboxes back; the cells marked plain come back custom.
    reset() {
        for (const cell of this.cellTargets) {
            if (cell.dataset.wasCustom) {
                cell.classList.add('md-perm-matrix__cell--custom');
            }
        }
        if (this.hasPlainTarget) {
            this.plainTarget.value = '';
        }
        this.dirty = false;
    }

    // ---- The menu

    // A click on a cell's toggle (its label) opens the menu instead of ticking the checkbox.
    click(event) {
        const toggle = event.target.closest('label.md-perm-matrix__toggle');
        const cell = toggle?.closest('td[data-role-matrix-target~="cell"]');
        if (!cell || !this.element.contains(cell)) {
            return;
        }
        event.preventDefault();
        this.show(cell);
    }

    keyDown(event) {
        const cell = event.target.matches('input[type="checkbox"]') ? event.target.closest('td[data-role-matrix-target~="cell"]') : null;
        if (cell && (event.key === ' ' || event.key === 'Enter')) {
            event.preventDefault();
            this.show(cell);
        }
    }

    show(cell) {
        this.close(false);
        const custom = cell.classList.contains('md-perm-matrix__cell--custom');
        const box = cell.querySelector('input[type="checkbox"]');
        const menu = document.createElement('div');
        menu.className = 'md-perm-menu';
        menu.setAttribute('role', 'menu');
        menu.setAttribute('aria-label', cell.querySelector('label')?.title ?? '');
        const items = [
            ['allow', this.textsValue.allow, () => this.allow(cell, box, custom), box.checked && !custom, null],
            ['deny', this.textsValue.deny, () => this.deny(box, custom), !box.checked, null],
            ['custom', this.textsValue.custom, () => this.custom(cell), box.checked && custom, cell.dataset.customUrl ? null : cell.dataset.customWhy],
        ];
        for (const [kind, text, run, current, disabledWhy] of items) {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = `md-perm-menu__item md-perm-menu__item--${kind}`;
            item.setAttribute('role', 'menuitemradio');
            item.setAttribute('aria-checked', current ? 'true' : 'false');
            // The cell's own icon for the choice: the menu reads as the grid does.
            const icon = cell.querySelector(`.md-perm-matrix__${kind}`)?.cloneNode(true);
            if (icon) {
                item.append(icon);
            }
            item.append(text);
            if (disabledWhy) {
                item.setAttribute('aria-disabled', 'true');
                item.title = disabledWhy;
            } else {
                item.addEventListener('click', () => {
                    this.close(true);
                    run();
                });
            }
            menu.append(item);
        }
        // What an included role brings isn't this cell's to deny: the menu says so.
        const inherited = cell.querySelector('[data-inherited-text]')?.textContent.trim();
        if (inherited) {
            const note = document.createElement('p');
            note.id = 'role-matrix-inherited';
            note.className = 'md-perm-menu__note';
            note.textContent = `${inherited}. ${this.textsValue.inherited}`;
            menu.setAttribute('aria-describedby', note.id);
            menu.append(note);
        }
        // On the body, above the grid's overflow: its keys are its own, not the grid's.
        menu.addEventListener('keydown', (event) => this.menuKey(event));
        document.body.append(menu);
        const rect = cell.getBoundingClientRect();
        const left = Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8);
        const top = rect.bottom + menu.offsetHeight + 8 > window.innerHeight ? rect.top - menu.offsetHeight : rect.bottom;
        menu.style.left = `${Math.max(8, left) + window.scrollX}px`;
        menu.style.top = `${Math.max(8, top) + window.scrollY}px`;
        this.menu = menu;
        this.opener = box;
        (menu.querySelector('[aria-checked="true"]') ?? menu.firstElementChild).focus();
    }

    menuKey(event) {
        const items = [...this.menu.querySelectorAll('[role="menuitemradio"]')];
        const index = items.indexOf(document.activeElement);
        const moves = { ArrowDown: 1, ArrowUp: -1, Home: -index, End: items.length - 1 - index };
        if (event.key in moves) {
            event.preventDefault();
            items[(index + moves[event.key] + items.length) % items.length].focus();
        } else if (event.key === 'Escape' || event.key === 'Tab') {
            event.preventDefault();
            this.close(true);
        }
    }

    close(refocus) {
        if (!this.menu) {
            return;
        }
        this.menu.remove();
        this.menu = null;
        if (refocus) {
            this.opener?.focus();
        }
    }

    allow(cell, box, custom) {
        // Allow is plain allow: a custom cell's conditions go, even one denied meanwhile.
        if (custom) {
            if (!window.confirm(this.textsValue.plain)) {
                return;
            }
            this.markPlain(cell);
        }
        box.checked = true;
        this.dirty = true;
    }

    deny(box, custom) {
        if (custom && box.checked && !window.confirm(this.textsValue.drop)) {
            return;
        }
        box.checked = false;
        this.dirty = true;
    }

    custom(cell) {
        if (this.dirty && !window.confirm(this.textsValue.unsaved)) {
            return;
        }
        window.location.assign(cell.dataset.customUrl);
    }

    markPlain(cell) {
        cell.dataset.wasCustom = '1';
        cell.classList.remove('md-perm-matrix__cell--custom');
        if (this.hasPlainTarget) {
            const plain = new Set(this.plainTarget.value.split(/\s+/).filter(Boolean));
            plain.add(cell.dataset.cell);
            this.plainTarget.value = [...plain].join(' ');
        }
    }
}
