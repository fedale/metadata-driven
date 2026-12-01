import { Controller } from '@hotwired/stimulus';
import { removeCsrfToken } from './csrf_protection_controller.js';

/*
 * A form that saves itself as it changes (the account page's preferences): a change submits it,
 * the submission goes in the background, and a short "Saved" (or "Not saved") shows by it.
 * The request is marked as XMLHttpRequest, so that the server answers 204 instead of a page and
 * a flash. The form's button, for the page without JavaScript, is hidden.
 *
 * With the reload value (the language), the page comes back once saved, in the new language.
 *
 * The submission goes through requestSubmit(), so that the csrf-protection listener (capture
 * phase) turns the token into a double-submit cookie, as for any form.
 */
const SHOWN_FOR = 2500;

export default class extends Controller {
    static targets = ['submit', 'status'];
    static values = { saved: String, failed: String, reload: Boolean };

    connect() {
        this.submitTargets.forEach((button) => {
            button.hidden = true;
        });
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    change() {
        this.element.requestSubmit();
    }

    async save(event) {
        event.preventDefault();
        const form = this.element;
        let saved = false;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            saved = response.ok;
        } catch (error) {
            // Offline: nothing saved; the choice stays on the page.
            console.warn('The preference could not be saved.', error);
        } finally {
            removeCsrfToken(form);
        }
        if (saved && this.reloadValue) {
            window.location.reload();

            return;
        }
        this.show(saved);
    }

    show(saved) {
        if (!this.hasStatusTarget) {
            return;
        }
        clearTimeout(this.timer);
        this.statusTarget.textContent = saved ? this.savedValue : this.failedValue;
        this.statusTarget.classList.toggle('md-autosave--failed', !saved);
        if (saved) {
            this.timer = setTimeout(() => {
                this.statusTarget.textContent = '';
            }, SHOWN_FOR);
        }
    }
}
