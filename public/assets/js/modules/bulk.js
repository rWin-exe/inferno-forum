import { $, $$, on } from './dom.js';

/**
 * Inline moderation: the action bar appears while threads or posts are
 * selected, shows how many, and offers "select all on this page".
 * Without JavaScript the bar is always shown and the checkboxes, which
 * belong to its form through their form attribute, are posted with it.
 */
export function initBulk() {
  for (const form of $$('form[data-bulk]')) {
    const items = () => $$(`input[data-bulk-item][form="${form.id}"]`);
    const count = $('output[data-bulk-count]', form);
    const allLabel = $('[data-bulk-all]', form);
    const all = allLabel ? $('input', allLabel) : null;

    const update = () => {
      const boxes = items();
      const selected = boxes.filter((box) => box.checked).length;
      form.hidden = selected === 0;
      if (count) {
        count.hidden = false;
        count.value = String(selected);
      }
      if (all) {
        all.checked = selected > 0 && selected === boxes.length;
        all.indeterminate = selected > 0 && selected < boxes.length;
      }
    };

    form.classList.add('is-enhanced');
    if (allLabel) allLabel.hidden = false;
    all?.addEventListener('change', () => {
      for (const box of items()) box.checked = all.checked;
      update();
    });
    on('change', `input[data-bulk-item][form="${form.id}"]`, update);
    // The browser may restore checked boxes when the page is revisited.
    addEventListener('pageshow', update);
    update();
  }
}
