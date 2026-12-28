/*
 * The layout of a form view (docs/views.md) as the visual editor changes it: groups of fields, one
 * below the other or side by side. It reads only the HTML it writes, so that nothing is lost:
 *
 *     <div class="md-columns">            groups side by side
 *         <fieldset>                      a group with a frame
 *             <legend>Book</legend>       its title
 *             {title}
 *             {isbn}
 *         </fieldset>
 *         <fieldset>
 *             <div class="md-columns">    its fields side by side
 *                 {price}
 *                 {published_on}
 *             </div>
 *         </fieldset>
 *     </div>
 *     {summary}                           fields without a frame
 *     {block:help}                        a block (docs/admin.md, "Blocks inside the content"), placed
 *                                         as a field is, by the name "block:help"
 *
 * Anything else (another tag, a text, an attribute) makes it not "valid": it is edited as HTML.
 */
const TOKEN = /^\{\s*((?:block:)?[a-z][a-z0-9_]*)\s*\}/;
const ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: ' ' };
const TAGS = [
    ['columns', /^<div\s+class\s*=\s*(["'])\s*md-columns\s*\1\s*>/i],
    ['/columns', /^<\/div\s*>/i],
    ['group', /^<fieldset\s*>/i],
    ['/group', /^<\/fieldset\s*>/i],
    ['title', /^<legend\s*>([^<]*)<\/legend\s*>/i],
    ['field', TOKEN],
];

export class FormViewModel {
    constructor(text) {
        try {
            this.groups = read(text);
            this.valid = true;
        } catch (error) {
            if (!(error instanceof NotEditable)) {
                throw error;
            }
            this.groups = [];
            this.valid = false;
        }
    }

    /** A copy: what is drawn does not change under the hands of whoever draws it. */
    get data() {
        return { groups: this.groups.map((group) => ({ ...group, fields: [...group.fields] })) };
    }

    addGroup(title) {
        this.groups.push(group({ title }));
    }

    /** Its fields are placed no more. */
    removeGroup(index) {
        const [removed] = this.groups.splice(index, 1);
        // The next one, beside it, starts the row now.
        if (!removed.beside && this.groups[index]) {
            this.groups[index].beside = false;
        }
        this.settle();
    }

    /** Swaps two neighbours: the rows stay as they are. */
    moveGroup(from, to) {
        const [one, other] = [this.groups[from], this.groups[to]];
        [one.beside, other.beside] = [other.beside, one.beside];
        [this.groups[from], this.groups[to]] = [other, one];
        this.settle();
    }

    /** title, framed, columns (its fields side by side) or beside (next to the group before it). */
    setGroup(index, key, value) {
        this.groups[index][key] = value;
        this.settle();
    }

    /** Puts a field in a group before the one at a position, wherever it was; at its end without one. */
    place(field, index, position = Infinity) {
        const target = this.groups[index];
        const at = target.fields.indexOf(field);
        this.unplace(field);
        // Taken away from before it, the position is one less.
        target.fields.splice(at >= 0 && at < position ? position - 1 : position, 0, field);
    }

    unplace(field) {
        this.groups.forEach((one) => {
            one.fields = one.fields.filter((name) => name !== field);
        });
    }

    /** Only a frame has a title, and only frames go side by side. */
    settle() {
        this.groups.forEach((one, index) => {
            if (!one.framed) {
                one.title = '';
            }
            one.beside = one.beside && one.framed && true === this.groups[index - 1]?.framed;
        });
    }

    toString() {
        const lines = [];
        this.groups.forEach((one, index) => {
            const row = one.beside || true === this.groups[index + 1]?.beside;
            if (row && !one.beside) {
                lines.push('<div class="md-columns">');
            }
            lines.push(...write(one).map((line) => (row ? `    ${line}` : line)));
            if (row && !this.groups[index + 1]?.beside) {
                lines.push('</div>');
            }
        });

        return lines.join('\n');
    }
}

class NotEditable extends Error {}

function group(values = {}) {
    return { title: '', framed: true, columns: false, beside: false, fields: [], ...values };
}

function write({ title, framed, columns, fields }) {
    const indented = (lines) => lines.map((line) => `    ${line}`);
    const tokens = fields.map((name) => `{${name}}`);
    const content = columns && tokens.length > 0 ? ['<div class="md-columns">', ...indented(tokens), '</div>'] : tokens;
    if (!framed) {
        return content;
    }
    // A {field} in the title would place the field there; a {t:text} is one.
    const text = title.replace(/\{\s*((?:block:)?[a-z][a-z0-9_]*)\s*\}/g, '$1').trim().replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');

    return ['<fieldset>', ...indented([...('' === text ? [] : [`<legend>${text}</legend>`]), ...content]), '</fieldset>'];
}

function read(text) {
    const parts = split(text);
    const seen = new Set();
    const groups = [];
    const next = () => parts[0]?.type;
    const take = (type) => {
        if (next() !== type) {
            throw new NotEditable();
        }

        return parts.shift().value;
    };
    const fields = () => {
        const names = [];
        while ('field' === next()) {
            const name = take('field');
            // The server refuses it too: which of the two would move?
            if (seen.has(name)) {
                throw new NotEditable();
            }
            seen.add(name);
            names.push(name);
        }

        return names;
    };
    const frame = (beside) => {
        take('group');
        const made = group({ beside });
        if ('title' === next()) {
            made.title = take('title');
        }
        if ('columns' === next()) {
            take('columns');
            made.columns = true;
            made.fields = fields();
            take('/columns');
        } else {
            made.fields = fields();
        }
        take('/group');

        return made;
    };

    while (parts.length > 0) {
        if ('field' === next()) {
            groups.push(group({ framed: false, fields: fields() }));
        } else if ('columns' === next()) {
            take('columns');
            if ('group' === next()) {
                groups.push(frame(false));
                while ('group' === next()) {
                    groups.push(frame(true));
                }
            } else {
                groups.push(group({ framed: false, columns: true, fields: fields() }));
            }
            take('/columns');
        } else {
            groups.push(frame(false));
        }
    }

    return groups;
}

function split(text) {
    const parts = [];
    let rest = text.trimStart();
    while ('' !== rest) {
        const [type, match] = TAGS.map(([name, pattern]) => [name, pattern.exec(rest)]).find(([, found]) => null !== found) ?? [];
        if (undefined === type) {
            throw new NotEditable();
        }
        parts.push({ type, value: 'title' === type ? title(match[1]) : match[1] });
        rest = rest.slice(match[0].length).trimStart();
    }

    return parts;
}

function title(html) {
    const text = html.replace(/&(?:#(\d+)|#x([0-9a-f]+)|([a-z0-9]+));/gi, (entity, decimal, hexadecimal, name) => {
        if (undefined === name) {
            return String.fromCodePoint(decimal ? Number(decimal) : parseInt(hexadecimal, 16));
        }
        if (!(name in ENTITIES)) {
            throw new NotEditable();
        }

        return ENTITIES[name];
    }).replace(/\s+/g, ' ').trim();
    if (/\{\s*(?:block:)?[a-z][a-z0-9_]*\s*\}/.test(text)) {
        throw new NotEditable();
    }

    return text;
}
