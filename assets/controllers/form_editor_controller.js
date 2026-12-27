import { Controller } from '@hotwired/stimulus';
import { EditorView, basicSetup } from 'codemirror';
import { Decoration, MatchDecorator, ViewPlugin, keymap } from '@codemirror/view';
import { indentWithTab } from '@codemirror/commands';
import { HighlightStyle, syntaxHighlighting } from '@codemirror/language';
import { yaml } from '@codemirror/lang-yaml';
import { tags } from '@lezer/highlight';
import { parseDocument } from 'yaml';

/*
 * The editor of a form's definition (templates/admin/form_edit.html.twig): CodeMirror over the
 * textarea, which it keeps filled in, so the form posts what is typed. Without JavaScript the
 * textarea stays, and the tabs and the status bar stay hidden.
 * - The status bar says whether the YAML parses (or its first error), the lines, the cursor.
 * - Format rewrites the YAML as the yaml library prints it; not when it does not parse. It is there
 *   with the YAML tab only: on the others nothing would be seen to change.
 * - The layout of a view is HTML ("language"): no check, which the server does, and no Format.
 * - A star on the tab while the text differs from the saved one.
 * - Full screen, left with Esc; Ctrl/Cmd+S saves, from anywhere on the page.
 * - The Preview tab loads the saved view in a frame, on first show; or what is written (a form's),
 *   again whenever it is shown after a change.
 * - With a Visual tab (a dashboard's), it is shown first; its controller writes the text through
 *   write(), as if it was typed: it can be undone here too.
 * - A new form starts from what is chosen above it, which replaces the text: start().
 * - The other objects show their first five, then all on "Show all" or once one searches.
 */
export default class extends Controller {
    static targets = ['form', 'card', 'textarea', 'host', 'bar', 'statusBar', 'validity', 'lines', 'cursor',
        'dirty', 'yamlTab', 'previewTab', 'visualTab', 'visualPanel', 'yamlPanel', 'previewPanel', 'frame', 'format', 'fullscreen', 'shortcut',
        'others', 'showAll'];

    static values = { language: { type: String, default: 'yaml' }, valid: String, lines: String, cursor: String };

