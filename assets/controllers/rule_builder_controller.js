import { Controller } from '@hotwired/stimulus';

/*
 * The visual rule editor of RuleType (templates/form/rule.html.twig): it reads the rule's JSON
 * from the textarea, hides the textarea, and draws the rule as all / any groups of conditions
 * (field or variable, operator, value). Every change writes the JSON back into the textarea, which
 * is what the form posts, and asks the server for the rule in words and for what is wrong with it
 * (RuleDescribeController), shown under the editor and on the rows at fault.
 *
 * The JSON shape is RuleJson's: {"all"|"any": [...]} for a group, {"field"|"var", "op", "value"}
 * for a condition, {"var": "NAME"} for a variable as the value. A textarea whose JSON can't be read
 * stays visible: the person fixes it by hand, and the server says what is wrong on submit.
 */
export default class extends Controller {
    static targets = ['fallback', 'editor', 'description'];
    static values = { config: Object, describeUrl: String, problems: Array };

    connect() {
        this.config = this.configValue;
        this.texts = this.config.texts;
        this.fields = new Map(this.config.fields.map((field) => [field.name, field]));
        this.variables = new Map(this.config.variables.map((variable) => [variable.name, variable]));
        this.source = this.fallbackTarget.querySelector('textarea');
        this.timer = null;
        this.request = null;

        let rule;
        try {
            rule = this.parse(this.source.value);
        } catch (error) {
            // Not the shape the editor draws: the textarea stays, with the reason under it.
            this.showDescription(this.texts.invalid_json);
            return;
        }
        this.root = rule === null ? { connector: 'all', rules: [] } : (rule.rules ? rule : { connector: 'all', rules: [rule] });

        this.fallbackTarget.hidden = true;
        this.editorTarget.hidden = false;
        this.render();
        this.markProblems(this.problemsValue);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.editorTarget.replaceChildren();
        this.editorTarget.hidden = true;
        this.fallbackTarget.hidden = false;
    }

    // ---- The model: groups {connector, rules} and conditions {subject: {variable, name}, op, value}

    parse(json) {
        if (json.trim() === '') {
            return null;
        }

        return this.node(JSON.parse(json));
    }

    node(data) {
        if (data === null || typeof data !== 'object' || Array.isArray(data)) {
            throw new Error('A rule is an object.');
        }
        for (const connector of ['all', 'any']) {
            if (connector in data) {
                if (!Array.isArray(data[connector])) {
                    throw new Error('A group holds a list.');
                }

                return { connector, rules: data[connector].map((nested) => this.node(nested)) };
            }
        }
        const variable = typeof data.var === 'string';
        if (variable === (typeof data.field === 'string') || typeof data.op !== 'string') {
            throw new Error('A condition names a field or a variable, and an operator.');
        }
        const condition = { subject: { variable, name: variable ? data.var : data.field }, op: data.op };
        if ('value' in data) {
            condition.value = data.value;
        }

        return condition;
    }

    encode(node) {
        if (node.rules) {
            return { [node.connector]: node.rules.map((nested) => this.encode(nested)) };
        }
        const data = { [node.subject.variable ? 'var' : 'field']: node.subject.name, op: node.op };
        if (!this.isUnary(node.op)) {
            data.value = node.value ?? null;
        }

        return data;
    }

    // ---- Types and operators, as ValueType and the validator have them

    typeOf(reference) {
        return (reference.variable ? this.variables : this.fields).get(reference.name)?.type ?? null;
    }

    operatorsOf(type) {
        return type === null ? [] : this.config.types[type];
    }

    isUnary(op) {
        return op === 'empty' || op === 'not_empty';
    }

    accepts(type, other) {
        const textual = ['text', 'choice', 'id'];

        return type === other || (textual.includes(type) && textual.includes(other));
    }

    // The variables that may be the value of a condition (RuleValidator::variableValue()).
    compatibleVariables(type, op) {
        return this.config.variables.filter((variable) => {
            if (op === 'between') {
                return false;
            }
            if (op === 'in') {
                return variable.type === 'list' || this.accepts(type, variable.type);
            }

            return type === 'list' ? this.accepts('text', variable.type) : this.accepts(type, variable.type);
        });
    }

    defaultValue(type, op) {
        if (this.isUnary(op)) {
            return undefined;
        }
        if (op === 'in') {
            return [];
        }
        if (op === 'between') {
            return ['', ''];
        }
        if (type === 'boolean') {
            return true;
        }

        return '';
    }

    shapeOf(op) {
        return this.isUnary(op) ? 'none' : (op === 'in' || op === 'between' ? op : 'single');
    }

