import { $$, targetOf } from './dom.js';

/**
 * What a column of a chart stands for, beside the pointer: its value and its
 * day, week or month. Without this script the browser shows both as a hint
 * after a moment; the table below the charts has every value as well.
 */
export function initCharts() {
  const plots = $$('[data-chart]');
  if (plots.length === 0) return;

  const tip = document.createElement('div');
  tip.className = 'chart-tip';
  // It repeats what the chart's own description and the table say.
  tip.setAttribute('aria-hidden', 'true');
  tip.hidden = true;
  const value = document.createElement('strong');
  const name = document.createElement('span');
  tip.append(value, name);
  document.body.append(tip);
  const hide = () => { tip.hidden = true; };

  for (const plot of plots) {
    for (const column of $$('[data-chart-name]', plot)) column.removeAttribute('title');
    plot.addEventListener('pointermove', (event) => {
      const column = targetOf(event)?.closest('[data-chart-name]');
      if (!column) {
        hide();
        return;
      }
      value.textContent = column.dataset.chartValue ?? '';
      name.textContent = column.dataset.chartName ?? '';
      tip.hidden = false;
      // Above the column, within the page's width.
      const at = column.getBoundingClientRect();
      const left = Math.max(8, Math.min(at.left + at.width / 2 - tip.offsetWidth / 2, document.documentElement.clientWidth - tip.offsetWidth - 8));
      tip.style.left = `${left + window.scrollX}px`;
      tip.style.top = `${at.top + window.scrollY - tip.offsetHeight - 6}px`;
    });
    plot.addEventListener('pointerleave', hide);
  }
  // A finger that leaves the chart by scrolling.
  window.addEventListener('scroll', hide, { passive: true });
}
