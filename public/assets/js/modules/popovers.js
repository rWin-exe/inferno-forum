/**
 * Anchors native popovers ([popover][data-anchored]) to the button that
 * opened them, keeping them inside the viewport. Opening and closing,
 * light-dismiss and Escape handling are provided by the browser.
 */
const GAP = 6;

/** @param {HTMLElement} popover */
function invokerFor(popover) {
  return document.querySelector(`[popovertarget="${CSS.escape(popover.id)}"]`) ?? popover._invoker ?? null;
}

/**
 * @param {HTMLElement} popover
 * @param {HTMLElement | null} [anchor]
 * @param {'start' | 'end'} [align]
 */
export function position(popover, anchor = invokerFor(popover), align = 'end') {
  if (!anchor) return;
  const rect = anchor.getBoundingClientRect();
  const width = popover.offsetWidth;
  const height = popover.offsetHeight;
  // The side of the button to line up with: "start" is on the right where the page runs from right to left.
  const byLeft = (align === 'start') === (getComputedStyle(anchor).direction !== 'rtl');
  let left = byLeft ? Math.min(rect.left, window.innerWidth - width - 8) : rect.right - width;
  if (left < 8) left = Math.min(rect.left, window.innerWidth - width - 8);
  let top = rect.bottom + GAP;
  // Below the button, or above it, or where all of it can be seen.
  if (top + height > window.innerHeight - 8) top = rect.top - height - GAP > 8 ? rect.top - height - GAP : window.innerHeight - height - 8;
  popover.style.left = `${Math.max(8, left)}px`;
  popover.style.top = `${Math.max(8, top)}px`;
}

export function initPopovers() {
  document.addEventListener('toggle', (event) => {
    const popover = event.target;
    if (popover instanceof HTMLElement && popover.matches('[popover][data-anchored]') && event.newState === 'open') {
      position(popover);
      // A field marked autofocus (a search box) comes first, then the first control.
      (popover.querySelector('[autofocus]') ?? popover.querySelector('button, a, [tabindex]'))?.focus({ preventScroll: true });
    }
  }, true);
  window.addEventListener('resize', () => {
    document.querySelectorAll('[popover][data-anchored]:popover-open').forEach((p) => position(p));
  });
}
