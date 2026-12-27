import { $, $$, errorMessage, need, on, phrase, press, request, settings, switchIcon, toast } from './dom.js';
import { scaledDown } from './scale.js';

/**
 * Small, page-agnostic behaviours.
 */
export function initUi() {
  // Where PHP cannot work on after its answer, the browser asks for the background tasks that are due.
  if (settings.routes?.tasks) navigator.sendBeacon(settings.routes.tasks);

  // A message from the page before (sent with this page) is shown again through the live
  // region, so screen readers announce it; without JavaScript it simply stays.
  $$('[data-toast]').forEach((element) => {
    const message = element.textContent.trim();
    const type = element.classList.contains('toast--error') ? 'error' : 'success';
    element.remove();
    setTimeout(() => toast(message, type), 150);
  });

  // Tab bars scroll sideways on narrow screens; the current tab is brought into view.
  $$('.tabs').forEach((tabs) => {
    const current = tabs.querySelector('[aria-current="page"], [aria-selected="true"]');
    if (!current || tabs.scrollWidth <= tabs.clientWidth) return;
    const box = tabs.getBoundingClientRect();
    const tab = current.getBoundingClientRect();
    if (tab.left < box.left || tab.right > box.right) tabs.scrollLeft += tab.left - box.left - (box.width - tab.width) / 2;
  });

  // A table too wide for the screen scrolls sideways in its box; while it does, the box
  // takes keyboard focus so it can be scrolled without a pointer, named after its section
  // (as a group: the section is the landmark).
  const scrollers = $$('.table-scroll');
  if (scrollers.length > 0 && 'ResizeObserver' in window) {
    /** @param {HTMLElement} box */
    const fit = (box) => {
      const scrolls = box.scrollWidth > box.clientWidth + 1;
      if (scrolls && !box.hasAttribute('tabindex')) {
        box.dataset.scrollFocus = '';
        box.tabIndex = 0;
        const label = box.closest('[aria-labelledby]')?.getAttribute('aria-labelledby');
        if (label) {
          box.setAttribute('role', 'group');
          box.setAttribute('aria-labelledby', label);
        }
      } else if (!scrolls && 'scrollFocus' in box.dataset) {
        delete box.dataset.scrollFocus;
        for (const name of ['tabindex', 'role', 'aria-labelledby']) box.removeAttribute(name);
      }
    };
    const observer = new ResizeObserver((entries) => entries.forEach((entry) => fit(/** @type {HTMLElement} */ (entry.target.closest('.table-scroll')))));
    // The table too: "Just now" becoming "1 minute ago" can make it wider, while its box stays as it is.
    scrollers.forEach((box) => [box, ...box.children].forEach((element) => observer.observe(element)));
  }

  // "Publish later": the new-thread button says whether the thread is posted now or scheduled.
  /** @param {HTMLInputElement} input */
  const publishButton = (input) => {
    const button = input.form?.querySelector('[data-publish-button]');
    const label = button?.querySelector('[data-publish-label]');
    if (!button || !label) return;
    const later = input.value !== '';
    label.textContent = (later ? button.dataset.labelLater : button.dataset.labelNow) ?? '';
    switchIcon(button, later ? 'calendar-clock' : 'send');
  };
  for (const type of /** @type {const} */ (['input', 'change'])) on(type, 'input[data-publish-at]', (event, input) => publishButton(input));
  $$('input[data-publish-at]').forEach(publishButton);

  // Board notices disappear at once; the form posts in the background.
  on('submit', 'form[data-notice-dismiss]', async (event, form) => {
    event.preventDefault();
    form.closest('[data-board-notice]')?.remove();
    try {
      await request(form.action, { method: 'POST', body: new FormData(form) });
    } catch { /* it shows again on the next page; nothing is lost */ }
  });

  // Dialogs: <button data-dialog-open="id" data-action="…" data-title="…">
  on('click', '[data-dialog-open]', (event, button) => {
    const dialog = document.getElementById(button.dataset.dialogOpen ?? '');
    if (!(dialog instanceof HTMLDialogElement)) return;
    const form = dialog.querySelector('form[data-dialog-form]');
    if (form && button.dataset.action) form.action = button.dataset.action;
    const title = dialog.querySelector('[data-dialog-title]');
    if (title && button.dataset.title) title.textContent = button.dataset.title;
    // Options that only make sense for what others wrote.
    dialog.querySelectorAll('[data-dialog-others]').forEach((option) => { option.hidden = 'own' in button.dataset; });
    document.querySelectorAll('[popover]:popover-open').forEach((p) => p.hidePopover());
    dialog.showModal();
  });
  on('click', '[data-dialog-close]', (event, button) => button.closest('dialog')?.close());
  // A click on the backdrop closes a dialog, but only one that also started there:
  // a press inside that ends outside (selecting text, a list closing under the pointer) does not.
  $$('dialog').forEach((dialog) => {
    // A form in it was refused: the page came back, so the dialog has to as well for its message to be seen.
    const refused = dialog.querySelector('.field__error');
    if (refused) {
      dialog.showModal();
      refused.closest('.field')?.querySelector('input, select, textarea')?.focus();
    }
    let pressedOnBackdrop = false;
    dialog.addEventListener('pointerdown', (event) => { pressedOnBackdrop = event.target === dialog; });
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog && pressedOnBackdrop) dialog.close();
      pressedOnBackdrop = false;
    });
  });

  // Stars toggle in place; the hidden field turns round for the next press.
  on('submit', 'form[data-star-form]', async (event, form) => {
    event.preventDefault();
    try {
      /** @type {{ starred: boolean, message: string }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form) });
      press(need('button', form), data.starred);
      need('input[name="starred"]', form).value = data.starred ? '0' : '1';
      toast(data.message);
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Confirmations: <form data-confirm="Are you sure?">
  on('submit', 'form[data-confirm]', (event, form) => {
    if (!window.confirm(form.dataset.confirm ?? '')) event.preventDefault();
  });

  // Auto-submitting filters
  on('change', '[data-autosubmit] select, select[data-autosubmit-select]', (event, field) => field.form?.requestSubmit());

  // A picture is sent as soon as it is chosen, and no larger than it is needed.
  on('change', 'input[data-autosubmit-file]', async (event, input) => {
    const file = input.files?.[0];
    if (!file) return;
    const picture = await scaledDown(file, Number(input.dataset.longestSide));
    if (picture !== file) {
      const chosen = new DataTransfer();
      chosen.items.add(picture);
      input.files = chosen.files;
    }
    input.form?.requestSubmit();
  });

  // Theme: apply instantly, persist in the background
  on('submit', 'form', async (event, form) => {
    const choice = form.querySelector('[data-theme-choice]');
    if (!choice) return;
    event.preventDefault();
    const theme = choice.dataset.themeChoice;
    document.documentElement.dataset.theme = theme;
    // The browser's own colours follow the choice, not only the system's.
    $$('meta[data-theme-color]').forEach((meta) => {
      const scheme = meta.dataset.themeColor;
      meta.setAttribute('media', theme === 'auto' ? `(prefers-color-scheme: ${scheme})` : (theme === scheme ? 'all' : 'not all'));
    });
    form.closest('[popover]')?.hidePopover();
    $$('[data-theme-choice]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.themeChoice === theme)));
    try {
      await request(form.action, { method: 'POST', body: new FormData(form) });
    } catch { /* cosmetic */ }
  });

  // Copy buttons next to a value shown once, such as a key: only where the clipboard can be used.
  if (navigator.clipboard) $$('[data-copy]').forEach((button) => { button.hidden = false; });
  on('click', '[data-copy]', async (event, button) => {
    const value = button.dataset.copy ? document.querySelector(button.dataset.copy)?.textContent.trim() : '';
    if (!value) return;
    try {
      await navigator.clipboard.writeText(value);
      toast(phrase('common.copied'));
    } catch { /* The value can still be selected and copied by hand. */ }
  });

  // The device's own way to pass something on, where it has one.
  if ('share' in navigator) $$('[data-share]').forEach((button) => { button.hidden = false; });
  on('click', '[data-share]', async (event, button) => {
    try {
      await navigator.share({ title: button.dataset.shareTitle, text: button.dataset.shareText, url: button.dataset.share });
    } catch { /* Closed without choosing anyone. */ }
  });

  $$('[data-print]').forEach((button) => { button.hidden = false; });
  on('click', '[data-print]', () => window.print());

  // Copy permalinks
  on('click', 'a[data-copy-link]', async (event, link) => {
    event.preventDefault();
    try {
      await navigator.clipboard.writeText(link.href);
      toast(phrase('common.link_copied'));
    } catch {
      location.href = link.href;
    }
  });

  // Inline spoilers reveal on click / keyboard
  on('click', '.spoiler-inline', (event, spoiler) => spoiler.classList.toggle('is-revealed'));
  on('keydown', '.spoiler-inline', (event, spoiler) => {
    if (event.key === 'Enter' || event.key === ' ') {
      event.preventDefault();
      spoiler.classList.toggle('is-revealed');
    }
  });

  // "/" focuses search (unless typing)
  document.addEventListener('keydown', (event) => {
    if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
    const active = document.activeElement;
    if (active instanceof HTMLElement && (active.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName))) return;
    const input = $('#header-search-input');
    if (input && input.offsetParent !== null) {
      event.preventDefault();
      input.focus();
    }
  });
}
