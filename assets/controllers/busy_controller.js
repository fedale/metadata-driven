import { Controller } from '@hotwired/stimulus';

/*
 * A <dialog> saying that something long is running (admin/_package_busy.html.twig), from the
 * moment a link or a form of the page with data-busy="<kind>" is followed until the answer
 * replaces the page. It names what runs, the titles whose data-kind is that kind, and counts the
 * time. Its form asks the server to stop it: the answer still comes to the request that runs. The page behind it is inert, so that nothing is sent twice.
 *
 * Every second it reads what the server is at (progress-value, JSON): the line under the title,
 * and the rows of its details.
 */
export default class extends Controller {
    static targets = ['title', 'elapsed', 'cancel', 'progress', 'current', 'bar', 'rows'];
    static values = { progress: String };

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
            // One that asks first (data-turbo-confirm) may still be given up: Turbo asks after this event.
            if (event.target.dataset.busy && !event.target.dataset.turboConfirm) {
                this.show(event.target.dataset.busy);
            }
        });
        listen(document, 'turbo:submit-start', (event) => {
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
        this.timer = setInterval(() => {
            tick();
            this.read();
        }, 1000);
        this.progressTarget.hidden = true;
        this.element.showModal();
    }

    async read() {
        // One at a time: a busy server answers late.
        if (this.reading) {
            return;
        }
        this.reading = true;
        try {
            const response = await fetch(this.progressValue, { headers: { Accept: 'application/json' }, signal: this.abort.signal });
            const { rows } = response.ok ? await response.json() : { rows: [] };
            // Nothing to say (it has just ended, or not begun): what was said last stays.
            if (rows.length > 0) {
                this.draw(rows);
            }
        } catch {
            // The next second asks again.
        } finally {
            this.reading = false;
        }
    }

    draw(rows) {
        const line = (row) => (row.count ? `${row.text}: ${row.count}` : row.text);
        const current = rows[rows.length - 1];
        this.currentTarget.textContent = line(current);
        if (current.total) {
            this.barTarget.max = current.total;
            this.barTarget.value = current.done;
        } else {
            this.barTarget.removeAttribute('value');
        }
        this.rowsTarget.replaceChildren(...rows.map((row) => {
            const item = document.createElement('li');
            item.append(line(row));
            if (row === current) {
                item.setAttribute('aria-current', 'step');
            }
            if (row.names) {
                const names = document.createElement('small');
                names.textContent = row.names;
                item.append(names);
            }

            return item;
        }));
        this.rowsTarget.scrollTop = this.rowsTarget.scrollHeight;
        this.progressTarget.hidden = false;
    }

    async cancel(event) {
        event.preventDefault();
        const button = this.cancelTarget;
        const label = button.textContent;
        button.disabled = true;
        button.textContent = button.dataset.busyLabel;
        this.restore = () => {
            button.disabled = false;
            button.textContent = label;
        };
        try {
            const response = await fetch(event.target.action, { method: 'POST', body: new FormData(event.target) });
            if (!response.ok) {
                this.restore();
            }
        } catch {
            this.restore();
        }
    }

    hide() {
        clearInterval(this.timer);
        this.restore?.();
        if (this.element.open) {
            this.element.close();
        }
    }
}
