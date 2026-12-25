/**
 * Votes for suggestions, in a forum's list and at the top of the thread. The
 * forms work without this script; with it, the page stays where it is.
 */
import { $$, errorMessage, need, on, press, request, toast } from './dom.js';

/** @param {HTMLFormElement} form */
async function vote(form) {
  const button = need('button', form);
  if (button.disabled) return;
  const support = need('input[name="support"]', form);
  button.disabled = true;
  try {
    /** @type {{ voted: boolean, count_text: string, unit: string, left_text: string }} */
    const result = await request(form.action, { method: 'POST', body: new FormData(form) });
    press(button, result.voted);
    button.title = (result.voted ? button.dataset.labelOn : button.dataset.labelOff) ?? '';
    support.value = result.voted ? '0' : '1';
    need('[data-vote-count]', form).textContent = result.count_text;
    need('[data-vote-unit]', form).textContent = result.unit;
    for (const line of $$('[data-votes-left]')) line.textContent = result.left_text;
  } catch (error) {
    toast(errorMessage(error), 'error');
  } finally {
    button.disabled = false;
  }
}

export function initVotes() {
  on('submit', 'form[data-vote-form]', (event, form) => {
    event.preventDefault();
    vote(form);
  });
}
