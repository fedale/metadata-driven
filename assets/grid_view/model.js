import { Scalar, isMap, isScalar, isSeq, parseDocument } from 'yaml';

/*
 * A grid view's YAML (docs/views.md) as the visual editor changes it: value by value, so that the
 * comments, the order of the keys and what the editor knows nothing about stay as written.
 * - A column of nothing but its field is its name, "- title"; with a setting it becomes a map,
 *   "- { field: title, hidden: true }", and a name again once the setting is taken away.
 * - The sort follows its column: renamed with it, taken away with it.
 */
export class GridViewModel {
    constructor(text) {
        this.document = parseDocument(text);
    }

    /** Whether it can be edited by its parts: it parses, and has the shape of a grid view. */
    get valid() {
        const { contents, errors } = this.document;
        if (errors.length > 0 || (null !== contents && !isMap(contents) && !isNull(contents))) {
            return false;
        }
        const columns = this.node('columns');
        const sort = this.node('sort');

        return (isNull(columns) || (isSeq(columns) && columns.items.every((column) => isMap(column) || (isScalar(column) && 'string' === typeof column.value))))
            && (isNull(sort) || isMap(sort));
    }

    /** All of it as plain data, a column always as a map and the sort as a list. */
    get data() {
        const { columns, sort, page_size: pageSize } = this.document.toJS() ?? {};

        return {
            columns: (columns ?? []).map((column) => ('string' === typeof column ? { field: column } : column)),
            sort: Object.entries(sort ?? {}).map(([key, direction]) => ({ key, direction })),
            pageSize,
        };
    }

    addColumn(column) {
        this.map();
        const node = 1 === Object.keys(column).length && column.field ? this.scalar(column.field) : this.flow(column);
        const list = this.node('columns');
        if (isSeq(list)) {
            if (0 === list.items.length) {
                list.flow = false;
            }
            list.items.push(node);
        } else {
            const made = this.document.createNode([]);
            made.items.push(node);
            this.document.set('columns', made);
        }
    }

    removeColumn(index) {
        const [column] = this.node('columns').items.splice(index, 1);
        this.unsort(keyOf(column));
    }

    moveColumn(from, to) {
        const { items } = this.node('columns');
        items.splice(to, 0, ...items.splice(from, 1));
    }

    /** The name of a virtual column. */
    renameColumn(index, name) {
        const column = this.node('columns').items[index];
        const pair = this.pair(this.node('sort'), keyOf(column));
        column.set('name', this.scalar(name));
        if (pair) {
            pair.key = this.scalar(name);
        }
    }

    /**
     * Sets a key of a column, or one inside its options: ['options', 'tones', 'dog']. Undefined takes
     * it away, and the maps left empty with it.
     */
    setColumn(index, path, value) {
        const list = this.node('columns');
        let column = list.items[index];
        if (isScalar(column)) {
            if (undefined === value) {
                return;
            }
            column = this.flow({ field: column.value });
            takeComments(list.items[index], column);
            list.items[index] = column;
        }
        const maps = [column];
        for (const key of path.slice(0, -1)) {
            let inner = this.pair(maps.at(-1), key)?.value;
            if (!isMap(inner)) {
                if (undefined === value) {
                    return;
                }
                inner = this.flow({});
                this.put(maps.at(-1), key, inner);
            }
            maps.push(inner);
        }
        this.put(maps.at(-1), path.at(-1), undefined === value ? undefined : this.scalar(value));
        for (let depth = maps.length - 1; depth > 0 && 0 === maps[depth].items.length; depth -= 1) {
            this.put(maps[depth - 1], path[depth - 1], undefined);
        }
        if (false === value && 'sortable' === path[0]) {
            this.unsort(keyOf(column));
        }
        const [only] = column.items;
        // On a line of its own it may have comments: left as it is.
        if (1 === column.items.length && column.flow && 'field' === String(only.key) && isScalar(only.value) && !only.key.comment && !only.key.commentBefore && !only.value.comment && !only.value.commentBefore) {
            takeComments(column, only.value);
            list.items[index] = only.value;
        }
    }

    addSort(key, direction = 'asc') {
        this.map();
        const sort = this.node('sort');
        if (isMap(sort)) {
            this.put(sort, key, this.scalar(direction));
        } else {
            this.document.set('sort', this.flow({ [key]: direction }));
        }
    }

    /** Another column in the same place of the order. */
    changeSort(from, to) {
        this.pair(this.node('sort'), from).key = this.scalar(to);
    }

    moveSort(from, to) {
        const { items } = this.node('sort');
        items.splice(to, 0, ...items.splice(from, 1));
    }

    /** Takes a column out of the order, and the order with its last one. */
    unsort(key) {
        const sort = this.node('sort');
        if (isMap(sort) && this.pair(sort, key)) {
            this.put(sort, key, undefined);
            if (0 === sort.items.length) {
                this.document.delete('sort');
            }
        }
    }

    setPageSize(size) {
        this.map();
        if (undefined === size) {
            this.document.delete('page_size');
        } else {
            this.document.set('page_size', size);
        }
    }

    toString() {
        return this.document.toString({ lineWidth: 0 });
    }

    node(key) {
        return isMap(this.document.contents) ? this.document.contents.get(key, true) ?? null : null;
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

/** What the sort calls a column: its field, or the name of a virtual one. */
function keyOf(column) {
    return isScalar(column) ? column.value : column.get('field') ?? column.get('name');
}

function isNull(node) {
    return null === node || (isScalar(node) && null === node.value);
}

function takeComments(from, to) {
    for (const key of ['commentBefore', 'comment', 'spaceBefore']) {
        if (from?.[key]) {
            to[key] = from[key];
        }
    }
}
