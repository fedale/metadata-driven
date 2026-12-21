import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/*
 * The save buttons in the head of a workflow's page (admin/workflow_edit.html.twig): they stand
 * outside the visual editor's live component, where live#action cannot reach, so a click calls
 * the action on the component, the editor target.
 */
export default class extends Controller {
    static targets = ['editor'];

    async run({ params: { name } }) {
        if (!this.hasEditorTarget) {
            return;
        }
        const component = await getComponent(this.editorTarget);
        component.action(name);
    }
}
