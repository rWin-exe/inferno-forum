import { $, $$ } from './dom.js';

/**
 * Warnings. On the warning form, the fields for a reason of one's own show
 * only while that choice is picked, and the steps this warning would reach
 * are marked as the points change. On the administration page, the number
 * of days shows only for steps that last a number of days, and a ban cannot
 * be set to last only as long as the points. Without JavaScript every field
 * shows and the forms work the same.
 */
export function initWarnings() {
  for (const form of $$('form[data-warn-form]')) {
    const radios = $$('input[type="radio"][name="preset"]', form);
    const own = $('[data-warn-own]', form);
    const other = $('[data-warn-other]', form);
    const pointsInput = $('input[data-warn-points]', form);
    const total = $('[data-warn-total]', form);
    const before = Number(form.dataset.pointsNow) || 0;

    const update = () => {
      const chosen = radios.find((radio) => radio.checked) ?? null;
      const ownReason = radios.length === 0 || chosen === other;
      if (own && radios.length > 0) own.hidden = !ownReason;
      if (!total) return;
      const points = ownReason ? Number(pointsInput?.value) || 0 : Number(chosen?.dataset.points) || 0;
      const after = before + Math.max(0, points);
      const known = radios.length === 0 || chosen !== null;
      total.textContent = (total.dataset.template ?? '').replace('__POINTS__', String(after));
      total.hidden = !known;
      for (const step of $$('[data-step-points]', form)) {
        const at = Number(step.dataset.stepPoints);
        const reached = known && at > before && at <= after;
        step.classList.toggle('is-now', reached);
        const pill = $('[data-step-now]', step);
        if (pill) pill.hidden = !reached;
      }
    };

    for (const radio of radios) radio.addEventListener('change', update);
    pointsInput?.addEventListener('input', update);
    update();
  }

  for (const form of $$('form[data-step-form]')) {
    const action = form.elements.namedItem('action');
    const duration = form.elements.namedItem('duration');
    const days = $('[data-step-days]', form);
    if (!(action instanceof HTMLSelectElement) || !(duration instanceof HTMLSelectElement)) continue;

    const sync = () => {
      const whilePoints = $('option[value="points"]', duration);
      if (whilePoints) {
        whilePoints.disabled = action.value === 'ban';
        if (whilePoints.disabled && duration.value === 'points') duration.value = 'days';
      }
      if (days) days.hidden = duration.value !== 'days';
    };
    action.addEventListener('change', sync);
    duration.addEventListener('change', sync);
    sync();
  }
}
