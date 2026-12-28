import { Scalar, isMap, isScalar, isSeq } from 'yaml';
import { YamlModel, isNull } from '../editor/yaml_model.js';

/*
 * The YAML of a workspace's block (docs/admin.md, "Your own blocks") as the visual editor changes it.
 * - A key goes where the reference lists it.
 * - What an item opens is the key it is written under: changing it leaves the item's label and its
 *   "visible_to" as they are.
 * - An empty "visible_to" is refused by the server, as it could be read both ways: the last name
 *   taken away takes the key with it, which is everyone.
 */
export const KINDS = ['object', 'view', 'form', 'dashboard', 'page', 'url'];
const BLOCK_KEYS = ['type', 'label', 'visible_to', 'folds', 'items', 'text', 'dashboard', 'tile'];
const ITEM_KEYS = [...KINDS, 'label', 'visible_to'];

export class BlockModel extends YamlModel {
    /** Whether it can be edited by its parts: it parses, and has the shape of a block. */
    get valid() {
        const { contents, errors } = this.document;
        if (errors.length > 0 || !isMap(contents) || !['menu', 'text', 'tile'].includes(contents.get('type'))) {
            return false;
        }
        const items = contents.get('items', true) ?? null;

        return isNames(contents.get('visible_to', true))
            && (isNull(items) || (isSeq(items) && items.items.every((item) => isMap(item) && isNames(item.get('visible_to', true)))));
    }

    /** All of it as plain data; an item has its "kind" and "target", null when it opens nothing known. */
    get data() {
        const { type, label, visible_to: visibleTo, folds, items, text, dashboard, tile } = this.document.toJS();

        return {
            type, label, folds: true === folds, text, dashboard, tile,
            visibleTo: visibleTo ?? [],
            items: (items ?? []).map((item) => {
                const kind = KINDS.find((one) => one in item) ?? null;

                return { kind, target: null === kind ? null : String(item[kind] ?? ''), label: item.label, visibleTo: item.visible_to ?? [] };
            }),
        };
    }

    /** Sets a key of the block or, with an index, of an item; undefined takes it away. */
    set(key, value, index = null) {
        this.write(this.node(index), key, undefined === value ? undefined : this.scalar(value), index);
    }

    /** A text on several lines is written as one does by hand: under a "|". */
    setText(value) {
        const node = this.scalar(value.includes('\n') ? `${value.trimEnd()}\n` : value);
        if (value.includes('\n')) {
            node.type = Scalar.BLOCK_LITERAL;
        }
        this.write(this.node(null), 'text', node, null);
    }

    addItem({ kind, target, ...others }) {
        const item = this.flow({ ...others });
        this.write(item, kind, this.target(kind, target), 0);
        const block = this.node(null);
        const list = block.get('items', true);
        if (!isSeq(list)) {
            const made = this.document.createNode([]);
            made.items.push(item);
            this.write(block, 'items', made, null);

            return;
        }
        if (0 === list.items.length) {
            list.flow = false;
        }
        list.items.push(item);
    }

    removeItem(index) {
        this.node(null).get('items', true).items.splice(index, 1);
    }

    moveItem(from, to) {
        const { items } = this.node(null).get('items', true);
        items.splice(to, 0, ...items.splice(from, 1));
    }

    /** Another thing to open, in the place of the first. */
    open(index, kind, target) {
        const item = this.node(index);
        const pair = item.items.find(({ key }) => KINDS.includes(String(key?.value ?? key)));
        if (!pair) {
            this.write(item, kind, this.target(kind, target), index);

            return;
        }
        pair.key = this.scalar(kind);
        pair.value = this.target(kind, target);
    }

    /** One more role or permission that sees the block or, with an index, an item. */
    show(name, index = null) {
        const node = this.node(index);
        const list = node.get('visible_to', true);
        if (isSeq(list)) {
            list.items.push(this.scalar(name));

            return;
        }
        const made = this.document.createNode([], { flow: true });
        made.items.push(this.scalar(name));
        this.write(node, 'visible_to', made, index);
    }

    unshow(name, index = null) {
        const node = this.node(index);
        const list = node.get('visible_to', true);
        list.items = list.items.filter((item) => item.value !== name);
        if (0 === list.items.length) {
            this.write(node, 'visible_to', undefined, index);
        }
    }

    // The parts.

    node(index) {
        const { contents } = this.document;

        return null === index ? contents : contents.get('items', true).items[index];
    }

    /** An address is quoted: it may hold what means something else in YAML. */
    target(kind, value) {
        const node = this.scalar(value);
        if ('url' === kind) {
            node.type = Scalar.QUOTE_SINGLE;
        }

        return node;
    }

    /** As put(), a new key before those that come after it in the reference. */
    write(map, key, value, index) {
        const keys = null === index ? BLOCK_KEYS : ITEM_KEYS;
        const there = this.pair(map, key);
        this.put(map, key, value);
        if (undefined === value || there) {
            return;
        }
        const pair = map.items.pop();
        const before = map.items.findIndex((one) => keys.indexOf(String(one.key?.value ?? one.key)) > keys.indexOf(key));
        map.items.splice(before < 0 ? map.items.length : before, 0, pair);
    }
}

function isNames(node) {
    return undefined === node || (isSeq(node) && node.items.every((item) => isScalar(item) && 'string' === typeof item.value));
}
