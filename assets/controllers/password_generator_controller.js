import { Controller } from '@hotwired/stimulus';

/*
 * A password for someone else's account (docs/internal/user-creation-plan.md): "Generate" fills
 * the field with 20 random characters and shows them, "Copy" puts them on the clipboard (the
 * button says so for a moment, its data-copied-label), "Show" switches the field between hidden
 * and shown. The server checks it as any password: nothing generated is trusted more.
 *
 * Random from crypto.getRandomValues(), with rejection sampling: a byte is kept only below the
 * largest multiple of the alphabet's length, so that every character is as likely (no modulo
 * bias). The alphabet leaves out the characters easy to mistake for one another (0 O, 1 l I).
 */
const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_.!?';
const LENGTH = 20;

export default class extends Controller {
    static targets = ['input', 'copy'];

    generate() {
        const limit = 256 - (256 % ALPHABET.length);
        const chars = [];
        const bytes = new Uint8Array(LENGTH * 2);
        while (chars.length < LENGTH) {
            crypto.getRandomValues(bytes);
            for (const byte of bytes) {
                if (byte < limit && chars.length < LENGTH) {
                    chars.push(ALPHABET[byte % ALPHABET.length]);
                }
            }
        }
        this.inputTarget.value = chars.join('');
        this.inputTarget.type = 'text';
        this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    toggle() {
        this.inputTarget.type = 'password' === this.inputTarget.type ? 'text' : 'password';
    }

    async copy() {
        if ('' === this.inputTarget.value) {
            return;
        }
        try {
            await navigator.clipboard.writeText(this.inputTarget.value);
        } catch {
            return;
        }
        if (!this.hasCopyTarget) {
            return;
        }
        const label = this.copyTarget.textContent;
        this.copyTarget.textContent = this.copyTarget.dataset.copiedLabel ?? label;
        setTimeout(() => { this.copyTarget.textContent = label; }, 2000);
    }
}
