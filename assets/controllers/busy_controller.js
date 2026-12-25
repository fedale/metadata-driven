import { Controller } from '@hotwired/stimulus';

/*
 * A <dialog> saying that something long is running (admin/_package_busy.html.twig), from the
 * moment a link or a form of the page with data-busy="<kind>" is followed until the answer
 * replaces the page. It names what runs, the title whose data-kind is that kind, and counts the
 * time. The page behind it is inert, so that nothing is sent twice.
 */
export default class extends Controller {
    static targets = ['title', 'elapsed'];

    connect() {
        this.abort = new AbortController();
        const listen = (target, type, listener) => target.addEventListener(type, listener, { signal: this.abort.signal });
        listen(document, 'click', (event) => {
            const link = event.target.closest?.('a[data-busy]');
            // Opened in another tab or window, the page here waits for nothing.
            if (link && !event.defaultPrevented && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) {
                this.show(link.dataset.busy);
            }
        });
        listen(document, 'submit', (event) => {
            if (event.target.dataset.busy) {
                this.show(event.target.dataset.busy);
            }
        });
        // Escape would hide it while the request goes on.
        listen(this.element, 'cancel', (event) => event.preventDefault());
        // The request failed (the network), or the page is shown again with the browser's Back.
        listen(document, 'turbo:fetch-request-error', () => this.hide());
        listen(document, 'turbo:before-cache', () => this.hide());
        listen(window, 'pageshow', (event) => event.persisted && this.hide());
    }

    disconnect() {
        this.abort.abort();
        this.hide();
    }

    show(kind) {
        if (this.element.open) {
            return;
        }
        this.titleTargets.forEach((title) => {
            title.hidden = title.dataset.kind !== kind;
        });
        const start = Date.now();
        const tick = () => {
            const seconds = Math.floor((Date.now() - start) / 1000);
            this.elapsedTarget.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        };
        tick();
        this.timer = setInterval(tick, 1000);
        this.element.showModal();
    }

    hide() {
        clearInterval(this.timer);
        if (this.element.open) {
            this.element.close();
        }
    }
}
