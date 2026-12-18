import { Controller } from '@hotwired/stimulus';

/*
 * A page of several forms, each saved on its own (a field's page): once one of them is changed
 * and not saved, a badge says so, and leaving the page (another tab, a link, closing it) asks
 * first. Submitting a form is saving it: no question then. The badge is rendered hidden: without
 * JavaScript nothing is asked.
 */
export default class extends Controller {
    static targets = ['badge'];
    static values = { message: String };

    connect() {
        this.dirty = false;
        this.onChange = (event) => {
            if (event.target.closest('form')) {
                this.mark(true);
            }
        };
        this.onSubmit = () => this.mark(false);
        this.onBeforeUnload = (event) => {
            if (this.dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        // Turbo's visits replace the page without unloading it.
        this.onBeforeVisit = (event) => {
            if (this.dirty && !window.confirm(this.messageValue)) {
                event.preventDefault();
            } else {
                this.mark(false);
            }
        };
        this.element.addEventListener('input', this.onChange);
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('submit', this.onSubmit);
        window.addEventListener('beforeunload', this.onBeforeUnload);
        document.addEventListener('turbo:before-visit', this.onBeforeVisit);
    }

    disconnect() {
        this.element.removeEventListener('input', this.onChange);
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('submit', this.onSubmit);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        document.removeEventListener('turbo:before-visit', this.onBeforeVisit);
    }

    mark(dirty) {
        this.dirty = dirty;
        if (this.hasBadgeTarget) {
            this.badgeTarget.hidden = !dirty;
        }
    }
}
