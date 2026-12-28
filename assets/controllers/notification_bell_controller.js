import { Controller } from '@hotwired/stimulus';

/*
 * The bell of the top bar: its count of unread notifications asked again when the hub says it changed
 * (assets/realtime.js), if there is one, and every minute, while the page is looked at. The menu is a lazy Turbo Frame: it loads
 * when the bell opens; opened again, it is loaded afresh. The timer stops with the controller,
 * so a Turbo visit replacing the top bar leaves none running. A click outside the menu or Esc
 * closes it, Esc putting the focus back on the bell.
 *
 * The icon of the messages next to it (docs/messages.md) is a link with a count and no menu: only
 * the counting is its own.
 */
const EVERY_MS = 60000;
/** Signals come together, and an open conversation reads what it is told of: the count after them. */
const SOON_MS = 1000;

export default class extends Controller {
    static targets = ['count'];

    static values = { url: String, signal: String };

    connect() {
        this.refresh = this.refresh.bind(this);
        this.toggled = this.toggled.bind(this);
        this.timer = window.setInterval(this.refresh, EVERY_MS);
        this.soon = () => {
            window.clearTimeout(this.soonTimer);
            this.soonTimer = window.setTimeout(this.refresh, SOON_MS);
        };
        this.signalled = ({ detail }) => {
            if (detail.kind === this.signalValue) {
                this.soon();
            }
        };
        document.addEventListener('realtime:signal', this.signalled);
        document.addEventListener('realtime:open', this.soon);
        document.addEventListener('visibilitychange', this.soon);
        if ('conversation' === this.signalValue) {
            document.addEventListener('conversation:read', this.soon);
        }
        this.element.addEventListener('toggle', this.toggled);
        this.closeOutside = this.closeOutside.bind(this);
        this.closeOnEscape = this.closeOnEscape.bind(this);
        document.addEventListener('click', this.closeOutside);
        document.addEventListener('keydown', this.closeOnEscape);
    }

    disconnect() {
        window.clearInterval(this.timer);
        window.clearTimeout(this.soonTimer);
        document.removeEventListener('realtime:signal', this.signalled);
        document.removeEventListener('realtime:open', this.soon);
        document.removeEventListener('visibilitychange', this.soon);
        document.removeEventListener('conversation:read', this.soon);
        this.element.removeEventListener('toggle', this.toggled);
        document.removeEventListener('click', this.closeOutside);
        document.removeEventListener('keydown', this.closeOnEscape);
    }

    closeOutside(event) {
        if (this.element.open && !this.element.contains(event.target)) {
            this.element.open = false;
        }
    }

    closeOnEscape(event) {
        if ('Escape' === event.key && this.element.open) {
            this.element.open = false;
            this.element.querySelector('summary')?.focus();
        }
    }

    toggled() {
        if (!this.element.open) {
            return;
        }
        const frame = this.element.querySelector('turbo-frame');
        if (frame && frame.complete) {
            frame.reload();
        }
    }

    async refresh() {
        if (document.hidden) {
            return;
        }
        try {
            const response = await fetch(this.urlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                return;
            }
            const { unread } = await response.json();
            this.show(Number(unread) || 0);
        } catch (error) {
            // Offline for a moment: the next minute tries again.
            console.warn('The count of what is unread could not be read.', error);
        }
    }

    show(unread) {
        if (!this.hasCountTarget) {
            return;
        }
        this.countTarget.textContent = String(unread);
        this.countTarget.hidden = 0 === unread;
    }
}
