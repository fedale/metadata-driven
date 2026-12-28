import { Controller } from '@hotwired/stimulus';
import { renderStreamMessage } from '@hotwired/turbo';

/*
 * The list of the conversations (messaging/_layout.html.twig), renewed when one of them changes, if
 * there is a hub to say so. The one that is open renews it by itself (conversation controller).
 */
const SOON_MS = 500;

export default class extends Controller {
    static values = { url: String, current: String };

    connect() {
        this.signalled = ({ detail }) => {
            if ('conversation' === detail.kind && (detail.id !== this.currentValue || !document.querySelector('[data-conversation-url-value]'))) {
                this.soon();
            }
        };
        this.seen = () => {
            if (!document.hidden && this.missed) {
                this.soon();
            }
        };
        document.addEventListener('realtime:signal', this.signalled);
        document.addEventListener('visibilitychange', this.seen);
    }

    disconnect() {
        window.clearTimeout(this.timer);
        document.removeEventListener('realtime:signal', this.signalled);
        document.removeEventListener('visibilitychange', this.seen);
    }

    soon() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.renew(), SOON_MS);
    }

    async renew() {
        this.missed = document.hidden;
        if (this.missed) {
            return;
        }
        try {
            const query = new URLSearchParams({ current: this.currentValue });
            const response = await fetch(`${this.urlValue}?${query}`, { headers: { Accept: 'text/vnd.turbo-stream.html' }, credentials: 'same-origin' });
            if (response.ok && response.headers.get('Content-Type')?.startsWith('text/vnd.turbo-stream.html') && this.element.isConnected) {
                renderStreamMessage(await response.text());
            }
        } catch (error) {
            console.warn('The list of the conversations could not be read.', error);
        }
    }
}
