import { Controller } from '@hotwired/stimulus';

/*
 * A role's permission grid (admin/_role_permissions.html.twig): "all" and "none" beside an
 * object's name allow or deny each of its actions at once. Only the row's checkboxes change, so
 * a permission you don't hold (a greyed cell, no checkbox) stays denied. The links are rendered
 * hidden: without JavaScript the cells still toggle one by one. Nothing is saved until the form is.
 */
export default class extends Controller {
    static targets = ['bulk'];

    connect() {
        for (const bulk of this.bulkTargets) {
            bulk.hidden = false;
        }
    }

    all(event) {
        this.tick(event, true);
    }

    none(event) {
        this.tick(event, false);
    }

    tick(event, checked) {
        const row = event.currentTarget.closest('tr');
        for (const box of row.querySelectorAll('input[type="checkbox"]')) {
            box.checked = checked;
        }
    }
}
