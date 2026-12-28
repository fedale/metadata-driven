import { Controller } from '@hotwired/stimulus';
import { renderStreamMessage } from '@hotwired/turbo';

/*
 * An open conversation (templates/messaging/show.html.twig), on its latest messages: it asks what
 * changed every ten seconds while the page is looked at, the answer being Turbo Streams, and shows
 * the last message, unless one is reading further up. Enter sends, Shift+Enter starts a line; on
 * a touch screen, whose keyboard has no Shift+Enter, Enter starts a line. Reply quotes a message in
 * the composer without leaving the page, which would lose what is written. The list of emoji, one
 * for the page, writes in the message or reacts to one. A page of older messages asks nothing: it has
 * no address to ask.
 */
const EVERY_MS = 10000;
/** As far from the bottom, one is still at the bottom. */
const NEAR_PX = 120;

export default class extends Controller {
    static targets = ['messages', 'state', 'composer', 'body', 'reply', 'replyAuthor', 'replyText', 'replyTo', 'picker', 'emojiButton'];

    static values = { url: String };

    connect() {
        if (!this.hasUrlValue) {
            return;
        }
        this.ask = this.ask.bind(this);
        this.timer = window.setInterval(this.ask, EVERY_MS);
        document.addEventListener('visibilitychange', this.ask);
        // A link to a message leads to it.
        if (!window.location.hash) {
            this.toTheEnd();
        }
        this.atTheEnd = true;
        this.scrolled = () => {
            const list = this.messagesTarget;
            this.atTheEnd = list.scrollHeight - list.scrollTop - list.clientHeight < NEAR_PX;
        };
        this.messagesTarget.addEventListener('scroll', this.scrolled);
        this.added = new MutationObserver(() => {
            if (this.atTheEnd) {
                this.toTheEnd();
            }
        });
        this.added.observe(this.messagesTarget, { childList: true });
        // The page may come from Turbo's cache.
        this.ask();
    }

    disconnect() {
        if (!this.hasUrlValue) {
            return;
        }
        window.clearInterval(this.timer);
        document.removeEventListener('visibilitychange', this.ask);
        this.messagesTarget.removeEventListener('scroll', this.scrolled);
        this.added.disconnect();
    }

    toTheEnd() {
        this.messagesTarget.scrollTop = this.messagesTarget.scrollHeight;
    }

    async ask() {
        if (document.hidden || this.asking || !this.hasStateTarget) {
            return;
        }
        this.asking = true;
        const query = new URLSearchParams();
        this.stateTarget.querySelectorAll('input').forEach((input) => query.set(input.name, input.value));
        const asked = query.toString();
        try {
            const response = await fetch(`${this.urlValue}?${asked}`, { headers: { Accept: 'text/vnd.turbo-stream.html' }, credentials: 'same-origin' });
            // 204: nothing changed. Signed out, the answer is the login page.
            if (response.status !== 200 || !response.headers.get('Content-Type')?.startsWith('text/vnd.turbo-stream.html')) {
                return;
            }
            const streams = await response.text();
            // A message sent meanwhile brought the page further than this answer.
            const now = new URLSearchParams();
            this.stateTarget.querySelectorAll('input').forEach((input) => now.set(input.name, input.value));
            if (this.element.isConnected && now.toString() === asked) {
                renderStreamMessage(streams);
            }
        } catch (error) {
            // Offline for a moment: the next time tries again.
            console.warn('The conversation could not be read.', error);
        } finally {
            this.asking = false;
        }
    }

    key(event) {
        if ('Enter' !== event.key || event.shiftKey || event.isComposing || window.matchMedia('(pointer: coarse)').matches) {
            return;
        }
        event.preventDefault();
        if (this.bodyTarget.value.trim() !== '') {
            this.sending = true;
            this.atTheEnd = true;
            event.target.form.requestSubmit();
        }
    }

    /* The composer is a new one after each message: the focus stays in it. */
    bodyTargetConnected(body) {
        if (this.sending) {
            this.sending = false;
            body.focus();
        }
    }

    reply(event) {
        if (!this.hasComposerTarget) {
            return;
        }
        event.preventDefault();
        const { message, author, text } = event.currentTarget.dataset;
        this.quote(message, author, text);
        this.bodyTarget.focus();
    }

    cancelReply(event) {
        event.preventDefault();
        this.quote('', '', '');
        this.bodyTarget.focus();
    }

    quote(message, author, text) {
        this.replyToTarget.value = message;
        this.replyAuthorTarget.textContent = author;
        this.replyTextTarget.textContent = text;
        this.replyTarget.hidden = '' === message;
    }

    /* What opens the list does nothing without JavaScript: hidden until here. */
    emojiButtonTargetConnected(button) {
        button.hidden = 'function' !== typeof this.pickerTarget.showPopover;
    }

    pickForMessage() {
        this.picked = (emoji) => {
            const body = this.bodyTarget;
            body.setRangeText(emoji, body.selectionStart, body.selectionEnd, 'end');
            body.focus();
        };
        this.pickerTarget.showPopover();
    }

    pickReaction(event) {
        const { form } = event.currentTarget;
        this.picked = (emoji) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'add';
            input.value = emoji;
            form.append(input);
            form.requestSubmit();
            input.remove();
        };
        this.pickerTarget.showPopover();
    }

    pick(event) {
        this.pickerTarget.hidePopover();
        this.picked?.(event.currentTarget.textContent);
        this.picked = null;
    }
}
