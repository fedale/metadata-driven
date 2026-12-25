import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';

/*
 * The tiles of a dashboard read again every so many minutes (templates/dashboard/show.html.twig):
 * one after the other, those already loaded only, and none while the page is not in view; back in
 * view after its time, at once. The reader can pause it.
 *
 * It must not be noticed but for the values: a tile whose menu is open waits for the next time, the
 * values left open and the focus stay, and a tile that can't be read keeps what it shows. A reader
 * signed out, or a dashboard gone, loads the page again, which tells.
 */
const MINUTE_MS = 60000;

export default class extends Controller {
    static targets = ['bar', 'toggle', 'tile'];
    static values = { minutes: Number, pause: String, resume: String };

    connect() {
        this.paused = false;
        this.running = false;
        this.barTarget.hidden = false;
        this.write();
        this.watch = this.watch.bind(this);
        document.addEventListener('visibilitychange', this.watch);
        this.next();
    }

    disconnect() {
        clearTimeout(this.timer);
        document.removeEventListener('visibilitychange', this.watch);
    }

    toggle() {
        this.paused = !this.paused;
        this.write();
        this.watch();
    }

    write() {
        this.toggleTarget.textContent = this.paused ? this.resumeValue : this.pauseValue;
    }

    /** Counts from now. */
    next() {
        this.due = Date.now() + this.minutesValue * MINUTE_MS;
        this.watch();
    }

    watch() {
        clearTimeout(this.timer);
        if (!this.paused && !this.running && !document.hidden) {
            this.timer = setTimeout(() => this.refresh(), Math.max(0, this.due - Date.now()));
        }
    }

    async refresh() {
        this.running = true;
        for (const tile of this.tileTargets) {
            if (this.paused || document.hidden || !this.element.isConnected) {
                break;
            }
            // Chosen filters may have replaced it while another was being read.
            if (tile.isConnected && tile.hasAttribute('complete') && !tile.querySelector('.md-dashboard__export[open]')) {
                await this.reload(tile);
            }
        }
        this.running = false;
        if (this.element.isConnected) {
            this.next();
        }
    }

    async reload(tile) {
        const open = null !== tile.querySelector('.md-dashboard__values[open]');
        const focused = tile.contains(document.activeElement) ? document.activeElement : null;
        // Neither dimmed while it loads nor drawn with a movement (app.css, dashboard-chart).
        tile.dataset.quiet = '';
        try {
            await tile.reload();
        } finally {
            // Turbo leaves it off when the network fails: what it shows is still there, to refresh next time.
            tile.setAttribute('complete', '');
            const values = tile.querySelector('.md-dashboard__values');
            if (open && values) {
                values.open = true;
            }
            // Only if nothing else took the focus meanwhile.
            if (focused && !focused.isConnected && document.activeElement === document.body) {
                [...tile.querySelectorAll(focused.localName)]
                    .find((element) => element.className === focused.className && element.getAttribute('href') === focused.getAttribute('href'))
                    ?.focus({ preventScroll: true });
            }
            setTimeout(() => delete tile.dataset.quiet, 100);
        }
    }

    /** The answer to a refresh holds no tile: an error, a sign-in page, no such dashboard. */
    missing(event) {
        if (!('quiet' in event.target.dataset)) {
            return;
        }
        event.preventDefault();
        const { response } = event.detail;
        if (response.redirected || 404 === response.status) {
            this.paused = true;
            visit(window.location.href, { action: 'replace' });
        }
    }
}
