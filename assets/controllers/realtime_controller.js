import { Controller } from '@hotwired/stimulus';
import { enter, leave } from '../realtime.js';

/*
 * On the pages of who is signed in, when there is a hub (base.html.twig): listens to it, through
 * the connection the pages share.
 */
export default class extends Controller {
    static values = { url: String };

    connect() {
        enter(this.urlValue);
    }

    disconnect() {
        leave();
    }
}
