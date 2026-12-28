import { isMap, isScalar, isSeq } from 'yaml';
import { YamlModel, isNull, takeComments } from '../editor/yaml_model.js';

/*
 * A grid view's YAML (docs/views.md) as the visual editor changes it.
 * - A column of nothing but its field is its name, "- title"; with a setting it becomes a map,
 *   "- { field: title, hidden: true }", and a name again once the setting is taken away.
 * - The sort and the title of the board follow their column: renamed with it, taken away with it.
 */
export class GridViewModel extends YamlModel {
    /** Whether it can be edited by its parts: it parses, and has the shape of a grid view. */
    get valid() {
        const { contents, errors } = this.document;
        if (errors.length > 0 || (null !== contents && !isMap(contents) && !isNull(contents))) {
            return false;
        }
        const columns = this.node('columns');
        const sort = this.node('sort');
        const board = this.node('board');
        const options = this.node('options');

        return (isNull(columns) || (isSeq(columns) && columns.items.every((column) => isMap(column) || (isScalar(column) && 'string' === typeof column.value))))
            && (isNull(sort) || isMap(sort))
            && (isNull(options) || isMap(options))
            && (isNull(board) || (isMap(board) && (isNull(board.get('total', true) ?? null) || isMap(board.get('total', true)))));
    }

    /** All of it as plain data, a column always as a map and the sort as a list. */
    get data() {
        const { columns, sort, page_size: pageSize, board, options } = this.document.toJS() ?? {};

        return {
            columns: (columns ?? []).map((column) => ('string' === typeof column ? { field: column } : column)),
            sort: Object.entries(sort ?? {}).map(([key, direction]) => ({ key, direction })),
            pageSize,
            board: board ?? null,
            options: options ?? {},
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
        if (this.boardTitle === keyOf(column)) {
            this.setBoard(['title'], undefined);
        }
    }

    moveColumn(from, to) {
        const { items } = this.node('columns');
        items.splice(to, 0, ...items.splice(from, 1));
    }

    /** The name of a virtual column. */
    renameColumn(index, name) {
        const column = this.node('columns').items[index];
        const pair = this.pair(this.node('sort'), keyOf(column));
        const titled = this.boardTitle === keyOf(column);
        column.set('name', this.scalar(name));
        if (pair) {
            pair.key = this.scalar(name);
        }
        if (titled) {
            this.setBoard(['title'], name);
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

    /**
     * Sets a setting of this grid alone; a list is written on its line. Undefined takes it away, and
     * the options with the last of them.
     */
    setOption(name, value) {
        this.map();
        let options = this.node('options');
        if (!isMap(options)) {
            if (undefined === value) {
                return;
            }
            options = this.document.createNode({});
            this.document.set('options', options);
        }
        this.put(options, name, undefined === value ? undefined : Array.isArray(value) ? this.document.createNode(value, { flow: true }) : this.scalar(value));
        if (0 === options.items.length) {
            this.document.delete('options');
        }
    }

    /** One language of a text of the grid. Written as a plain text, it is that of the main language. */
    setText(name, locale, value, main) {
        const given = this.pair(this.node('options'), name)?.value;
        if (isMap(given)) {
            this.put(given, locale, undefined === value ? undefined : this.scalar(value));
            if (0 === given.items.length) {
                this.setOption(name, undefined);
            }

            return;
        }
        const texts = { ...(isScalar(given) && null !== given.value ? { [main]: String(given.value) } : {}), [locale]: value };
        const written = Object.fromEntries(Object.entries(texts).filter(([, text]) => undefined !== text));
        if (0 === Object.keys(written).length) {
            this.setOption(name, undefined);

            return;
        }
        this.setOption(name, '');
        this.put(this.node('options'), name, this.flow(written));
    }

    get boardTitle() {
        const board = this.node('board');

        return isMap(board) ? board.get('title') : undefined;
    }

    /**
     * Sets a key of the board, or one of its total: ['total', 'by']. Undefined takes it away: with the
     * number, the whole total; with the lanes, the whole board.
     */
    setBoard(path, value) {
        this.map();
        const [key, inner] = path;
        let board = this.node('board');
        if (undefined === value && ('group_by' === key || !isMap(board))) {
            if ('group_by' === key) {
                this.document.delete('board');
                // No longer there to open with.
                if ('board' === this.data.options.renderer) {
                    this.setOption('renderer', undefined);
                }
            }

            return;
        }
        if (!isMap(board)) {
            board = this.document.createNode({});
            this.document.set('board', board);
        }
        if (undefined === inner) {
            this.put(board, key, undefined === value ? undefined : this.scalar(value));

            return;
        }
        const total = board.get('total', true);
        if (isMap(total) && !('field' === inner && undefined === value)) {
            this.put(total, inner, undefined === value ? undefined : this.scalar(value));
        } else {
            this.put(board, 'total', undefined === value ? undefined : this.flow({ [inner]: value }));
        }
    }

    node(key) {
        return isMap(this.document.contents) ? this.document.contents.get(key, true) ?? null : null;
    }
}

/** What the sort calls a column: its field, or the name of a virtual one. */
function keyOf(column) {
    return isScalar(column) ? column.value : column.get('field') ?? column.get('name');
}
