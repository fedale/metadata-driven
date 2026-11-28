import { Controller } from '@hotwired/stimulus';

/*
 * The account menu of the top bar (account/_menu.html.twig): the avatar opens and closes it;
 * Esc (focus back on the avatar), a click outside it, or Turbo caching the page closes it, so
 * that a visit back does not show it open.
 */
export default class extends Controller {
    static targets = ['toggle', 'panel'];

    toggle() {
        this.panelTarget.hidden ? this.open() : this.close();
    }

    open() {
        this.panelTarget.hidden = false;
        this.toggleTarget.setAttribute('aria-expanded', 'true');
    }

    close(event) {
        if (this.panelTarget.hidden) {
            return;
        }
        this.panelTarget.hidden = true;
        this.toggleTarget.setAttribute('aria-expanded', 'false');
        if (event?.type === 'keydown') {
            this.toggleTarget.focus();
        }
    }

    closeOutside(event) {
        if (!this.element.contains(event.target)) {
            this.close();
        }
    }
}
