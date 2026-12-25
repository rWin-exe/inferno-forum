import { $, $$, HttpError, request, serviceWorkerUrl, toast } from './dom.js';

/**
 * The installable app: registers the service worker (offline page, cached
 * assets, push notifications) and runs the push switch on the account page.
 * Without JavaScript or service workers the board simply works as a website.
 */
export function initPwa() {
  const worker = serviceWorkerUrl();
  if ('serviceWorker' in navigator && worker) {
    navigator.serviceWorker.register(worker).catch(() => { /* e.g. not served over HTTPS */ });
  }
  for (const root of $$('[data-push]')) {
    const button = $('button[data-push-toggle]', root);
    const status = $('[data-push-status]', root);
    if (button && status) new PushSwitch(root, button, status);
  }
}

/** Turns push notifications on or off for this browser. */
class PushSwitch {
  /**
   * @param {HTMLElement} root
   * @param {HTMLButtonElement} button
   * @param {HTMLElement} status
   */
  constructor(root, button, status) {
    this.root = root;
    this.button = button;
    this.status = status;
    if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
      this.show('unsupported');
      return;
    }
    this.button.addEventListener('click', () => this.toggle());
    this.refresh();
  }

  /** The active registration, or null if the worker did not start within a few seconds. @returns {Promise<ServiceWorkerRegistration | null>} */
  async registration() {
    const timeout = new Promise((resolve) => { setTimeout(() => resolve(null), 8000); });
    return Promise.race([navigator.serviceWorker.ready, timeout]);
  }

  async refresh() {
    const registration = await this.registration();
    if (!registration) return this.show('unsupported');
    // The push permission itself (Notification.permission can differ, e.g. in headless browsers).
    if (await registration.pushManager.permissionState({ userVisibleOnly: true }) === 'denied') return this.show('denied');
    const subscription = await registration.pushManager.getSubscription();
    return this.show(subscription ? 'on' : 'off');
  }

  /** @param {'on' | 'off' | 'denied' | 'unsupported'} state */
  show(state) {
    this.root.dataset.state = state;
    this.status.textContent = this.root.dataset[`text${state[0].toUpperCase()}${state.slice(1)}`] ?? '';
    this.button.hidden = state === 'unsupported' || state === 'denied';
    this.button.textContent = state === 'on' ? this.root.dataset.labelOff ?? '' : this.root.dataset.labelOn ?? '';
  }

  async toggle() {
    this.button.disabled = true;
    try {
      const registration = await this.registration();
      if (!registration) throw new Error('No service worker');
      const current = await registration.pushManager.getSubscription();
      if (current) {
        await request(this.root.dataset.remove ?? '', { method: 'POST', body: { endpoint: current.endpoint } });
        await current.unsubscribe();
      } else {
        const permission = await registration.pushManager.permissionState({ userVisibleOnly: true });
        if (permission === 'prompt' && await Notification.requestPermission() !== 'granted') return;
        const subscription = await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: decode(this.root.dataset.key ?? '') });
        await request(this.root.dataset.subscribe ?? '', { method: 'POST', body: { subscription: subscription.toJSON() } });
      }
      // The device list below is the server's; show the current one.
      location.reload();
    } catch (error) {
      // The board's own refusals are worded for members; browser errors are not.
      console.warn('Inferno: push', error);
      toast(error instanceof HttpError && error.data?.error ? error.data.error : this.root.dataset.textError, 'error');
    } finally {
      this.button.disabled = false;
      this.refresh();
    }
  }
}

/** @param {string} base64url */
function decode(base64url) {
  const base64 = base64url.replaceAll('-', '+').replaceAll('_', '/');
  return Uint8Array.from(atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4)), (c) => c.charCodeAt(0));
}
