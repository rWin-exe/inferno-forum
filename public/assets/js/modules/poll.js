import { $, $$, on, request, fragment, submitButton, toast, errorMessage } from './dom.js';

/**
 * Polls: votes and poll tools without a page reload, an "add answer"
 * button for the poll form, and the answer limit of multiple-choice polls.
 * Without JavaScript every form posts normally and the page reloads.
 */
export function initPolls() {
  on('submit', 'form[data-poll-form]', async (event, form) => {
    if (event.defaultPrevented) return; // e.g. a declined confirmation
    event.preventDefault();
    const poll = form.closest('[data-poll]');
    const button = submitButton(event);
    if (button) button.disabled = true;
    try {
      /** @type {{ html?: string, message: string }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form, event.submitter) });
      form.closest('[popover]')?.hidePopover();
      if (poll && data.html) {
        poll.replaceWith(fragment(data.html));
        document.querySelector('[data-poll] .poll__question')?.focus({ preventScroll: true });
      }
      toast(data.message);
    } catch (error) {
      toast(errorMessage(error), 'error');
      if (button) button.disabled = false;
    }
  });

  // Multiple-choice polls: once the limit is reached, the other answers are disabled.
  on('change', 'form[data-poll-limit] input[type="checkbox"]', (event, input) => {
    const { form } = input;
    if (!form) return;
    const limit = Number(form.dataset.pollLimit);
    const boxes = $$('input[type="checkbox"]', form);
    const full = boxes.filter((box) => box.checked).length >= limit;
    boxes.forEach((box) => { box.disabled = full && !box.checked; });
  });

  for (const group of $$('[data-poll-options]')) {
    const add = $('[data-poll-add-option]', group);
    if (!add) continue;
    const answers = () => $$('input[name="poll_options[]"], input[name^="poll_existing["]', group);
    add.hidden = answers().length >= 20;
    add.addEventListener('click', () => {
      const last = $$('input[name="poll_options[]"]', group).at(-1);
      if (!last) return;
      const input = /** @type {HTMLInputElement} */ (last.cloneNode());
      input.value = '';
      input.toggleAttribute('aria-invalid', false);
      input.setAttribute('aria-label', `${group.dataset.optionLabel} ${answers().length + 1}`);
      last.after(input);
      input.focus();
      add.hidden = answers().length >= 20;
    });
  }
}
