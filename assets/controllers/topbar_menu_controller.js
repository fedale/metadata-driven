import { Controller } from '@hotwired/stimulus';

/*
 * The compact menu of the top bar (base.html.twig), on a narrow screen: its button unfolds the
 * links, the workspaces and the sidebar's blocks, which app.css shows from the button's
 * aria-expanded. Esc folds them (focus back on the button), listened for on the document as the
 * sidebar is outside this element; so does Turbo caching the page, so that a visit back does not
 * show them open. On a wide screen the button is hidden and the links always show.
 */
export default class extends Controller {
    static targets = ['toggle'];

    toggle() {
        this.toggleTarget.setAttribute('aria-expanded', this.expanded ? 'false' : 'true');
    }

    close(event) {
        // A page before signing in has no button.
        if (!this.hasToggleTarget || !this.expanded) {
            return;
        }
        this.toggleTarget.setAttribute('aria-expanded', 'false');
        if (event?.type === 'keydown') {
            this.toggleTarget.focus();
        }
    }

    get expanded() {
        return 'true' === this.toggleTarget.getAttribute('aria-expanded');
    }
}
