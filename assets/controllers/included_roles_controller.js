import { Controller } from '@hotwired/stimulus';

/*
 * The roles a role includes (admin/_role_includes.html.twig), on the role's form: as they are
 * ticked, marks what they give on the permissions below (admin/_role_permissions.html.twig),
 * as the server does when the page opens. The role's own checkboxes are never touched.
 *
 * Each role carries what it gives: { permission: whether with conditions only }.
 */
export default class extends Controller {
    static targets = ['role', 'mark'];
    static values = { plain: String, conditional: String };

    connect() {
        this.onChange = (event) => {
            if (event.target.closest('[data-included-roles-target="role"]')) {
                this.mark();
            }
        };
        // The reset event comes before the checkboxes go back.
        this.onReset = () => setTimeout(() => this.mark());
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('reset', this.onReset);
        // A page back from the browser's history may hold other ticks than the server's.
        this.mark();
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('reset', this.onReset);
    }

    mark() {
        const included = this.roleTargets
            .filter((role) => role.querySelector('input').checked)
            .map((role) => ({ name: role.dataset.role, gives: JSON.parse(role.dataset.gives) }));
        for (const element of this.markTargets) {
            const permission = element.dataset.permission;
            const from = included.filter((role) => permission in role.gives);
            // The widest wins: conditions only when every role giving it has some.
            const conditional = from.length > 0 && from.every((role) => role.gives[permission]);
            const text = from.length
                ? (conditional ? this.conditionalValue : this.plainValue).replace('%roles%', from.map((role) => role.name).join(', '))
                : '';
            element.classList.toggle('md-perm-matrix__cell--inherited', from.length > 0 && element.matches('td'));
            element.classList.toggle('md-perm-matrix__cell--inherited-custom', conditional && element.matches('td'));
            element.querySelector('[data-inherited-text]').textContent = text;
            const toggle = element.querySelector('[data-tip]');
            if (toggle) {
                toggle.title = text ? `${toggle.dataset.tip} — ${text}` : toggle.dataset.tip;
            }
        }
    }
}