    newCondition() {
        const first = this.config.fields[0] ?? this.config.variables[0];
        const subject = { variable: !this.config.fields.length, name: first?.name ?? '' };
        const op = this.operatorsOf(this.typeOf(subject))[0] ?? 'eq';

        return { subject, op, value: this.defaultValue(this.typeOf(subject), op) };
    }

    // ---- Drawing

    render() {
        const focused = this.editorTarget.contains(document.activeElement) ? document.activeElement.dataset.focus : null;
        this.editorTarget.replaceChildren(this.group(this.root, [], 0));
        if (focused) {
            this.editorTarget.querySelector(`[data-focus="${CSS.escape(focused)}"]`)?.focus();
        }
    }

    group(group, path, depth) {
        const key = path.join('.');
        const fieldset = this.element_('fieldset', { class: `md-rule-group${depth % 2 ? ' md-rule-group--alt' : ''}` });
        fieldset.dataset.rulePath = key;

        const legend = this.element_('legend', { class: 'md-rule-group__head' });
        const connector = this.select(
            [['all', this.texts.all], ['any', this.texts.any]],
            group.connector,
            { label: this.texts.connector, focus: `${key}|connector` },
            (value) => this.change(() => { group.connector = value; }, true),
        );
        legend.append(connector);
        if (depth > 0) {
            legend.append(this.button('✕', this.texts.remove_group, `${key}|remove`, () => this.remove(path), 'md-rule-remove'));
        }
        fieldset.append(legend);

        if (group.rules.length === 0) {
            fieldset.append(this.element_('p', { class: 'md-rule-empty' }, depth === 0 ? this.texts.empty : this.texts.empty_group));
        } else {
            const list = this.element_('ol', { class: 'md-rule-group__items' });
            group.rules.forEach((nested, index) => {
                const item = this.element_('li', { class: 'md-rule-item' });
                if (index > 0) {
                    item.append(this.button(
                        group.connector === 'all' ? this.texts.and : this.texts.or,
                        this.texts.switch,
                        `${key}|joiner|${index}`,
                        () => this.change(() => { group.connector = group.connector === 'all' ? 'any' : 'all'; }, true),
                        'md-rule-joiner',
                    ));
                }
                const nestedPath = [...path, index];
                item.append(nested.rules ? this.group(nested, nestedPath, depth + 1) : this.condition(nested, nestedPath));
                list.append(item);
            });
            fieldset.append(list);
        }

        const actions = this.element_('div', { class: 'md-rule-group__add' });
        actions.append(this.button(this.texts.add_condition, null, `${key}|add-condition`, () => this.change(() => { group.rules.push(this.newCondition()); }, true), 'gv-btn gv-btn-sm'));
        const addGroup = this.button(this.texts.add_group, null, `${key}|add-group`, () => this.change(() => { group.rules.push({ connector: 'all', rules: [this.newCondition()] }); }, true), 'gv-btn gv-btn-sm');
        // RuleValidatorInterface::MAX_DEPTH: the root is depth 0, a group at maxDepth is refused.
        addGroup.disabled = depth + 1 >= this.config.maxDepth;
        actions.append(addGroup);
        fieldset.append(actions);

        return fieldset;
    }

