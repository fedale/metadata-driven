import { Scalar, isMap, isScalar, parseDocument } from 'yaml';

/*
 * A YAML definition as a visual editor changes it: value by value, so that the comments, the order of
 * the keys and what the editor knows nothing about stay as written. A subclass knows what it defines.
 */
export class YamlModel {
    constructor(text) {
        this.document = parseDocument(text);
    }

    toString() {
        return this.document.toString({ lineWidth: 0 });
    }

    /** An empty text has no map to write in. */
    map() {
        if (!isMap(this.document.contents)) {
            this.document.contents = this.document.createNode({});
        }
    }

    flow(value) {
        const node = this.document.createNode({}, { flow: true });
        Object.entries(value).forEach(([key, one]) => this.put(node, key, this.scalar(one)));

        return node;
    }

    /**
     * The server reads the YAML with another library, for which a text such as 2026-01-01 or 1_000 is
     * no text: one starting as a number does is quoted.
     */
    scalar(value) {
        const scalar = new Scalar(value);
        if ('string' === typeof value && /^[-+.\d]/.test(value)) {
            scalar.type = Scalar.QUOTE_SINGLE;
        }

        return scalar;
    }

    /** The pair of a key written as a text or not: 1 and "1" are the same value of a field. */
    pair(map, key) {
        return isMap(map) ? map.items.find((pair) => String(pair.key?.value ?? pair.key) === String(key)) : undefined;
    }

    put(map, key, node) {
        const pair = this.pair(map, key);
        if (undefined === node) {
            map.items = map.items.filter((one) => one !== pair);
        } else if (!pair) {
            map.items.push(this.document.createPair(this.scalar(key), node));
        } else {
            takeComments(pair.value, node);
            pair.value = node;
        }
    }
}

export function isNull(node) {
    return null === node || (isScalar(node) && null === node.value);
}

export function takeComments(from, to) {
    for (const key of ['commentBefore', 'comment', 'spaceBefore']) {
        if (from?.[key]) {
            to[key] = from[key];
        }
    }
}
