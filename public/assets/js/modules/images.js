import { $$, phrase } from './dom.js';

/**
 * Images from other sites, on boards that show them only with consent.
 * Messages keep a link to the image; here it gets a card that names the
 * site that would be contacted, and only a click loads the image from it.
 * A reader may allow a site always; that choice stays in this browser and
 * is never sent to the board.
 */
const STORAGE_KEY = 'inferno.images.always';
const SELECTOR = '.ext-image[data-image]';

/** @returns {Set<string>} */
function remembered() {
  try {
    return new Set(JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]'));
  } catch {
    return new Set();
  }
}

/** @param {string} host */
function remember(host) {
  const set = remembered();
  set.add(host);
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify([...set]));
  } catch {
    // Storage may be unavailable (private mode); the choice then lasts for this page only.
  }
}

/**
 * @template {keyof HTMLElementTagNameMap} T
 * @param {T} tag
 * @param {string} className
 * @param {string} [text]
 */
function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

/** @param {HTMLElement} holder */
function show(holder) {
  const image = document.createElement('img');
  image.src = holder.dataset.image ?? '';
  image.alt = holder.dataset.imageAlt || '';
  if (holder.title) image.title = holder.title;
  image.loading = 'lazy';
  image.decoding = 'async';
  image.referrerPolicy = 'no-referrer';
  holder.replaceChildren(image);
  holder.classList.add('is-loaded');
}

/** @param {HTMLElement} holder */
function decorate(holder) {
  if (holder.dataset.imageReady) return;
  holder.dataset.imageReady = '1';
  // Only images on HTTPS: anything else stays a link.
  if (!/^https:\/\//i.test(holder.dataset.image || '')) return;
  const host = holder.dataset.imageHost || '';
  if (host && remembered().has(host)) {
    show(holder);
    return;
  }
  // Inside a link there is no room for buttons; the reader's "always" choice still applies.
  if (holder.classList.contains('ext-image--linked')) return;

  const card = element('span', 'ext-image__card');
  card.append(element('span', 'ext-image__notice', phrase('embeds.image_notice', { host })));
  const actions = element('span', 'ext-image__actions');
  const button = element('button', 'btn btn--small', phrase('embeds.image_load'));
  button.type = 'button';
  const label = element('label', 'ext-image__remember');
  const checkbox = document.createElement('input');
  checkbox.type = 'checkbox';
  label.append(checkbox, element('span', '', phrase('embeds.image_remember', { host })));
  actions.append(button, label);
  card.append(actions);
  holder.append(card);

  button.addEventListener('click', () => {
    if (checkbox.checked && host) {
      remember(host);
      // Other images of this site on the page follow the choice.
      for (const other of $$(`${SELECTOR}:not(.is-loaded)`)) {
        if (other !== holder && other.dataset.imageHost === host) show(other);
      }
    }
    show(holder);
  });
}

export function initImages() {
  $$(SELECTOR).forEach(decorate);
  // Messages arrive later too: live updates, quick replies, edits and previews.
  new MutationObserver((records) => {
    for (const record of records) {
      for (const node of record.addedNodes) {
        if (!(node instanceof HTMLElement)) continue;
        if (node.matches(SELECTOR)) decorate(node);
        node.querySelectorAll(SELECTOR).forEach(decorate);
      }
    }
  }).observe(document.body, { childList: true, subtree: true });
}