    condition(condition, path) {
        const key = path.join('.');
        const row = this.element_('div', { class: 'md-rule-condition' });
        row.dataset.rulePath = key;
        const type = this.typeOf(condition.subject);

        // The subject: a field, or a variable; one the schema doesn't know stays, marked.
        const subjects = this.element_('select', { class: 'gv-form-control md-rule-subject', 'aria-label': this.texts.subject });
        subjects.dataset.focus = `${key}|subject`;
        const current = `${condition.subject.variable ? 'var' : 'field'}:${condition.subject.name}`;
        if (type === null) {
            subjects.append(new Option(`${this.texts.unknown}: ${condition.subject.name}`, current, true, true));
        }
        for (const [label, entries, prefix] of [[this.texts.fields, this.config.fields, 'field'], [this.texts.variables, this.config.variables, 'var']]) {
            if (!entries.length) {
                continue;
            }
            const optgroup = this.element_('optgroup', { label });
            for (const entry of entries) {
                const value = `${prefix}:${entry.name}`;
                optgroup.append(new Option(entry.title ?? entry.label, value, false, value === current));
            }
            subjects.append(optgroup);
        }
        subjects.addEventListener('change', () => this.change(() => {
            const [prefix, ...name] = subjects.value.split(':');
            condition.subject = { variable: prefix === 'var', name: name.join(':') };
            const newType = this.typeOf(condition.subject);
            // Another type starts over from its first operator ("is"): "is one of" a status
            // makes little sense kept for a date.
            if (newType !== type || !this.operatorsOf(newType).includes(condition.op)) {
                condition.op = this.operatorsOf(newType)[0];
            }
            condition.value = this.defaultValue(newType, condition.op);
        }, true));
        row.append(subjects);

        const operators = this.operatorsOf(type);
        const ops = operators.includes(condition.op) ? operators : [condition.op, ...operators];
        row.append(this.select(
            ops.map((op) => [op, this.config.operators[op] ?? op]),
            condition.op,
            { label: this.texts.operator, focus: `${key}|op`, class: 'md-rule-operator' },
            (op) => this.change(() => {
                const keep = this.shapeOf(op) === this.shapeOf(condition.op) && !this.isVariable(condition.value);
                condition.op = op;
                if (!keep) {
                    condition.value = this.defaultValue(type, op);
                }
            }, true),
        ));

        if (!this.isUnary(condition.op)) {
            const value = this.element_('span', { class: 'md-rule-value' });
            value.append(...this.valueEditor(condition, type, key));
            row.append(value);

            const variables = this.compatibleVariables(type, condition.op);
            if (this.isVariable(condition.value) || variables.length) {
                const asVariable = this.isVariable(condition.value);
                const toggle = this.button('{x}', asVariable ? this.texts.use_value : this.texts.use_variable, `${key}|toggle`, () => this.change(() => {
                    condition.value = asVariable ? this.defaultValue(type, condition.op) : { var: variables[0].name };
                }, true), 'md-rule-toggle');
                toggle.setAttribute('aria-pressed', asVariable ? 'true' : 'false');
                row.append(toggle);
            }
        }

        row.append(this.button('✕', this.texts.remove_condition, `${key}|remove`, () => this.remove(path), 'md-rule-remove'));
        row.append(this.element_('p', { class: 'md-rule-problem', hidden: '' }));

        return row;
    }

