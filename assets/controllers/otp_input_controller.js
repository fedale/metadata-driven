import { Controller } from '@hotwired/stimulus';

/*
 * A one-time code as six boxes, xxx-xxx, one digit each: typing moves to the next box, Backspace to
 * the one before, pasting fills them all. The real field stays in the form, hidden, and holds the
 * digits joined; without JavaScript it is the field itself. "Use a backup code" (the switch target)
 * brings the plain field back, for a code of letters.
 */
const LENGTH = 6;

export default class extends Controller {
    static targets = ['field', 'switch'];

    connect() {
        this.boxes = [];
        this.group = document.createElement('div');
        this.group.className = 'md-otp';
        this.group.setAttribute('role', 'group');
        this.group.setAttribute('aria-label', this.fieldTarget.labels?.[0]?.textContent?.trim() ?? '');
        for (let i = 0; i < LENGTH; i++) {
            if (i === LENGTH / 2) {
                const dash = document.createElement('span');
                dash.className = 'md-otp__dash';
                dash.textContent = '-';
                dash.setAttribute('aria-hidden', 'true');
                this.group.append(dash);
            }
            const box = document.createElement('input');
            box.type = 'text';
            box.inputMode = 'numeric';
            box.autocomplete = i === 0 ? 'one-time-code' : 'off';
            box.maxLength = 1;
            box.className = 'gv-form-control md-otp__box';
            box.placeholder = 'x';
            box.setAttribute('aria-label', `${i + 1}/${LENGTH}`);
            box.addEventListener('input', () => this.typed(i));
            box.addEventListener('keydown', (event) => this.key(event, i));
            box.addEventListener('paste', (event) => this.paste(event, i));
            this.boxes.push(box);
            this.group.append(box);
        }
        this.fieldTarget.hidden = true;
        this.fieldTarget.required = false;
        this.fieldTarget.after(this.group);
        if (this.fieldTarget.autofocus) {
            this.boxes[0].focus();
        }
    }

    disconnect() {
        this.group?.remove();
        this.fieldTarget.hidden = false;
    }

    /* A backup code: letters and a dash, in the plain field. */
    useText() {
        this.group.remove();
        this.fieldTarget.hidden = false;
        this.fieldTarget.required = true;
        this.fieldTarget.value = '';
        this.fieldTarget.inputMode = 'text';
        this.fieldTarget.focus();
        if (this.hasSwitchTarget) {
            this.switchTarget.hidden = true;
        }
    }

    typed(index) {
        const box = this.boxes[index];
        const digits = box.value.replace(/\D/g, '');
        if (digits.length > 1) {
            this.fill(digits, index);
            return;
        }
        box.value = digits;
        this.sync();
        if (digits !== '' && index < LENGTH - 1) {
            this.boxes[index + 1].focus();
        }
        this.submitWhenComplete();
    }

    key(event, index) {
        if (event.key === 'Backspace' && this.boxes[index].value === '' && index > 0) {
            this.boxes[index - 1].focus();
            this.boxes[index - 1].value = '';
            this.sync();
            event.preventDefault();
        } else if (event.key === 'ArrowLeft' && index > 0) {
            this.boxes[index - 1].focus();
        } else if (event.key === 'ArrowRight' && index < LENGTH - 1) {
            this.boxes[index + 1].focus();
        }
    }

    paste(event, index) {
        const digits = (event.clipboardData?.getData('text') ?? '').replace(/\D/g, '');
        if (digits === '') {
            return;
        }
        event.preventDefault();
        this.fill(digits, index);
    }

    fill(digits, from) {
        [...digits].slice(0, LENGTH - from).forEach((digit, offset) => {
            this.boxes[from + offset].value = digit;
        });
        this.sync();
        this.boxes[Math.min(from + digits.length, LENGTH - 1)].focus();
        this.submitWhenComplete();
    }

    sync() {
        this.fieldTarget.value = this.boxes.map((box) => box.value).join('');
    }

    submitWhenComplete() {
        if (this.fieldTarget.value.length === LENGTH) {
            this.fieldTarget.form?.requestSubmit();
        }
    }
}
