import { Controller } from '@hotwired/stimulus';

/*
 * Copies a text (its value) to the clipboard; the button says so for a moment
 * (its data-copied-label).
 */
export default class extends Controller {
    static values = { text: String };
    static targets = ['button'];

    async copy() {
        try {
            await navigator.clipboard.writeText(this.textValue);
        } catch {
            return;
        }
        if (!this.hasButtonTarget) {
            return;
        }
        const label = this.buttonTarget.textContent;
        this.buttonTarget.textContent = this.buttonTarget.dataset.copiedLabel ?? label;
        setTimeout(() => { this.buttonTarget.textContent = label; }, 2000);
    }
}
