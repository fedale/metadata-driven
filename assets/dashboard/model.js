import { Document, isMap, isSeq, parseDocument } from 'yaml';

/*
 * A dashboard's YAML (docs/dashboards.md) as the visual editor changes it: value by value, so that
 * the comments, the order of the keys and what the editor knows nothing about stay as written.
 * A path is a list of keys and positions, from 0: ['tiles', 1, 'width'].
 */
export class DashboardModel {
    constructor(text) {
        this.document = parseDocument(text);
    }

    /** Whether it can be edited by its parts: it parses, and its tiles are a list of tiles. */
    get valid() {
        const { contents, errors } = this.document;
        if (errors.length > 0 || (null !== contents && !isMap(contents))) {
            return false;
        }
        const tiles = contents?.get('tiles', true) ?? null;

        return null === tiles || null === (tiles.value ?? (isSeq(tiles) ? tiles : undefined)) || (isSeq(tiles) && tiles.items.every((tile) => isMap(tile)));
    }

    /** All of it as plain data. */
    get data() {
        return this.document.toJS() ?? {};
    }

    /** Sets a value; undefined, or an empty list, takes the key away. */
    set(path, value) {
        if (undefined === value || (Array.isArray(value) && 0 === value.length)) {
            this.document.deleteIn(path);
        } else {
            this.document.setIn(path, 'object' === typeof value ? this.document.createNode(value, { flow: true }) : value);
        }
    }

    /** Adds to a list, made when there is none; a tile goes on lines of its own. */
    push(path, value, flow = true) {
        const node = this.document.createNode(value, { flow });
        const list = this.document.getIn(path, true);
        if (isSeq(list)) {
            if (0 === list.items.length) {
                list.flow = false;
            }
            list.items.push(node);
        } else {
            const made = this.document.createNode([]);
            made.items.push(node);
            this.document.setIn(path, made);
        }
    }

    /** Takes an item off a list, and the list with its last one. */
    remove(path) {
        this.document.deleteIn(path);
        const list = path.slice(0, -1);
        if ('tiles' !== list.at(-1) && 0 === this.document.getIn(list, true)?.items?.length) {
            this.document.deleteIn(list);
        }
    }

    addTile(tile) {
        this.push(['tiles'], tile, false);
        // One key for each line, its lists and its filters on one.
        const { items } = this.document.getIn(['tiles'], true);
        items.at(-1).items.forEach(({ value }) => {
            if (isSeq(value)) {
                value.flow = true;
            }
        });
    }

    duplicateTile(index, label) {
        const { items } = this.document.getIn(['tiles'], true);
        const copy = items[index].clone();
        copy.set('label', label);
        items.splice(index + 1, 0, copy);
    }

    moveTile(from, to) {
        const { items } = this.document.getIn(['tiles'], true);
        items.splice(to, 0, ...items.splice(from, 1));
    }

    toString() {
        return this.document.toString({ lineWidth: 0 });
    }
}

/** The YAML of a dashboard of one tile, for its preview. */
export function alone(tile) {
    return new Document({ label: '-', tiles: [tile] }).toString({ lineWidth: 0 });
}
