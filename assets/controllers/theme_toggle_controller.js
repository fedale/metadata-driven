import { Controller } from '@hotwired/stimulus';
import { removeCsrfToken } from './csrf_protection_controller.js';

/*
 * The colour theme: light, dark, or auto, the device's colour scheme. A forced theme shows at once:
 * data-gv-theme on <html> (read by app.css and by the gridview-bundle stylesheet). The account's
 * choice is kept for a year in the md_theme cookie (auto too), which base.html.twig reads, before
 * signing in, to set the attribute before the first paint; an account that inherits the
 * workspace's or the system's theme has no cookie.
 *
 * Three uses:
 *   - toggle: the light / dark button of the pages before signing in, which forces the other theme;
 *   - choose: the light / dark / device choice of the account menu, a form whose submit buttons
 *     carry the theme. The submitter is marked pressed, and the choice is also saved in the
 *     profile, in the background, so that it follows the user to other browsers.
 *   - pick: the cards of the same choice on the account page, whose form saves itself (autosave
 *     controller): the page switches at once, and the account menu marks the theme picked. The
 *     first card inherits (""): it carries the theme it gives in data-theme-effective.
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
        const effective = radio.dataset.themeEffective || radio.value;
        this.apply(effective, '' === radio.value);
        document.querySelectorAll('.md-user-menu button[name="theme"]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.value === effective));
        });
    }

    current() {
        const forced = document.documentElement.dataset.gvTheme;
        if ('light' === forced || 'dark' === forced) {
            return forced;
        }

        return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
    }

    // theme: light, dark, or auto (no attribute). inherited: the account chose none, no cookie.
    apply(theme, inherited = false) {
        if ('light' === theme || 'dark' === theme) {
            document.documentElement.dataset.gvTheme = theme;
        } else {
            delete document.documentElement.dataset.gvTheme;
        }
        document.cookie = inherited
            ? `${COOKIE}=; path=/; max-age=0; SameSite=Lax`
            : `${COOKIE}=${'light' === theme || 'dark' === theme ? theme : 'auto'}; path=/; max-age=${ONE_YEAR}; SameSite=Lax`;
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
