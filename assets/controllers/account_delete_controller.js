import { Controller } from '@hotwired/stimulus';

/*
 * Deleting the account (/account/delete): the button stays disabled until the account's email is
 * typed (any case). Given a dialog target, a link opening it (open) and Cancel closing it (close).
 * The server checks the email and the password again.
 */
export default class extends Controller {
    static targets = ['dialog', 'email', 'submit'];
    static values = { email: String };

    connect() {
        this.check();
    }

    open(event) {
        if (!this.hasDialogTarget || typeof this.dialogTarget.showModal !== 'function') {
            return;
        }
        event.preventDefault();
        this.dialogTarget.showModal();
        this.emailTarget.focus();
    }

    close(event) {
        if (!this.hasDialogTarget) {
            return;
        }
        event.preventDefault();
        this.dialogTarget.close();
        this.emailTarget.value = '';
        this.check();
    }

    check() {
        if (!this.hasSubmitTarget || !this.hasEmailTarget) {
            return;
        }
        this.submitTarget.disabled = this.emailTarget.value.trim().toLowerCase() !== this.emailValue.toLowerCase();
    }
}
