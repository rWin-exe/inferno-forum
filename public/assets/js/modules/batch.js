import { $, request } from './dom.js';

/**
 * The progress of a batch change while it runs, looked up every two
 * seconds. Without JavaScript the page has a link to look again.
 */
export function initBatch() {
  const box = $('[data-batch-status]');
  const url = box?.dataset.batchStatus;
  if (!box || !url) return;
  const bar = $('progress[data-batch-bar]', box);
  const counts = $('[data-batch-counts]', box);
  const state = $('[data-batch-state]', box);
  const refresh = $('[data-batch-refresh]', box);
  const timer = window.setInterval(async () => {
    try {
      /** @type {{ total?: number, processed?: number, counts?: string, state_label?: string, finished: boolean }} */
      const data = await request(url);
      if (bar) {
        bar.max = Math.max(1, Number(data.total) || 0);
        bar.value = Number(data.processed) || 0;
      }
      if (counts) counts.textContent = String(data.counts ?? '');
      if (state) state.textContent = String(data.state_label ?? '');
      if (data.finished) {
        window.clearInterval(timer);
        if (refresh) refresh.hidden = true;
      }
    } catch {
      window.clearInterval(timer);
    }
  }, 2000);
}
