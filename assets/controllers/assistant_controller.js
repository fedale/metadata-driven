import { Controller } from '@hotwired/stimulus';

/*
 * The assistant's panel (docs/assistant.md, templates/assistant/_panel.html.twig): opened by the
 * top bar's button, kept across Turbo visits (data-turbo-permanent), the conversation shown last
 * remembered for the tab. A message, or a decision on the calls waiting, is posted with the
 * panel's token; the answer is a stream of server-sent events read as it comes: text (pieces of
 * the reply), reply (the reply's HTML, in place of its pieces), tool (a call and how it went),
 * confirm (calls waiting for a yes or no), notice, conversation (the new one's id) and done.
 * The HTML of a reply is the server's, from Markdown with any raw HTML escaped; everything else
 * goes in as text.
 */
const STORED = 'md-assistant';

export default class extends Controller {
    static targets = ['messages', 'intro', 'confirm', 'input', 'submit', 'history', 'remove'];

    static values = { conversationsUrl: String, startUrl: String, token: String, texts: Object };

    connect() {
        this.conversation = null;
        this.busy = false;
        this.bubble = null;
        this.toggled = this.toggled.bind(this);
        document.addEventListener('click', this.toggled);
        const stored = this.stored();
        if (stored.open) {
            this.show();
        }
        if (stored.conversation) {
            this.load(stored.conversation);
        }
    }

    disconnect() {
        document.removeEventListener('click', this.toggled);
    }

    toggled(event) {
        const button = event.target.closest('[aria-controls="assistant-panel"]');
        if (!button) {
            return;
        }
        if (this.element.hidden) {
            this.show();
        } else {
            this.close();
        }
    }

    show() {
        this.element.hidden = false;
        this.syncToggles();
        this.store({ open: true });
        this.list();
        this.inputTarget.focus();
    }

    close() {
        this.element.hidden = true;
        this.syncToggles();
        this.store({ open: false });
    }

    syncToggles() {
        document.querySelectorAll('[aria-controls="assistant-panel"]').forEach((button) => {
            button.setAttribute('aria-expanded', String(!this.element.hidden));
        });
    }

    keydown(event) {
        if ('Enter' === event.key && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            this.element.querySelector('form').requestSubmit();
        }
    }

    // The member's conversations, in the select: a new one first.
    async list() {
        const response = await fetch(this.conversationsUrlValue, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            return;
        }
        const { conversations } = await response.json();
        this.historyTarget.replaceChildren(new Option(this.textsValue.new, ''));
        for (const conversation of conversations) {
            this.historyTarget.add(new Option(conversation.title, conversation.id));
        }
        this.historyTarget.value = this.conversation ?? '';
    }

    open() {
        const id = this.historyTarget.value;
        if ('' === id) {
            this.reset();
        } else {
            this.load(id);
        }
    }

    reset() {
        this.conversation = null;
        this.store({ conversation: null });
        this.messagesTarget.replaceChildren(this.introTarget);
        this.introTarget.hidden = false;
        this.confirmTarget.hidden = true;
        this.removeTarget.hidden = true;
        this.historyTarget.value = '';
    }

