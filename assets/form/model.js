import { Scalar, isMap, isScalar, isSeq } from 'yaml';
import { YamlModel, isNull, takeComments } from '../editor/yaml_model.js';
import { FormViewModel } from '../form_view/model.js';

/*
 * A form's YAML (docs/forms.md) as the visual editor changes it. A node, the root or a section, is
 * named by its path: the position of each section from the root down, [] for the root itself.
 * - A key goes where the reference lists it, not after the sections.
 * - What a list or a layout says of a field, a service field or a section follows it: renamed with
 *   it, taken away with it. In a layout only its {token} changes, whatever the HTML around it.
 * - A layout made of groups is changed as that of a form view (form_view/model.js).
 */
const NODE_KEYS = ['name', 'label', 'description', 'object', 'via', 'mode', 'min', 'max', 'inline', 'fields', 'required', 'service_fields', 'columns', 'layout', 'sections'];
const SERVICE_KEYS = ['name', 'type', 'label', 'required', 'ask', 'settings'];
const TEXTS = ['name', 'label', 'description', 'object', 'via', 'mode', 'layout'];

export class FormModel extends YamlModel {
    /** Whether it can be edited by its parts: it parses, and has the shape of a form. */
    get valid() {
        const { contents, errors } = this.document;

        return 0 === errors.length && (isNull(contents) || isNode(contents));
    }

    /** All of it as plain data; the lists left out are empty, but "fields": every field. */
    get data() {
        return plain(this.document.toJS() ?? {});
    }

    /** Another form in place of this one. */
    begin(root) {
        this.document.contents = this.document.createNode({});
        this.document.commentBefore = null;
        this.document.comment = null;
        Object.entries(root).forEach(([key, value]) => this.put(this.document.contents, key, this.scalar(value)));
    }

    /** Sets a key of a node; undefined takes it away. */
    set(path, key, value) {
        this.write(this.node(path), key, undefined === value ? undefined : this.scalar(value));
    }

    // The fields. "all" is every field the node shows when it lists none.

    addField(path, name, all) {
        this.listed(path, all).items.push(this.scalar(name));
    }

    removeField(path, name, all) {
        const list = this.listed(path, all);
        list.items = list.items.filter((item) => item.value !== name);
        this.require(path, name, false);
        this.untoken(this.node(path), name);
    }

    moveField(path, from, to, all) {
        const { items } = this.listed(path, all);
        items.splice(to, 0, ...items.splice(from, 1));
    }

    /** Every field, those added to the object later too, or the list of those there are now. */
    showAll(path, all, on) {
        if (!on) {
            this.listed(path, all);

            return;
        }
        const node = this.node(path);
        const extra = (node.toJS(this.document).fields ?? []).filter((name) => !all.includes(name));
        this.write(node, 'fields', undefined);
        // A system field is shown only when listed.
        extra.forEach((name) => {
            this.require(path, name, false);
            this.untoken(node, name);
        });
    }

    /** Required by the form, though not by the object. */
    require(path, name, on) {
        const node = this.node(path);
        const list = node.get('required', true);
        if (on) {
            if (isSeq(list)) {
                list.items.push(this.scalar(name));
            } else {
                this.write(node, 'required', this.list([name]));
            }
        } else if (isSeq(list)) {
            list.items = list.items.filter((item) => item.value !== name);
            if (0 === list.items.length) {
                this.write(node, 'required', undefined);
            }
        }
    }

    // The service fields, by position.

    addService(path, field) {
        this.append(this.node(path), 'service_fields', this.flow(field));
    }

    setService(path, index, key, value) {
        this.write(this.service(path, index), key, undefined === value ? undefined : this.scalar(value), SERVICE_KEYS);
    }

    renameService(path, index, name) {
        const field = this.service(path, index);
        this.retoken(this.node(path), field.get('name'), name);
        this.write(field, 'name', this.scalar(name), SERVICE_KEYS);
    }

    moveService(path, from, to) {
        const { items } = this.node(path).get('service_fields', true);
        items.splice(to, 0, ...items.splice(from, 1));
    }

    removeService(path, index) {
        this.untoken(this.node(path), this.service(path, index).get('name'));
        this.drop(this.node(path), 'service_fields', index);
    }

    // The sections.

    addSection(path, section) {
        const made = this.document.createNode({});
        Object.entries(section).forEach(([key, value]) => this.put(made, key, this.scalar(value)));
        this.append(this.node(path), 'sections', made);
    }

    renameSection(path, name) {
        const section = this.node(path);
        this.retoken(this.node(path.slice(0, -1)), section.get('name'), name);
        this.write(section, 'name', this.scalar(name));
    }

    /** Among the sections of the same node. */
    moveSection(path, to) {
        const { items } = this.node(path.slice(0, -1)).get('sections', true);
        items.splice(to, 0, ...items.splice(path.at(-1), 1));
    }

    removeSection(path) {
        const parent = this.node(path.slice(0, -1));
        this.untoken(parent, this.node(path).get('name'));
        this.drop(parent, 'sections', path.at(-1));
    }

    /** One record or many: only many have a least and a most. */
    setMany(path, many) {
        this.set(path, 'mode', many ? 'many' : undefined);
        if (!many) {
            this.set(path, 'min', undefined);
            this.set(path, 'max', undefined);
        }
    }

