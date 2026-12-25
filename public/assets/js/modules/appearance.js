import { $, need, request } from './dom.js';

/**
 * Live preview on the Appearance page: as the accent, background tone or
 * corners change, the board computes the theme and its contrast (the same
 * code that saves it), and the previews take the tokens over as custom
 * properties. Setting properties through the CSSOM is allowed by the
 * Content Security Policy. The colour field works without this script; with
 * it, a colour picker sits next to it and both follow each other.
 */
export function initAppearance() {
  const form = $('form[data-theme-form]');
  if (!form) return;
  const text = need('input[data-colour-text]', form);
  const picker = need('input[data-colour-picker]', form);
  const swatch = need('[data-custom-swatch]', form);
  const report = need('[data-contrast-report]', form);
  const notes = need('[data-accent-notes]', form);
  const custom = need('input[name="accent"][value="custom"]', form);
  const previews = form.querySelectorAll('[data-appearance-preview]');
  const numbers = new Intl.NumberFormat(document.documentElement.lang || undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  /** @param {'accent' | 'tone' | 'corners'} name */
  const checked = (name) => form.querySelector(`input[name="${name}"]:checked`)?.value ?? '';
  const address = form.dataset.preview ?? '';
  let timer = 0;
  let latest = 0;

  async function load() {
    const ticket = ++latest;
    const url = new URL(address, location.origin);
    url.searchParams.set('accent', checked('accent'));
    url.searchParams.set('accent_colour', text.value);
    url.searchParams.set('tone', checked('tone'));
    url.searchParams.set('corners', checked('corners'));
    try {
      /** @type {{ tokens: Record<string, string>, checks: { label: string, ratio: number }[], notes: string[] }} */
      const data = await request(url);
      if (ticket !== latest) return;
      for (const preview of previews) {
        for (const [name, value] of Object.entries(data.tokens)) preview.style.setProperty(name, value);
      }
      report.replaceChildren(...data.checks.map((check) => {
        const item = document.createElement('li');
        const label = document.createElement('span');
        label.textContent = check.label;
        const ratio = document.createElement('strong');
        ratio.textContent = `${numbers.format(check.ratio)} : 1`;
        item.append(label, ratio);
        return item;
      }));
      notes.replaceChildren(...data.notes.map((note) => {
        const item = document.createElement('li');
        item.textContent = note;
        return item;
      }));
    } catch { /* the preview simply stays as it was */ }
  }

  /** @param {string} value */
  const hex = (value) => {
    const match = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(value.trim());
    if (!match) return null;
    const digits = match[1].length === 3 ? [...match[1]].map((digit) => digit + digit).join('') : match[1];
    return `#${digits.toLowerCase()}`;
  };

  function changed() {
    clearTimeout(timer);
    timer = setTimeout(load, 120);
  }

  function showCustom() {
    const colour = hex(text.value);
    if (colour) swatch.style.setProperty('background', colour);
  }

  picker.hidden = false;
  showCustom();
  picker.addEventListener('input', () => {
    text.value = picker.value;
    custom.checked = true;
    showCustom();
    changed();
  });
  text.addEventListener('input', () => {
    const colour = hex(text.value);
    if (!colour) return;
    picker.value = colour;
    custom.checked = true;
    showCustom();
    changed();
  });
  form.querySelectorAll('input[name="accent"], input[name="tone"], input[name="corners"]').forEach((radio) => radio.addEventListener('change', changed));
  // Show the colours of the current choice even if the board's own differ (e.g. after going back).
  load();
}