    async load(id) {
        const response = await fetch(`${this.conversationsUrlValue}/${id}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) {
            this.reset();
            return;
        }
        const conversation = await response.json();
        this.reset();
        this.conversation = conversation.id;
        this.store({ conversation: conversation.id });
        this.removeTarget.hidden = false;
        this.introTarget.hidden = true;
        this.historyTarget.value = conversation.id;
        for (const item of conversation.items) {
            if ('user' === item.kind) {
                this.add('user').textContent = item.text;
            } else if ('assistant' === item.kind) {
                this.add('assistant').innerHTML = item.html;
            } else {
                this.tool(item);
            }
        }
        this.confirmCalls(conversation.pending);
        this.scroll();
    }

    async remove() {
        if (!this.conversation || !window.confirm(this.textsValue.delete_confirm)) {
            return;
        }
        await fetch(`${this.conversationsUrlValue}/${this.conversation}`, { method: 'DELETE', headers: { 'X-CSRF-Token': this.tokenValue } });
        this.reset();
        this.list();
    }

    send(event) {
        event.preventDefault();
        const text = this.inputTarget.value.trim();
        if ('' === text || this.busy) {
            return;
        }
        this.inputTarget.value = '';
        this.introTarget.hidden = true;
        this.confirmTarget.hidden = true;
        this.add('user').textContent = text;
        const url = this.conversation ? `${this.conversationsUrlValue}/${this.conversation}/messages` : this.startUrlValue;
        this.stream(url, { text });
    }

    decide(allowed) {
        if (!this.conversation || this.busy) {
            return;
        }
        this.confirmTarget.hidden = true;
        this.stream(`${this.conversationsUrlValue}/${this.conversation}/decision`, { allowed });
    }

    async stream(url, body) {
        this.working(true);
        this.bubble = null;
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', 'X-CSRF-Token': this.tokenValue },
                body: JSON.stringify(body),
            });
            if (!response.ok || !response.body) {
                const error = await response.json().catch(() => ({}));
                this.notice(error.error ?? error.detail ?? this.textsValue.failed);
                return;
            }
            const reader = response.body.pipeThrough(new TextDecoderStream()).getReader();
            let buffer = '';
            for (;;) {
                const { value, done } = await reader.read();
                if (done) {
                    break;
                }
                buffer += value;
                let end;
                while (-1 !== (end = buffer.indexOf('\n\n'))) {
                    this.event(buffer.slice(0, end));
                    buffer = buffer.slice(end + 2);
                }
            }
        } catch {
            this.notice(this.textsValue.failed);
        } finally {
            this.working(false);
        }
    }

    event(raw) {
        let type = 'message';
        const data = [];
        for (const line of raw.split('\n')) {
            if (line.startsWith('event:')) {
                type = line.slice(6).trim();
            } else if (line.startsWith('data:')) {
                data.push(line.slice(5).replace(/^ /, ''));
            }
        }
        if (0 === data.length) {
            return;
        }
        const payload = JSON.parse(data.join('\n'));
        switch (type) {
            case 'conversation':
                this.conversation = payload.id;
                this.store({ conversation: payload.id });
                this.removeTarget.hidden = false;
                this.historyTarget.add(new Option(payload.title, payload.id), 1);
                this.historyTarget.value = payload.id;
                break;
            case 'text':
                this.bubble ??= this.add('assistant');
                this.bubble.textContent += payload.text;
                break;
            case 'reply':
                (this.bubble ?? this.add('assistant')).innerHTML = payload.html;
                this.bubble = null;
                break;
            case 'tool':
                this.bubble = null;
                this.tool(payload);
                break;
            case 'confirm':
                this.confirmCalls(payload.calls);
                break;
            case 'notice':
                this.notice(payload.message);
                break;
            default:
                break;
        }
        this.scroll();
    }

    tool(call) {
        let line = this.messagesTarget.querySelector(`[data-call="${CSS.escape(call.id)}"]`);
        if (!line) {
            line = this.add('tool');
            line.dataset.call = call.id;
        }
        line.dataset.status = call.status;
        line.textContent = `${call.title} · ${this.textsValue[call.status] ?? call.status}`;
    }

    confirmCalls(calls) {
        if (!calls || 0 === calls.length) {
            this.confirmTarget.hidden = true;
            return;
        }
        const box = this.confirmTarget;
        box.replaceChildren();
        const title = document.createElement('p');
        title.className = 'md-assistant__confirm-title';
        title.textContent = this.textsValue.waiting;
        box.append(title);
        for (const call of calls) {
            const details = document.createElement('details');
            details.className = 'md-assistant__call';
            const summary = document.createElement('summary');
            summary.textContent = call.destructive ? `${call.title} · ${this.textsValue.destructive}` : call.title;
            const pre = document.createElement('pre');
            pre.textContent = call.arguments;
            details.append(summary, pre);
            box.append(details);
        }
        const actions = document.createElement('div');
        actions.className = 'md-assistant__confirm-actions';
        const allow = document.createElement('button');
        allow.type = 'button';
        allow.className = 'gv-btn gv-btn-primary';
        allow.textContent = this.textsValue.allow;
        allow.addEventListener('click', () => this.decide(true));
        const decline = document.createElement('button');
        decline.type = 'button';
        decline.className = 'gv-btn';
        decline.textContent = this.textsValue.decline;
        decline.addEventListener('click', () => this.decide(false));
        actions.append(allow, decline);
        box.append(actions);
        box.hidden = false;
    }

    notice(message) {
        this.add('notice').textContent = message;
        this.scroll();
    }

    add(kind) {
        const element = document.createElement('div');
        element.className = `md-assistant__item md-assistant__item--${kind}`;
        this.messagesTarget.append(element);
        return element;
    }

    working(busy) {
        this.busy = busy;
        this.submitTarget.disabled = busy;
        this.element.classList.toggle('md-assistant--busy', busy);
    }

    scroll() {
        this.messagesTarget.scrollTop = this.messagesTarget.scrollHeight;
    }

    stored() {
        try {
            return JSON.parse(window.sessionStorage.getItem(STORED) ?? '{}');
        } catch {
            return {};
        }
    }

    store(change) {
        window.sessionStorage.setItem(STORED, JSON.stringify({ ...this.stored(), ...change }));
    }
}
