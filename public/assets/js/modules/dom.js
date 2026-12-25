/**
 * DOM and network helpers shared by all modules.
 *
 * The page is served with `require-trusted-types-for 'script'`: HTML strings
 * can only reach the DOM through the single "inferno" policy below, which is
 * used exclusively for markup rendered (and escaped) by our own server. The
 * only script URL it accepts is the board's own service worker.
 */
/** @type {PageSettings} */
const config = (() => {
  try {
    return JSON.parse(document.getElementById('inferno-config')?.textContent || '{}');
  } catch {
    return {};
  }
})();

const policy = window.trustedTypes?.createPolicy('inferno', {
  createHTML: (markup) => markup,
  createScriptURL: (url) => {
    if (url !== config.routes?.serviceWorker) throw new TypeError(`Script URL not allowed: ${url}`);
    return url;
  },
}) ?? null;

/** The service worker's URL in the form the browser accepts under Trusted Types. */
export function serviceWorkerUrl() {
  const url = config.routes?.serviceWorker;
  return url && policy ? policy.createScriptURL(url) : url;
}

export const settings = config;
/**
 * @template {string} S
 * @param {S} selector
 * @param {ParentNode} [root]
 */
export const $ = (selector, root = document) => root.querySelector(selector);
/**
 * @template {string} S
 * @param {S} selector
 * @param {ParentNode} [root]
 */
export const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

/**
 * For what the page's templates always have; says what is missing where they do not.
 * @template {string} S
 * @param {S} selector
 * @param {ParentNode} [root]
 */
export function need(selector, root = document) {
  const element = $(selector, root);
  if (!element) throw new Error(`Nothing on this page matches ${selector}`);
  return element;
}

/** The element an event happened on, if it was one. @param {Event} event */
export const targetOf = (event) => (event.target instanceof Element ? event.target : null);

/** The button a form was sent with, if any. @param {SubmitEvent} event */
export const submitButton = (event) => (event.submitter instanceof HTMLButtonElement ? event.submitter : null);

/**
 * Event delegation: handler(event, matchedElement).
 * @template {keyof DocumentEventMap} T
 * @template {string} S
 * @param {T} type
 * @param {S} selector
 * @param {(event: DocumentEventMap[T], element: ElementOf<S>) => void} handler
 * @param {Node} [root]
 */
export function on(type, selector, handler, root = document) {
  root.addEventListener(type, (event) => {
    const target = targetOf(event)?.closest(selector);
    if (target && root.contains(target)) handler(/** @type {DocumentEventMap[T]} */ (event), target);
  });
}

/** Parses trusted server HTML into a DocumentFragment. @param {string} markup */
export function fragment(markup) {
  const template = document.createElement('template');
  template.innerHTML = policy ? policy.createHTML(markup) : markup;
  return template.content;
}

/**
 * Replaces an element's children with trusted server HTML.
 * @param {Element} element
 * @param {string} markup
 */
export function setHtml(element, markup) {
  element.replaceChildren(fragment(markup));
}

/** A sprite icon (like the server's `@icon`), hidden from assistive technology. @param {string} name */
export function icon(name) {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('class', `icon icon-${name}`);
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');
  const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
  use.setAttribute('href', `${config.icons ?? ''}#${name}`);
  svg.append(use);
  return svg;
}

/** Shows another icon of the sprite. @param {Element} host the element the icon is in @param {string} name */
export function switchIcon(host, name) {
  host.querySelector('use')?.setAttribute('href', `${config.icons ?? ''}#${name}`);
}

/** Shows whether a button that switches something is on. @param {HTMLElement} button @param {boolean} active */
export function press(button, active) {
  button.classList.toggle('is-active', active);
  button.setAttribute('aria-pressed', String(active));
}

const RIGHT_TO_LEFT = /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC]/;
const LEFT_TO_RIGHT = /(?![\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFC])\p{L}/u;

/** A name that runs against the page's language, as a unit of its own within a sentence (like the server's Language::isolate). @param {unknown} value */
function isolate(value) {
  const against = document.documentElement.dir === 'rtl' ? LEFT_TO_RIGHT : RIGHT_TO_LEFT;
  return typeof value === 'string' && against.test(value) && !/^https?:\/\/\S+$/.test(value) ? `\u2068${value}\u2069` : String(value ?? '');
}

/**
 * @param {string} key
 * @param {Record<string, string | number>} [values]
 */
export function phrase(key, values = {}) {
  let text = config.phrases?.[key] ?? key;
  // Minimal ICU plural support: {count, plural, one {...} other {...}}
  text = text.replace(/\{(\w+), plural,((?:[^{}]|\{[^{}]*\})*)\}/g, (_, /** @type {string} */ name, /** @type {string} */ body) => {
    const value = Number(values[name] ?? 0);
    const branches = Object.fromEntries([...body.matchAll(/(=\d+|\w+)\s*\{([^{}]*)\}/g)].map((m) => [m[1], m[2]]));
    const rule = new Intl.PluralRules(config.locale || 'en').select(value);
    const chosen = branches[`=${value}`] ?? branches[rule] ?? branches.other ?? '';
    return chosen.replaceAll('#', new Intl.NumberFormat(config.locale || 'en').format(value));
  });
  return text.replace(/\{(\w+)\}/g, (_, /** @type {string} */ name) => isolate(values[name]));
}

export function csrfToken() {
  return $('meta[name="csrf-token"]')?.content ?? '';
}

