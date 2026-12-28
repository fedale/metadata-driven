import { Controller } from '@hotwired/stimulus';

/*
 * Naming things with "@" in a message (templates/messaging/_references.html.twig): what is typed
 * after it is looked up as one writes, and the one chosen is written by its name, what it stands
 * for being kept in a hidden field that the server reads (ReferenceText). An object leads to its
 * records too, looked for in a second step. The arrows move, Enter or Tab chooses, Escape closes.
 */
const TYPED = /(?:^|[\s(])@((?:[^@\s][^@\n]{0,59})?)$/u;
const WAIT_MS = 150;
/** With less room than this over the composer, the menu opens where there is more. */
const ROOM_PX = 240;
/** Between the menu and the edge of the page. */
const EDGE_PX = 8;

export default class extends Controller {
    static targets = ['body', 'names', 'menu', 'button'];

    static values = { url: String };

    connect() {
        this.items = [];
        this.at = null;
        this.menuTarget.id ||= `references-${Math.random().toString(36).slice(2)}`;
        this.bodyTarget.setAttribute('aria-autocomplete', 'list');
        this.bodyTarget.setAttribute('aria-controls', this.menuTarget.id);
    }

    disconnect() {
        this.close();
    }

    /* It does nothing without JavaScript: hidden until here. */
    buttonTargetConnected(button) {
        button.hidden = false;
    }

    /* The button: as typing "@". */
    start() {
        const body = this.bodyTarget;
        const before = body.value.slice(0, body.selectionStart);
        body.setRangeText('' === before || /[\s(]$/.test(before) ? '@' : ' @', body.selectionStart, body.selectionEnd, 'end');
        body.focus();
        this.look();
    }

    look() {
        const body = this.bodyTarget;
        const before = body.value.slice(0, body.selectionStart);
        const typed = body.selectionStart === body.selectionEnd ? before.match(TYPED) : null;
        if (null === typed) {
            this.closed = null;
            this.close();
            return;
        }
        const at = before.length - typed[1].length - 1;
        // Closed by hand here, or a name chosen already and the words after it.
        if (at === this.closed || Object.keys(this.names()).some((name) => `@${typed[1]}`.startsWith(name))) {
            this.close();
            return;
        }
        if (at !== this.at) {
            this.at = at;
            this.within = null;
        }
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.ask(typed[1]), WAIT_MS);
    }

    async ask(query) {
        this.asked?.abort();
        const asked = new AbortController();
        this.asked = asked;
        const parameters = new URLSearchParams({ query });
        if (this.within) {
            parameters.set('within', this.within);
        }
        try {
            const response = await fetch(`${this.urlValue}?${parameters}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: asked.signal });
            // Signed out, the answer is the login page.
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/json')) {
                return;
            }
            const { items } = await response.json();
            if (asked === this.asked) {
                this.show(items);
            }
        } catch (error) {
            if ('AbortError' !== error.name) {
                console.warn('What to name could not be read.', error);
            }
        }
    }

    show(items) {
        this.items = items;
        const menu = this.menuTarget;
        if (0 === items.length && !this.within) {
            this.hide();
            return;
        }
        menu.replaceChildren(...items.map((item, index) => {
            const option = document.createElement('li');
            option.id = `${menu.id}-${index}`;
            option.className = 'md-references__item';
            option.setAttribute('role', 'option');
            const name = document.createElement('span');
            name.className = 'md-references__name';
            name.textContent = item.name;
            const detail = document.createElement('span');
            detail.className = 'md-references__detail';
            detail.textContent = item.detail;
            option.append(name, detail);
            // Before the text area loses the focus.
            option.addEventListener('mousedown', (event) => event.preventDefault());
            option.addEventListener('click', () => this.choose(index));

            return option;
        }));
        if (0 === items.length) {
            menu.textContent = menu.dataset.empty;
        }
        if (menu.hidden) {
            menu.hidden = false;
            this.place();
        }
        menu.scrollTop = 0;
        this.select(0);
    }

    /*
     * Over the composer or, when the conversation is too short for it, under it: within the page and
     * what of it the keyboard of a phone leaves in view. Where a message is edited, the menu is in the
     * form and pushes what follows.
     */
    place() {
        const menu = this.menuTarget;
        menu.classList.remove('md-references--under');
        menu.style.maxHeight = '';
        if ('absolute' !== getComputedStyle(menu).position) {
            return;
        }
        const page = (this.element.closest('.md-page') ?? document.documentElement).getBoundingClientRect();
        const composer = this.element.getBoundingClientRect();
        const { offsetTop: top, height } = window.visualViewport ?? { offsetTop: 0, height: window.innerHeight };
        const over = composer.top - Math.max(page.top, top) - EDGE_PX;
        const under = Math.min(page.bottom, top + height) - composer.bottom - EDGE_PX;
        const isUnder = over < ROOM_PX && under > over;
        menu.classList.toggle('md-references--under', isUnder);
        menu.style.maxHeight = `min(40vh, ${Math.max(0, Math.floor(isUnder ? under : over))}px)`;
    }

    select(index) {
        this.selected = index;
        [...this.menuTarget.children].forEach((option, i) => option.setAttribute('aria-selected', String(i === index)));
        const option = this.menuTarget.children[index];
        if (option) {
            option.scrollIntoView({ block: 'nearest' });
            this.bodyTarget.setAttribute('aria-activedescendant', option.id);
        } else {
            this.bodyTarget.removeAttribute('aria-activedescendant');
        }
    }

    key(event) {
        if (this.menuTarget.hidden || event.isComposing) {
            return;
        }
        const count = this.items.length;
        if ('Escape' === event.key) {
            this.closed = this.at;
            this.close();
        } else if (count > 0 && 'ArrowDown' === event.key) {
            this.select((this.selected + 1) % count);
        } else if (count > 0 && 'ArrowUp' === event.key) {
            this.select((this.selected + count - 1) % count);
        } else if (count > 0 && ('Tab' === event.key || 'Enter' === event.key) && !event.shiftKey) {
            this.choose(this.selected);
        } else {
            return;
        }
        event.preventDefault();
        // Enter does not send the message, too.
        event.stopImmediatePropagation();
    }

    choose(index) {
        const item = this.items[index];
        const body = this.bodyTarget;
        if (item.within) {
            this.within = item.within;
            body.setRangeText('', this.at + 1, body.selectionStart, 'end');
            this.ask('');
            return;
        }
        const names = this.names();
        let text = item.text;
        for (let i = 2; names[text] && names[text] !== item.token; i += 1) {
            text = `${item.text} (${i})`;
        }
        names[text] = item.token;
        this.namesTarget.value = JSON.stringify(names);
        body.setRangeText(`${text} `, this.at, body.selectionStart, 'end');
        this.close();
        body.focus();
    }

    names() {
        return '' === this.namesTarget.value ? {} : JSON.parse(this.namesTarget.value);
    }

    close() {
        window.clearTimeout(this.timer);
        this.asked?.abort();
        this.asked = null;
        this.at = null;
        this.within = null;
        this.hide();
    }

    hide() {
        this.items = [];
        this.menuTarget.hidden = true;
        this.bodyTarget.removeAttribute('aria-activedescendant');
    }
}