    /** The relation a section goes by: the form fills it in, so it is no field of its. */
    setVia(path, via) {
        const node = this.node(path);
        const fields = node.get('fields', true);
        if (isSeq(fields)) {
            fields.items = fields.items.filter((item) => item.value !== via);
            if (0 === fields.items.length) {
                this.write(node, 'fields', undefined);
            }
        }
        this.require(path, via, false);
        this.untoken(node, via);
        this.set(path, 'via', via);
    }

    /** The fields on a number of columns, or on one line ("inline"): one or the other, and no layout. */
    arrange(path, arrangement) {
        this.set(path, 'layout', undefined);
        this.set(path, 'inline', 'inline' === arrangement ? true : undefined);
        this.set(path, 'columns', 'inline' === arrangement || 1 === Number(arrangement) ? undefined : Number(arrangement));
    }

    /** The fields in a first group, side by side if they were on columns. */
    startGroups(path, title, fields) {
        const groups = new FormViewModel('');
        groups.addGroup(title);
        fields.forEach((name) => groups.place(name, 0));
        groups.setGroup(0, 'columns', (this.node(path).toJS(this.document).columns ?? 1) > 1);
        this.setLayout(path, groups.toString());
    }

    /** Changes the groups of a layout made of them; without groups there is no layout any more. */
    changeGroups(path, change) {
        const groups = new FormViewModel(String(this.node(path).get('layout') ?? ''));
        change(groups);
        this.setLayout(path, groups.toString());
    }

    setLayout(path, text) {
        this.set(path, 'inline', undefined);
        this.set(path, 'columns', undefined);
        if ('' === text) {
            this.set(path, 'layout', undefined);

            return;
        }
        // As one writes it by hand: a line of HTML on a line of its own.
        const written = new Scalar(`${text}\n`);
        written.type = Scalar.BLOCK_LITERAL;
        this.write(this.node(path), 'layout', written);
    }

    // The parts.

    node(path) {
        this.map();

        return path.reduce((node, index) => node.get('sections', true).items[index], this.document.contents);
    }

    service(path, index) {
        return this.node(path).get('service_fields', true).items[index];
    }

    /** The list of the fields, written now if the node had none. */
    listed(path, all) {
        const node = this.node(path);
        if (!isSeq(node.get('fields', true))) {
            this.write(node, 'fields', this.list(all));
        }

        return node.get('fields', true);
    }

    list(names) {
        const list = this.document.createNode([], { flow: true });
        list.items = names.map((name) => this.scalar(name));

        return list;
    }

    append(node, key, item) {
        let list = node.get(key, true);
        if (!isSeq(list)) {
            list = this.document.createNode([]);
            this.write(node, key, list);
        } else if (0 === list.items.length) {
            list.flow = false;
        }
        list.items.push(item);
    }

    /** Takes an item out of a list, and the list with its last one. */
    drop(node, key, index) {
        const list = node.get(key, true);
        list.items.splice(index, 1);
        if (0 === list.items.length) {
            this.write(node, key, undefined);
        }
    }

    /** As put(), a new key before those that come after it in the reference. */
    write(map, key, value, keys = NODE_KEYS) {
        const there = this.pair(map, key);
        this.put(map, key, value);
        if (undefined === value || there) {
            return;
        }
        const next = map.items.findIndex((pair) => keys.indexOf(String(pair.key?.value ?? pair.key)) > keys.indexOf(key));
        if (next >= 0) {
            map.items.splice(next, 0, map.items.pop());
        }
    }

    retoken(node, from, to) {
        this.layout(node, (text) => text.replace(token(from), `{${to}}`));
    }

    /** Takes a token away, with its line when it was alone on it; the layout with its last text. */
    untoken(node, name) {
        this.layout(node, (text) => text.replace(new RegExp(`^[ \\t]*${token(name).source}[ \\t]*(?:\\r?\\n|$)`, 'gm'), '').replace(new RegExp(`[ \\t]?${token(name).source}`, 'g'), ''));
    }

    layout(node, change) {
        const layout = node.get('layout', true);
        if (!isScalar(layout) || 'string' !== typeof layout.value) {
            return;
        }
        const text = change(layout.value);
        if ('' === text.trim()) {
            this.write(node, 'layout', undefined);
        } else if (text !== layout.value) {
            const written = this.scalar(text);
            written.type = layout.type;
            takeComments(layout, written);
            node.set('layout', written);
        }
    }
}

function token(name) {
    return new RegExp(`\\{\\s*${name}\\s*\\}`, 'g');
}

function plain(node) {
    return { ...node, required: node.required ?? [], service_fields: node.service_fields ?? [], sections: (node.sections ?? []).map(plain) };
}

function isNode(node) {
    const names = (key) => isList(node.get(key, true), (item) => isScalar(item) && 'string' === typeof item.value);

    return isMap(node) && TEXTS.every((key) => isNull(node.get(key, true) ?? null) || isScalar(node.get(key, true)))
        && names('fields') && names('required') && isList(node.get('service_fields', true), isMap) && isList(node.get('sections', true), isNode);
}

function isList(node, check) {
    return isNull(node ?? null) || (isSeq(node) && node.items.every(check));
}