    connect() {
        this.onKeydown = this.keydown.bind(this);
        document.addEventListener('keydown', this.onKeydown);
        this.collapseOthers();
        if (!this.hasTextareaTarget || !this.hasHostTarget) {
            return;
        }
        this.saved = this.textareaTarget.value;
        this.view = new EditorView({
            doc: this.saved,
            parent: this.hostTarget,
            extensions: [
                basicSetup,
                keymap.of([indentWithTab]),
                ...('yaml' === this.languageValue ? [yaml()] : []),
                syntaxHighlighting(highlightStyle),
                tokens,
                EditorView.contentAttributes.of({ 'aria-label': this.textareaTarget.labels?.[0]?.textContent.trim() ?? '' }),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged) {
                        this.textareaTarget.value = update.state.doc.toString();
                        this.check();
                    }
                    if (update.docChanged || update.selectionSet) {
                        this.position();
                    }
                }),
            ],
        });
        this.cardTarget.classList.add('md-editor--ready');
        this.barTarget.hidden = false;
        this.statusBarTarget.hidden = false;
        this.validityTarget.hidden = 'yaml' !== this.languageValue;
        if (this.hasShortcutTarget) {
            this.shortcutTarget.textContent = /Mac|iP(hone|ad)/.test(navigator.platform) ? '⌘S' : 'Ctrl S';
            this.shortcutTarget.hidden = false;
        }
        this.check();
        this.position();
        if (this.hasVisualPanelTarget) {
            this.showVisual();
        }
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKeydown);
        this.view?.destroy();
        this.view = null;
    }

    keydown(event) {
        if ((event.ctrlKey || event.metaKey) && 's' === event.key.toLowerCase() && this.hasFormTarget) {
            event.preventDefault();
            this.formTarget.requestSubmit();
        } else if ('Escape' === event.key && this.cardTarget?.classList.contains('md-editor--fullscreen')) {
            this.toggleFullscreen();
        }
    }

    check() {
        const text = this.view.state.doc.toString();
        if ('yaml' === this.languageValue) {
            const error = parseDocument(text).errors[0];
            this.validityTarget.classList.toggle('md-editor__validity--invalid', undefined !== error);
            this.validityTarget.textContent = error ? `YAML: ${error.message.split('\n')[0]}` : this.validValue;
        }
        this.dirtyTarget.hidden = text === this.saved;
        this.linesTarget.textContent = this.linesValue.replace('%count%', this.view.state.doc.lines);
    }

    position() {
        const head = this.view.state.selection.main.head;
        const line = this.view.state.doc.lineAt(head);
        this.cursorTarget.textContent = this.cursorValue.replace('%line%', line.number).replace('%column%', head - line.from + 1);
    }

    format() {
        if (!this.view) {
            return;
        }
        const text = this.view.state.doc.toString();
        const document = parseDocument(text);
        if (document.errors.length > 0) {
            return;
        }
        const formatted = document.toString({ lineWidth: 0 });
        if (formatted !== text) {
            this.view.dispatch({ changes: { from: 0, to: text.length, insert: formatted } });
        }
        this.view.focus();
    }

    toggleFullscreen() {
        const on = this.cardTarget.classList.toggle('md-editor--fullscreen');
        this.fullscreenTarget.setAttribute('aria-pressed', String(on));
        document.documentElement.style.overflow = on ? 'hidden' : '';
        this.view?.requestMeasure();
    }

    /** Another start is asked for: once something is written, or was refused, Turbo asks first. */
    start({ target }) {
        if (this.hasTextareaTarget && ('written' in target.dataset || this.textareaTarget.value !== this.textareaTarget.defaultValue)) {
            target.dataset.turboConfirm = target.dataset.confirm;
        } else {
            delete target.dataset.turboConfirm;
        }
    }

    write({ detail: { text } }) {
        const length = this.view?.state.doc.length;
        this.view?.dispatch({ changes: { from: 0, to: length, insert: text } });
    }

    showVisual() {
        this.select('visual');
    }

    showYaml() {
        this.select('yaml');
        this.view?.focus();
    }

    showPreview() {
        if ('draft' in this.frameTarget.dataset) {
            this.drawDraft();
        } else if (!this.frameTarget.getAttribute('src')) {
            this.frameTarget.setAttribute('src', this.frameTarget.dataset.src);
        }
        this.select('preview');
    }

    /** Posts what is written to the page that draws it, inside the frame. */
    drawDraft() {
        const text = this.textareaTarget.value;
        if (text === this.drawn) {
            return;
        }
        this.drawn = text;
        // A new frame each time: another page in the same one would be a step for the Back button.
        const frame = this.frameTarget.cloneNode();
        frame.name = `preview-${Date.now()}`;
        this.frameTarget.replaceWith(frame);
        const form = document.createElement('form');
        form.method = 'post';
        form.action = frame.dataset.draft;
        form.target = frame.name;
        form.hidden = true;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'definition';
        input.value = text;
        form.append(input);
        document.body.append(form);
        form.submit();
        form.remove();
    }

    select(shown) {
        for (const [name, tabs, panels] of [
            ['visual', this.visualTabTargets, this.visualPanelTargets],
            ['yaml', this.yamlTabTargets, this.yamlPanelTargets],
            ['preview', this.previewTabTargets, this.previewPanelTargets],
        ]) {
            tabs.forEach((tab) => tab.setAttribute('aria-selected', String(name === shown)));
            panels.forEach((panel) => {
                panel.hidden = name !== shown;
            });
        }
        this.statusBarTarget.hidden = 'yaml' !== shown;
        this.formatTarget.hidden = 'yaml' !== shown || 'yaml' !== this.languageValue;
    }

    collapseOthers() {
        if (this.hasOthersTarget && this.othersTarget.children.length > 5) {
            this.othersTarget.classList.add('md-form-objects__list--collapsed');
            this.showAllTarget.hidden = false;
        }
    }

    showAllObjects() {
        if (this.hasOthersTarget) {
            this.othersTarget.classList.remove('md-form-objects__list--collapsed');
        }
        if (this.hasShowAllTarget) {
            this.showAllTarget.hidden = true;
        }
    }
}

// Colours from the page's own variables, so the editor follows the light and dark themes.
const highlightStyle = HighlightStyle.define([
    { tag: tags.definition(tags.propertyName), color: 'light-dark(#2a6e4c, #7cc39f)', fontWeight: '600' },
    { tag: [tags.string, tags.special(tags.string)], color: 'light-dark(#7a5a12, #e3c27c)' },
    { tag: tags.lineComment, color: 'var(--gv-color-text-muted)', fontStyle: 'italic' },
    { tag: [tags.labelName, tags.typeName], color: 'light-dark(#1f5f9e, #8ab8ea)' },
    { tag: [tags.separator, tags.punctuation, tags.squareBracket, tags.brace], color: 'var(--gv-color-text-muted)' },
    { tag: [tags.keyword, tags.bool, tags.null, tags.number], color: 'light-dark(#1f5f9e, #8ab8ea)' },
]);

// The {tokens} of a layout ({t:name}, {field}) and its HTML tags, marked inside the YAML strings.
const tokenMark = Decoration.mark({ class: 'cm-md-token' });
const tagMark = Decoration.mark({ class: 'cm-md-tag' });
const decorator = new MatchDecorator({
    regexp: /\{[^{}\s]+\}|<\/?[a-zA-Z][^<>]*>/g,
    decoration: (match) => (match[0].startsWith('<') ? tagMark : tokenMark),
});
const tokens = ViewPlugin.define((view) => ({
    decorations: decorator.createDeco(view),
    update(update) {
        this.decorations = decorator.updateDeco(update, this.decorations);
    },
}), { decorations: (plugin) => plugin.decorations });
