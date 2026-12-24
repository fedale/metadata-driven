import { Controller } from '@hotwired/stimulus';

/*
 * The filters of a dashboard (templates/dashboard/show.html.twig): a choice is applied as it is
 * made, by submitting the form, which loads the frame of the tiles again and writes the choices in
 * the address. The button is there for a page without JavaScript.
 */
export default class extends Controller {
    static targets = ['apply'];

    connect() {
        this.applyTarget.hidden = true;
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    change(event) {
        clearTimeout(this.timer);
        const input = event.target;
        // A custom period without its days would filter nothing yet.
        if ('custom' === input.value && !this.days(input.name).some((day) => day.value)) {
            return;
        }
        // A day typed by hand changes at each digit of its year.
        this.timer = setTimeout(() => this.element.requestSubmit(), 'date' === input.type ? 700 : 0);
    }

    /*
     * An address with the choices alone: without the empty ones, unless empty means something (a
     * filter with a default), nor the days of a period that is not a custom one.
     */
    clean({ formData }) {
        for (const [name, value] of [...formData]) {
            const input = this.element.elements[name];
            if ('' === value && !(input instanceof Element && 'true' === input.dataset.hasDefault)) {
                formData.delete(name);
            }
        }
        for (const period of this.element.querySelectorAll('.md-dashboard-filters__period select')) {
            if ('custom' !== period.value) {
                this.days(period.name).forEach((day) => formData.delete(day.name));
            }
        }
    }

    days(name) {
        return [`${name}_from`, `${name}_to`].map((day) => this.element.elements[day]).filter((input) => input instanceof Element);
    }
}
