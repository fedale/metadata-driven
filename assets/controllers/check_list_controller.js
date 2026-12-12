import { Controller } from '@hotwired/stimulus';

/*
 * A list of rows each with a checkbox (the navigation's objects in no section, ticked to hide
 * them): a bar over it ticks all of the rows shown, none of them, or inverts them; shows every
 * row or only the ticked ones, with their count; and keeps the rows whose label holds every word
 * typed in its search box, ignoring case and accents. The bar is rendered hidden: without
 * JavaScript the list stays as it is. Nothing is saved until the list's form is.
 */
export default class extends Controller {
    static targets = ['tools', 'row', 'box', 'count', 'input', 'lens', 'reset', 'empty', 'viewAll', 'viewSelected'];

    connect() {
        this.selectedOnly = false;
        this.toolsTarget.hidden = false;
        this.refresh();
    }

    selectAll() {
        this.tick(() => true);
    }

    selectNone() {
        this.tick(() => false);
    }

    invert() {
        this.tick((box) => !box.checked);
    }

    viewAll() {
        this.selectedOnly = false;
        this.refresh();
    }

    viewSelected() {
        this.selectedOnly = true;
        this.refresh();
    }

    clear(event) {
        if ('' === this.inputTarget.value) {
            return;
        }
        event.preventDefault();
        this.resetSearch();
    }

    resetSearch() {
        this.inputTarget.value = '';
        this.refresh();
        this.inputTarget.focus();
    }

    // Only the rows shown: what a search or "view selected" left out stays as it was.
    tick(value) {
        for (const row of this.rowTargets) {
            if (!row.hidden) {
                const box = this.box(row);
                box.checked = value(box);
            }
        }
        this.refresh();
    }

    refresh() {
        const typed = '' !== this.inputTarget.value;
        // The attribute, not the property: the lens is an <svg>, which has no hidden property.
        this.lensTarget.toggleAttribute('hidden', typed);
        this.resetTarget.toggleAttribute('hidden', !typed);
        const words = normalize(this.inputTarget.value).split(/\s+/).filter(Boolean);
        let shown = 0;
        for (const row of this.rowTargets) {
            const label = normalize(row.dataset.label ?? row.textContent);
            const match = words.every((word) => label.includes(word)) && (!this.selectedOnly || this.box(row).checked);
            row.hidden = !match;
            shown += match ? 1 : 0;
        }
        this.emptyTarget.hidden = shown > 0;
        this.countTarget.textContent = String(this.boxTargets.filter((box) => box.checked).length);
        this.viewAllTarget.setAttribute('aria-pressed', String(!this.selectedOnly));
        this.viewSelectedTarget.setAttribute('aria-pressed', String(this.selectedOnly));
    }

    box(row) {
        return row.querySelector('[data-check-list-target="box"]');
    }
}

function normalize(text) {
    return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
}
