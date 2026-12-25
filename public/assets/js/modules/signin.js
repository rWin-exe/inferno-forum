/**
 * Sign-in providers. The buttons are links (the browser follows them to the
 * provider; forms may only send data to this site), so the "Stay signed in"
 * choice travels in the link. After a member confirmed their password to
 * connect a provider, the page that follows continues to the provider on
 * its own; its link stays for browsers without JavaScript.
 */
import { $, $$, on } from './dom.js';

/** @param {boolean} checked */
function rememberInLinks(checked) {
  for (const link of $$('a[data-provider-link]')) {
    const url = new URL(link.href, document.baseURI);
    url.searchParams.set('remember', checked ? '1' : '0');
    link.href = url.toString();
  }
}

export function initSignIn() {
  const remember = $('input[name="remember"]');
  if (remember && $('a[data-provider-link]')) {
    rememberInLinks(remember.checked);
    on('change', 'input[name="remember"]', (event, input) => rememberInLinks(input.checked));
  }
  const next = $('a[data-auto-continue]');
  if (next) window.location.assign(next.href);
}
