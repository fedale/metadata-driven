import './stimulus_bootstrap.js';
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
// The date filters' picker: its JavaScript is imported by the gridview controller, its CSS here.
import 'flatpickr/dist/flatpickr.min.css';
import './styles/grid.scss';
import './styles/app.css';

// Remote autocompletes (relation fields): UX Autocomplete shows every option loaded so far
// ("score" always 1, the server filters), so the results of an earlier search linger next to
// the new ones. Keep only the options whose label contains what is typed: the server's results
// always do.
document.addEventListener('autocomplete:pre-connect', (event) => {
    const options = event.detail.options;
    // The content scrolls sideways (docs/architecture.md, "Page layout"), so it clips what sticks
    // out of it: a dropdown opened near its bottom would scroll inside it. Hang the dropdown on the
    // body instead, except in a dialog, whose top layer would cover a dropdown outside it.
    if (!(event.target instanceof Element && event.target.closest('dialog'))) {
        options.dropdownParent = 'body';
    }
    if (typeof options.load !== 'function') {
        return;
    }
    const labelField = options.labelField ?? 'text';
    options.score = (search) => {
        const term = search.trim().toLocaleLowerCase();

        return (item) => ('' === term || String(item[labelField] ?? '').toLocaleLowerCase().includes(term) ? 1 : 0);
    };
});

// The theme after a Turbo visit: Turbo replaces the body but keeps the <html> it has (only its
// lang and dir follow), so data-gv-theme would stay the one of the first page, and a theme just
// saved (the workspace's, on its settings) would show only after a reload. The new body carries
// the page's theme in data-md-theme (base.html.twig): copied onto <html> before the body is drawn,
// so the page never shows in the old one. auto: no attribute, the device's colour scheme.
document.addEventListener('turbo:before-render', (event) => {
    const theme = event.detail.newBody.dataset.mdTheme;
    if (undefined === theme) {
        return;
    }
    if ('light' === theme || 'dark' === theme) {
        document.documentElement.dataset.gvTheme = theme;
    } else {
        delete document.documentElement.dataset.gvTheme;
    }
});

// The browser's time zone, for the server: the automatic time zone of the dates with a time
// (docs/settings.md). Written when it is missing or has changed (a trip); the page that first
// sends it is still shown in UTC, the next ones in it.
(() => {
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    if (!zone) {
        return;
    }
    const cookie = document.cookie.split('; ').find((part) => part.startsWith('md_tz='));
    if (cookie !== `md_tz=${encodeURIComponent(zone)}`) {
        document.cookie = `md_tz=${encodeURIComponent(zone)}; path=/; max-age=${60 * 60 * 24 * 365}; SameSite=Lax`;
    }
})();
