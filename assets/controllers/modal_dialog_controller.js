import { Controller } from '@hotwired/stimulus';

/*
 * Shows a <dialog> rendered open as a modal one: the page behind it inert, Escape closes it.
 * The server renders it with the open attribute, so that without JavaScript it is still there,
 * in the flow of the page; a dialog already open must be closed before showModal().
 */
export default class extends Controller {
    connect() {
        if (typeof this.element.showModal !== 'function') {
            return;
        }
        this.element.close();
        this.element.showModal();
    }
}
