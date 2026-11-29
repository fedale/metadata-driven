import { Controller } from '@hotwired/stimulus';

/*
 * The photo of the account page: the picture chosen shows in place of the current one, with its
 * name, until the profile is saved. The file input is visually hidden; its label is the button.
 */
export default class extends Controller {
    static targets = ['input', 'preview', 'name'];

    disconnect() {
        this.revoke();
    }

    show() {
        const file = this.inputTarget.files[0];
        this.nameTarget.textContent = file ? file.name : '';
        if (!file || !file.type.startsWith('image/')) {
            return;
        }
        this.revoke();
        this.url = URL.createObjectURL(file);
        const image = document.createElement('img');
        image.className = 'md-avatar md-avatar--large';
        image.alt = '';
        image.src = this.url;
        this.previewTarget.replaceChildren(image);
    }

    revoke() {
        if (this.url) {
            URL.revokeObjectURL(this.url);
            this.url = null;
        }
    }
}
