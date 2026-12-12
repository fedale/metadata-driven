import { Controller } from '@hotwired/stimulus';

/*
 * An action asking for a confirmation in a dialog (account/_password_dialog.html.twig): the
 * server renders the dialog open, in the flow of the page, and its opener hidden, which is the
 * page without JavaScript. Here the dialog closes, the opener shows and opens it as a modal one
 * (Escape or Cancel close it, its field emptied). The opener may be a link to the dialog's id
 * (admin/navigation.html.twig's "Add section"): it opens the dialog instead of following it.
 */
export default class extends Controller {
    static targets = ['dialog', 'opener', 'cancel', 'field'];

    connect() {
        if (typeof this.dialogTarget.showModal !== 'function') {
            return;
        }
        this.dialogTarget.close();
        this.openerTarget.hidden = false;
        this.cancelTargets.forEach((button) => {
            button.hidden = false;
        });
        this.reset = this.reset.bind(this);
        this.dialogTarget.addEventListener('close', this.reset);
    }

    disconnect() {
        this.dialogTarget.removeEventListener('close', this.reset);
    }

    open(event) {
        event?.preventDefault();
        this.dialogTarget.showModal();
        this.fieldTargets[0]?.focus();
    }

    close() {
        this.dialogTarget.close();
    }

    reset() {
        this.fieldTargets.forEach((field) => {
            field.value = '';
        });
    }
}
