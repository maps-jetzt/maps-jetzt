import { Controller } from '@hotwired/stimulus';

/**
 * Holt die Aufgabe vom Server, lässt den Browser den Passkey fragen und schickt
 * dessen Antwort zurück.
 */
export default class extends Controller {
    static targets = ['button', 'message', 'name'];
    static values = { optionsUrl: String, resultUrl: String };

    connect() {
        if (!window.PublicKeyCredential?.parseCreationOptionsFromJSON) {
            this.buttonTarget.disabled = true;
            this.messageTarget.textContent = window.isSecureContext
                ? 'Dieser Browser ist zu alt für Passkeys.'
                : 'Passkeys gehen nur über https.';
        }
    }

    login() {
        return this.run({}, async (options) => navigator.credentials.get({
            publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(options),
        }));
    }

    register(event) {
        event.preventDefault();

        // Der Token aus dem Einmal-Link; wer angemeldet ist, braucht keinen.
        return this.run({ token: location.hash.slice(1), name: this.nameTarget.value }, async (options) => navigator.credentials.create({
            publicKey: PublicKeyCredential.parseCreationOptionsFromJSON(options),
        }));
    }

    async run(data, ask) {
        this.buttonTarget.disabled = true;
        this.messageTarget.textContent = '';

        try {
            const credential = await ask(await this.post(this.optionsUrlValue, data));
            const { redirect } = await this.post(this.resultUrlValue, { ...credential.toJSON(), ...data });
            location.assign(redirect);
        } catch (error) {
            this.messageTarget.textContent = this.explain(error);
            this.buttonTarget.disabled = false;
        }
    }

    async post(url, data) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(data),
        });
        const result = await response.json().catch(() => ({}));

        if (!response.ok) {
            throw new Error(typeof result.error === 'string' ? result.error : 'Der Server hat einen Fehler gemeldet.');
        }

        return result;
    }

    explain(error) {
        switch (error.name) {
            case 'NotAllowedError':
                return 'Abgebrochen oder abgelaufen. Bitte noch einmal versuchen.';
            case 'InvalidStateError':
                return 'Auf diesem Gerät ist schon ein Passkey gespeichert.';
            case 'TypeError':
                return 'Der Server ist nicht erreichbar.';
            default:
                return error.message;
        }
    }
}
