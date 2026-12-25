/**
 * Similar threads while a new thread's title is typed: after a pause the
 * server lists earlier threads with the same words, so a member can read
 * an existing discussion instead of starting it again. The list can be
 * hidden for the rest of the visit to the form.
 */
import { $, on, request, setHtml } from './dom.js';

const PAUSE = 500;
/** Shorter titles say too little; the server agrees. */
const MIN_LENGTH = 8;

export function initSimilar() {
  const slot = $('[data-similar]');
  const input = slot?.closest('form')?.querySelector('input[name="title"]');
  if (!slot || !input) return;
  const status = $('[data-similar-status]');
  let timer = 0;
  /** @type {AbortController | null} */
  let pending = null;
  let last = '';
  let hidden = false;

  /** @param {string} markup */
  const show = (markup) => {
    setHtml(slot, markup);
    const box = slot.firstElementChild;
    slot.hidden = !box;
    const found = box?.getAttribute('data-similar-found') ?? '';
    if (status && status.textContent !== found) status.textContent = found;
  };

  const look = () => {
    const title = input.value.trim().replace(/\s+/g, ' ');
    if (hidden || title === last) return;
    last = title;
    pending?.abort();
    if (title.length < MIN_LENGTH) {
      show('');
      return;
    }
    const url = new URL(slot.dataset.similarUrl ?? '', window.location.href);
    url.searchParams.set('title', title);
    pending = new AbortController();
    request(url, { as: 'html', signal: pending.signal })
      .then((markup) => { if (!hidden && last === title) show(markup); })
      // Suggestions are a help, not a requirement: a busy or failed lookup leaves the form as it is.
      .catch(() => {});
  };

  input.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(look, PAUSE);
  });

  on('click', '[data-similar-hide]', () => {
    hidden = true;
    clearTimeout(timer);
    pending?.abort();
    show('');
    input.focus();
  }, slot);

  // A title kept from a draft or a failed submission is looked up straight away.
  if (input.value.trim() !== '') look();
}