/** What the server answers when something fails. @typedef {{ error?: string | null, errors?: Record<string, string> } | null} Failure */

export class HttpError extends Error {
  /**
   * @param {number} status
   * @param {Failure} data
   */
  constructor(status, data) {
    super(data?.error || `HTTP ${status}`);
    this.status = status;
    this.data = data;
  }
}

/**
 * @typedef {object} RequestOptions
 * @property {string} [method]
 * @property {FormData | URLSearchParams | Record<string, unknown> | null} [body] an object is sent as JSON
 * @property {'json' | 'html'} [as]
 * @property {AbortSignal} [signal]
 */

/**
 * fetch() wrapper: sends the CSRF token, asks for JSON (or an HTML fragment)
 * and throws HttpError with the server's message on failure. Whoever asks for
 * JSON says what they expect of it.
 *
 * @overload
 * @param {string | URL} url
 * @param {RequestOptions & { as: 'html' }} options
 * @returns {Promise<string>}
 */
/**
 * @template [T=unknown]
 * @overload
 * @param {string | URL} url
 * @param {RequestOptions} [options]
 * @returns {Promise<T>}
 */
/**
 * @param {string | URL} url
 * @param {RequestOptions} [options]
 * @returns {Promise<any>}
 */
export async function request(url, { method = 'GET', body = null, as = 'json', signal } = {}) {
  /** @type {Record<string, string>} */
  const headers = { 'X-CSRF-Token': csrfToken() };
  if (as === 'json') {
    headers.Accept = 'application/json';
    headers['X-Requested-With'] = 'XMLHttpRequest';
  } else {
    headers.Accept = 'text/html';
    headers['X-Inferno-Fragment'] = '1';
  }
  const asJson = body !== null && !(body instanceof FormData) && !(body instanceof URLSearchParams);
  if (asJson) headers['Content-Type'] = 'application/json';
  const response = await fetch(url, { method, headers, body: asJson ? JSON.stringify(body) : body, credentials: 'same-origin', signal });
  const type = response.headers.get('Content-Type') || '';
  const data = type.includes('application/json') ? await response.json().catch(() => null) : await response.text();
  if (!response.ok) throw new HttpError(response.status, typeof data === 'object' ? data : { error: null });
  return data;
}

/**
 * Shows a short message. Confirmations fade out after a while; errors stay
 * until closed, so there is time to read them. Both can be closed.
 * @param {string | null | undefined} message
 * @param {'success' | 'error'} [type]
 */
export function toast(message, type = 'success') {
  const region = document.querySelector('[data-toast-region]');
  if (!region || !message) return;
  const element = document.createElement('div');
  element.className = `toast${type === 'error' ? ' toast--error' : ''}`;
  element.setAttribute('role', type === 'error' ? 'alert' : 'status');
  const text = document.createElement('span');
  text.textContent = message;
  const close = document.createElement('button');
  close.type = 'button';
  close.className = 'toast__close';
  close.textContent = '\u00d7';
  close.setAttribute('aria-label', phrase('common.close'));
  close.addEventListener('click', () => element.remove());
  element.append(text, close);
  region.append(element);
  if (type !== 'error') dismissLater(element, 6000);
}

/** 'auto' where the visitor asked for less motion, else 'smooth' (for scrollIntoView). */
export const scrollBehavior = () => (window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');

/** @param {Element} element */
export function dismissLater(element, delay = 5000) {
  setTimeout(() => {
    element.classList.add('is-leaving');
    setTimeout(() => element.remove(), 250);
  }, delay);
}

/** What to tell the reader about a failed request. @param {unknown} error */
export function errorMessage(error) {
  if (error instanceof HttpError) {
    const fieldErrors = error.data?.errors ? Object.values(error.data.errors) : [];
    return fieldErrors[0] || error.data?.error || phrase('errors.server_error');
  }
  return phrase('errors.server_error');
}

/**
 * Puts text into a text field as if it were typed, in place of what is
 * selected or of the given part, so that the browser can undo it. Without
 * the focus (quietly) it cannot.
 * @param {HTMLInputElement | HTMLTextAreaElement} input
 * @param {string} text
 */
export function typeText(input, text, start = caret(input), end = input.selectionEnd ?? start, { quietly = false } = {}) {
  if (!quietly) {
    input.focus();
    input.setSelectionRange(start, end);
    if (document.activeElement === input && document.execCommand('insertText', false, text)) return;
  }
  input.setRangeText(text, start, end, 'end');
  input.dispatchEvent(new Event('input', { bubbles: true }));
}

/** Where the text cursor is, or a selection starts. @param {HTMLInputElement | HTMLTextAreaElement} input */
export const caret = (input) => input.selectionStart ?? input.value.length;

/**
 * @template {unknown[]} A
 * @param {(...args: A) => unknown} fn
 * @param {number} wait
 * @returns {(...args: A) => void}
 */
export const debounce = (fn, wait) => {
  let timer = 0;
  return (...args) => {
    clearTimeout(timer);
    timer = setTimeout(() => fn(...args), wait);
  };
};

/**
 * Runs work only while the tab is visible, at the given interval.
 * @param {() => unknown} fn
 * @param {number} intervalMs
 */
export function whileVisible(fn, intervalMs) {
  let timer = 0;
  const start = () => { if (!timer) timer = setInterval(fn, intervalMs); };
  const stop = () => { clearInterval(timer); timer = 0; };
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) stop();
    else { fn(); start(); }
  });
  if (!document.hidden) start();
}
