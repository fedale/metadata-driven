import { Controller } from '@hotwired/stimulus';
import { browserSupportsWebAuthn, startAuthentication, startRegistration } from '@simplewebauthn/browser';
import { generateCsrfHeaders, generateCsrfToken } from './csrf_protection_controller.js';

/*
 * Passkeys: signing in with one (security/login.html.twig) and adding one (account/_passkeys.html.twig).
 * The server sends the options, the browser asks the user, and its answer is posted by a plain
 * form (the "answer" target), so that the server's redirects and messages are the usual ones.
 * What needs a passkey (the "supported" targets) is hidden until the browser is known to have them.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static targets = ['supported', 'answer', 'credential', 'name', 'rememberMe', 'error', 'button'];
    static values = { options: String, cancelled: String, known: String, failed: String };

    connect() {
        if (browserSupportsWebAuthn()) {
            this.supportedTargets.forEach((element) => {
                element.hidden = false;
            });
        }
    }

    async signIn() {
        await this.run(async () => {
            const optionsJSON = await this.fetchOptions();
            const answer = await startAuthentication({ optionsJSON });
            // The switch of the password's form counts for the passkey too.
            this.rememberMeTarget.disabled = !document.querySelector('#remember_me')?.checked;
            this.send(answer);
        });
    }

    async register(event) {
        event.preventDefault();
        const form = event.target;
        await this.run(async () => {
            const optionsJSON = await this.fetchOptions(form);
            const answer = await startRegistration({ optionsJSON });
            this.nameTarget.value = new FormData(form).get('name');
            this.send(answer);
        });
    }

    async run(ceremony) {
        this.showError('');
        this.buttonTargets.forEach((button) => { button.disabled = true; });
        try {
            await ceremony();
        } catch (error) {
            this.showError(this.messageOf(error));
        } finally {
            this.buttonTargets.forEach((button) => { button.disabled = false; });
        }
    }

    async fetchOptions(form = null) {
        const request = { method: 'POST', headers: { Accept: 'application/json' } };
        if (form) {
            generateCsrfToken(form);
            request.body = new FormData(form);
            Object.assign(request.headers, generateCsrfHeaders(form));
        }
        const response = await fetch(this.optionsValue, request);
        const json = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw Object.assign(new Error('Refused.'), { userMessage: json.error });
        }

        return json;
    }

    send(answer) {
        this.credentialTarget.value = JSON.stringify(answer);
        this.answerTarget.requestSubmit();
    }

    messageOf(error) {
        if (error.userMessage) {
            return error.userMessage;
        }
        // Cancelled by the user, or left too long: the browsers don't say which.
        if (error.name === 'NotAllowedError' || error.name === 'AbortError') {
            return this.cancelledValue;
        }

        return error.name === 'InvalidStateError' && this.knownValue ? this.knownValue : this.failedValue;
    }

    showError(message) {
        this.errorTarget.textContent = message;
        this.errorTarget.hidden = message === '';
        this.errorTarget.className = message === '' ? '' : 'md-flash md-flash--error';
    }
}
