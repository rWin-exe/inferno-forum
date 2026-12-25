import { $, $$, on, request, submitButton, toast, errorMessage, phrase } from './dom.js';

/**
 * Passkeys through the browser's WebAuthn API: adding one in the account
 * settings and signing in with one. Shown only where the browser supports
 * it; everyone can still sign in with a password.
 */
const base64url = {
  /** @param {ArrayBuffer} buffer */
  encode(buffer) {
    let binary = '';
    for (const byte of new Uint8Array(buffer)) binary += String.fromCharCode(byte);
    return btoa(binary).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
  },
  /** @param {string} text */
  decode(text) {
    const padded = text.replaceAll('-', '+').replaceAll('_', '/') + '==='.slice((text.length + 3) % 4);
    return Uint8Array.from(atob(padded), (c) => c.charCodeAt(0));
  },
};

/**
 * WebAuthn's options as the server sends them, with everything binary as base64url text.
 * @typedef {Omit<PublicKeyCredentialDescriptor, 'id'> & { id: string }} KnownKey
 * @typedef {Omit<PublicKeyCredentialUserEntity, 'id'> & { id: string }} Owner
 * @typedef {Omit<PublicKeyCredentialCreationOptions, 'challenge' | 'user' | 'excludeCredentials'> & { challenge: string, user: Owner, excludeCredentials: KnownKey[] }} CreationOptions
 * @typedef {Omit<PublicKeyCredentialRequestOptions, 'challenge' | 'allowCredentials'> & { challenge: string }} RequestOptions
 */

/** @param {CreationOptions} options @returns {PublicKeyCredentialCreationOptions} */
function creationOptions(options) {
  return {
    ...options,
    challenge: base64url.decode(options.challenge),
    user: { ...options.user, id: base64url.decode(options.user.id) },
    excludeCredentials: options.excludeCredentials.map((c) => ({ ...c, id: base64url.decode(c.id) })),
  };
}

/** @param {RequestOptions} options @returns {PublicKeyCredentialRequestOptions} */
function requestOptions(options) {
  return { ...options, challenge: base64url.decode(options.challenge), allowCredentials: [] };
}

/** @param {Credential | null} credential */
function toJson(credential) {
  // Goes by what it has and not by its class: password managers answer with objects of their own.
  const { id, rawId, type, response } = /** @type {PublicKeyCredential} */ (credential);
  const given = /** @type {AuthenticatorResponse & Partial<AuthenticatorAttestationResponse & AuthenticatorAssertionResponse>} */ (response);
  /** @type {Record<string, string | string[]>} */
  const parts = {};
  for (const field of /** @type {const} */ (['clientDataJSON', 'attestationObject', 'authenticatorData', 'signature', 'userHandle'])) {
    const part = given[field];
    if (part) parts[field] = base64url.encode(part);
  }
  if (typeof given.getTransports === 'function') parts.transports = given.getTransports();
  return { id, rawId: base64url.encode(rawId), type, response: parts };
}

/** @param {unknown} error */
function cancelled(error) {
  return error instanceof DOMException && (error.name === 'NotAllowedError' || error.name === 'AbortError');
}

export function initPasskeys() {
  const supported = typeof window.PublicKeyCredential === 'function' && !!navigator.credentials;
  for (const element of $$('[data-passkey-supported]')) element.hidden = !supported;
  for (const element of $$('[data-passkey-unsupported]')) element.hidden = supported;
  if (!supported) return;

  on('submit', 'form[data-passkey-add]', async (event, form) => {
    event.preventDefault();
    const button = submitButton(event);
    if (button) button.disabled = true;
    try {
      const fields = new FormData(form);
      /** @type {{ publicKey: CreationOptions }} */
      const options = await request(form.dataset.optionsUrl ?? '', { method: 'POST' });
      const credential = await navigator.credentials.create({ publicKey: creationOptions(options.publicKey) });
      /** @type {{ redirect: string }} */
      const result = await request(form.action, { method: 'POST', body: { name: fields.get('name'), credential: toJson(credential) } });
      window.location.assign(result.redirect);
    } catch (error) {
      toast(cancelled(error) ? phrase('passkeys.cancelled') : errorMessage(error), 'error');
      if (button) button.disabled = false;
    }
  });

  on('click', 'button[data-passkey-login]', async (event, button) => {
    button.disabled = true;
    try {
      /** @type {{ publicKey: RequestOptions }} */
      const options = await request(button.dataset.optionsUrl ?? '', { method: 'POST' });
      const credential = await navigator.credentials.get({ publicKey: requestOptions(options.publicKey) });
      const remember = $('input[name="remember"]')?.checked ?? false;
      // On the confirmation page the button names the page to go back to.
      /** @type {{ redirect: string }} */
      const result = await request(button.dataset.url ?? '', { method: 'POST', body: { credential: toJson(credential), remember, return: button.dataset.return ?? '' } });
      window.location.assign(result.redirect);
    } catch (error) {
      toast(cancelled(error) ? phrase('passkeys.cancelled') : errorMessage(error), 'error');
      button.disabled = false;
    }
  });
}