    isVariable(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value) && typeof value.var === 'string';
    }

    valueEditor(condition, type, key) {
        if (this.isVariable(condition.value)) {
            const variables = this.compatibleVariables(type, condition.op);
            const options = variables.map((variable) => [variable.name, variable.title]);
            if (!variables.some((variable) => variable.name === condition.value.var)) {
                options.unshift([condition.value.var, `${this.texts.unknown}: ${condition.value.var}`]);
            }

            return [this.select(options, condition.value.var, { label: this.texts.value, focus: `${key}|value` }, (name) => this.change(() => { condition.value = { var: name }; }))];
        }
        // A list's contains takes one of its items: a text.
        const itemType = type === 'list' ? 'text' : type;
        if (condition.op === 'between') {
            const pair = Array.isArray(condition.value) ? condition.value : ['', ''];
            const set = (index) => (item) => this.change(() => {
                const next = [...pair];
                next[index] = item;
                condition.value = next;
            });

            return [
                this.input(itemType, pair[0] ?? '', `${key}|low`, this.texts.low, set(0)),
                this.element_('span', { class: 'md-rule-and' }, this.texts.and),
                this.input(itemType, pair[1] ?? '', `${key}|high`, this.texts.high, set(1)),
            ];
        }
        if (condition.op === 'in') {
            const items = Array.isArray(condition.value) ? condition.value : [];
            const choices = this.fields.get(condition.subject.name)?.choices ?? [];
            if (itemType === 'choice' && !condition.subject.variable && choices.length) {
                const select = this.element_('select', { class: 'gv-form-control md-rule-choices', multiple: '', 'aria-label': this.texts.value });
                select.dataset.focus = `${key}|value`;
                select.size = Math.min(choices.length, 5);
                for (const choice of choices) {
                    select.append(new Option(choice.label, choice.value, false, items.map(String).includes(choice.value)));
                }
                select.addEventListener('change', () => this.change(() => {
                    condition.value = [...select.selectedOptions].map((option) => option.value);
                }));

                return [select];
            }
            const input = this.element_('input', { type: 'text', class: 'gv-form-control', 'aria-label': this.texts.value, placeholder: this.texts.list_hint, title: this.texts.list_hint });
            input.dataset.focus = `${key}|value`;
            input.value = items.join(', ');
            input.addEventListener('input', () => this.change(() => {
                condition.value = input.value.split(',').map((item) => item.trim()).filter((item) => item !== '').map((item) => this.coerce(itemType, item));
            }));

            return [input];
        }

        return [this.input(itemType, condition.value, `${key}|value`, this.texts.value, (value) => this.change(() => { condition.value = value; }), condition.subject)];
    }

    // One value of a type, as the control that suits it.
    input(type, value, focus, label, onChange, subject = null) {
        if (type === 'boolean') {
            return this.select([['true', this.texts.yes], ['false', this.texts.no]], value === false || value === 'false' ? 'false' : 'true', { label, focus }, (choice) => onChange(choice === 'true'));
        }
        const choices = type === 'choice' && subject && !subject.variable ? (this.fields.get(subject.name)?.choices ?? []) : [];
        if (choices.length) {
            const options = choices.map((choice) => [choice.value, choice.label]);
            if (value !== '' && !choices.some((choice) => choice.value === String(value))) {
                options.unshift([String(value), String(value)]);
            }
            if (value === '') {
                options.unshift(['', '—']);
            }

            return this.select(options, String(value), { label, focus }, onChange);
        }
        const kinds = { number: 'number', date: 'date', datetime: 'datetime-local', time: 'time' };
        const input = this.element_('input', { type: kinds[type] ?? 'text', class: 'gv-form-control', 'aria-label': label });
        if (type === 'number' || type === 'time' || type === 'datetime') {
            input.step = type === 'number' ? 'any' : '1';
        }
        input.dataset.focus = focus;
        // A moment saved with its offset shows without it: the input has none.
        input.value = type === 'datetime' && typeof value === 'string' ? value.slice(0, 19) : (value ?? '');
        input.addEventListener('input', () => onChange(this.coerce(type, input.value)));

        return input;
    }

    coerce(type, text) {
        if (type === 'number' && text.trim() !== '' && !Number.isNaN(Number(text))) {
            return Number(text);
        }

        return text;
    }

    select(options, selected, { label, focus, class: className = '' }, onChange) {
        const select = this.element_('select', { class: `gv-form-control ${className}`.trim(), 'aria-label': label });
        select.dataset.focus = focus;
        for (const [value, text] of options) {
            select.append(new Option(text, value, false, value === selected));
        }
        select.addEventListener('change', () => onChange(select.value));

        return select;
    }

    button(text, label, focus, onClick, className) {
        const button = this.element_('button', { type: 'button', class: className }, text);
        if (label) {
            button.setAttribute('aria-label', label);
            button.title = label;
        }
        button.dataset.focus = focus;
        button.addEventListener('click', onClick);

        return button;
    }

    element_(tag, attributes = {}, text = null) {
        const element = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes)) {
            element.setAttribute(name, value);
        }
        if (text !== null) {
            element.textContent = text;
        }

        return element;
    }

    // ---- Changes

    remove(path) {
        this.change(() => {
            const parent = path.slice(0, -1).reduce((group, index) => group.rules[index], this.root);
            parent.rules.splice(path[path.length - 1], 1);
        }, true);
    }

    // Applies a change to the model, writes the JSON, and asks for the sentence; a change of
    // structure (a row added, a subject or operator changed) redraws, a typed value doesn't, so
    // the input keeps its focus and caret.
    change(apply, redraw = false) {
        apply();
        if (redraw) {
            this.render();
        }
        this.source.value = this.root.rules.length === 0 && this.root.connector === 'all' ? '' : JSON.stringify(this.encode(this.root), null, 2);
        this.source.dispatchEvent(new Event('change', { bubbles: true }));
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.describe(), 300);
    }

    async describe() {
        this.request?.abort();
        this.request = new AbortController();
        let result;
        try {
            const response = await fetch(this.describeUrlValue, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ rule: this.source.value, schema: { fields: this.config.fields, variables: this.config.variables } }),
                signal: this.request.signal,
            });
            if (!response.ok) {
                throw new Error(`The rule's description failed: ${response.status}.`);
            }
            result = await response.json();
        } catch (error) {
            if (error.name === 'AbortError') {
                // A newer change asked again: its answer is the one to show.
                return;
            }
            // The sentence is a help, not the rule: the form still posts, and is checked then.
            console.warn(error);
            this.showDescription(null);
            return;
        }
        this.showDescription(result.description);
        this.markProblems(result.problems);
    }

    showDescription(text) {
        this.descriptionTarget.textContent = text ?? '';
        this.descriptionTarget.hidden = !text;
    }

    markProblems(problems) {
        for (const marked of this.editorTarget.querySelectorAll('.md-rule--invalid')) {
            marked.classList.remove('md-rule--invalid');
        }
        for (const message of this.editorTarget.querySelectorAll('.md-rule-problem')) {
            message.hidden = true;
            message.textContent = '';
        }
        for (const problem of problems) {
            const target = this.editorTarget.querySelector(`[data-rule-path="${CSS.escape(problem.path)}"]`);
            if (!target) {
                continue;
            }
            target.classList.add('md-rule--invalid');
            // A group's problem (too deep) goes after its head; a condition's in its own slot.
            let message = target.querySelector(':scope > .md-rule-problem');
            if (!message) {
                message = this.element_('p', { class: 'md-rule-problem' });
                target.querySelector(':scope > legend').after(message);
            }
            message.textContent = message.textContent ? `${message.textContent} ${problem.message}` : problem.message;
            message.hidden = false;
        }
    }
}
