import { Controller } from '@hotwired/stimulus';
import { removeCsrfToken } from './csrf_protection_controller.js';

/*
 * The colour theme. Until one is forced the page follows the system's colour scheme. A forced
 * theme shows at once: data-gv-theme on <html> (read by app.css and by the gridview-bundle
 * stylesheet), kept for a year in the md_theme cookie, which base.html.twig reads to set the
 * attribute before the first paint.
 *
 * Two uses:
 *   - toggle: the light / dark button of the pages before signing in, which forces the other theme;
 *   - choose: the light / dark / system choice of the account menu, a form whose submit buttons
 *     carry the theme ("" for the system's). The submitter is marked pressed, and the choice is
 *     also saved in the profile, in the background, so that it follows the user to other browsers.
 *   - pick: the radios of the same choice on the account page, whose form saves itself (autosave
 *     controller): the page switches at once, and the account menu marks the theme picked.
 *
 * The csrf-protection listener (capture phase) has turned a form's token into a double-submit
 * cookie by the time this runs.
 */
const COOKIE = 'md_theme';
const ONE_YEAR = 60 * 60 * 24 * 365;

export default class extends Controller {
    static targets = ['theme'];

    toggle(event) {
        event.preventDefault();
        const theme = this.current() === 'dark' ? 'light' : 'dark';
        this.apply(theme);

        if (this.element instanceof HTMLFormElement && this.hasThemeTarget) {
            this.themeTarget.value = theme;
            this.save(new FormData(this.element));
        }
    }

    choose(event) {
        event.preventDefault();
        const submitter = event.submitter;
        if (!submitter) {
            return;
        }
        this.apply(submitter.value);
        this.element.querySelectorAll('button[name="theme"]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button === submitter));
        });
        this.save(new FormData(this.element, submitter));
    }

    pick(event) {
        const radio = event.target;
        if (!(radio instanceof HTMLInputElement) || 'radio' !== radio.type) {
            return;
        }
        this.apply(radio.value);
        document.querySelectorAll('.md-user-menu button[name="theme"]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.value === radio.value));
        });
    }

    current() {
        const forced = document.documentElement.dataset.gvTheme;
        if ('light' === forced || 'dark' === forced) {
            return forced;
        }

        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }

    // theme: light, dark, or "" for the system's (no attribute, no cookie).
    apply(theme) {
        if ('light' === theme || 'dark' === theme) {
            document.documentElement.dataset.gvTheme = theme;
            document.cookie = `${COOKIE}=${theme}; path=/; max-age=${ONE_YEAR}; SameSite=Lax`;

            return;
        }
        delete document.documentElement.dataset.gvTheme;
        document.cookie = `${COOKIE}=; path=/; max-age=0; SameSite=Lax`;
    }

    async save(body) {
        const form = this.element;
        try {
            const response = await fetch(form.action, { method: 'POST', body, credentials: 'same-origin' });
            if (!response.ok) {
                console.warn('The theme could not be saved in the profile.', response.status);
            }
        } catch (error) {
            // Offline: the page and the cookie have the theme; the profile keeps the old one.
            console.warn('The theme could not be saved in the profile.', error);
        } finally {
            removeCsrfToken(form);
        }
    }
}
