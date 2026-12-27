import { Controller } from '@hotwired/stimulus';

/*
 * The search box of a Records page (templates/record/home.html.twig): as the user types, only the
 * tiles whose label holds every word typed stay, ignoring case and accents; a section left
 * without tiles hides with its heading, and a message says when nothing matches. Once one types,
 * the lens gives way to a button emptying the box; Esc empties it too. Filtering happens in the
 * page: every tile is already there. A page may also have a select of kinds ("kind"): only the tiles
 * with the data-kind chosen stay.
 */
export default class extends Controller {
    static targets = ['input', 'tile', 'section', 'empty', 'lens', 'reset', 'kind'];

    filter() {
        const typed = '' !== this.inputTarget.value;
        // The attribute, not the property: the lens is an <svg>, which has no hidden property.
        if (this.hasLensTarget) {
            this.lensTarget.toggleAttribute('hidden', typed);
        }
        if (this.hasResetTarget) {
            this.resetTarget.toggleAttribute('hidden', !typed);
        }
        const words = normalize(this.inputTarget.value).split(/\s+/).filter(Boolean);
        const kind = this.hasKindTarget ? this.kindTarget.value : '';
        let shown = 0;
        for (const tile of this.tileTargets) {
            const label = normalize(tile.dataset.label ?? tile.textContent);
            const match = words.every((word) => label.includes(word)) && ('' === kind || tile.dataset.kind === kind);
            tile.hidden = !match;
            shown += match ? 1 : 0;
        }
        for (const section of this.sectionTargets) {
            section.hidden = !section.querySelector('[data-tile-filter-target="tile"]:not([hidden])');
        }
        if (this.hasEmptyTarget) {
            this.emptyTarget.hidden = shown > 0;
        }
    }

    clear(event) {
        if ('' === this.inputTarget.value) {
            return;
        }
        event.preventDefault();
        this.reset();
    }

    reset() {
        this.inputTarget.value = '';
        this.filter();
        this.inputTarget.focus();
    }
}

function normalize(text) {
    return text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
}
