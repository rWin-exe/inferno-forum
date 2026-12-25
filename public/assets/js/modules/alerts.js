import { $, errorMessage, phrase, request, setHtml, settings, toast, whileVisible } from './dom.js';
import { position } from './popovers.js';

/**
 * Alerts dropdown (loaded on demand) and unread-badge polling.
 */
export function initAlerts() {
  const trigger = $('[data-alerts-trigger]');
  const popover = $('#alerts-popover');
  const { routes } = settings;
  if (!trigger || !popover || !settings.user || !routes) return;

  trigger.addEventListener('click', async (event) => {
    event.preventDefault();
    if (popover.matches(':popover-open')) {
      popover.hidePopover();
      return;
    }
    try {
      const html = await request(routes.alertsPopup, { as: 'html' });
      setHtml(popover, html);
      popover._invoker = trigger;
      popover.showPopover();
      position(popover, trigger);
      setBadge(0);
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  const baseTitle = document.title.replace(/^\(\d+\+?\)\s*/, '');
  const conversationsLink = $('[data-conversations-link]');
  // The exact counts come from data-count; a badge shows at most "99+".
  const counts = {
    alerts: Number(trigger.dataset.count) || 0,
    conversations: Number(conversationsLink?.dataset.count) || 0,
  };
  /**
   * @param {HTMLElement | null} host
   * @param {string} key
   * @param {number} count
   */
  const renderBadge = (host, key, count) => {
    if (!host) return;
    let badge = host.querySelector(`[data-${key}-count]`);
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'badge-count';
        badge.setAttribute(`data-${key}-count`, '');
        badge.setAttribute('aria-hidden', 'true');
        host.append(badge);
      }
      badge.textContent = count > 99 ? '99+' : String(count);
    } else {
      badge?.remove();
    }
    // The link's name carries the count for screen readers.
    host.dataset.count = String(count);
    const label = host.dataset.label ?? '';
    host.setAttribute('aria-label', count > 0 ? phrase('common.label_unread', { label, count }) : label);
  };
  /** @param {{ alerts?: number, conversations?: number }} next */
  const update = (next) => {
    Object.assign(counts, next);
    renderBadge(trigger, 'alerts', counts.alerts);
    renderBadge(conversationsLink, 'conversations', counts.conversations);
    const total = counts.alerts + counts.conversations;
    document.title = total > 0 ? `(${total > 99 ? '99+' : total}) ${baseTitle}` : baseTitle;
  };
  /** @param {number} count */
  function setBadge(count) {
    update({ alerts: count });
  }
  // The tab title shows the unread count from the start, not only after the first poll.
  update({});
  // Messages that arrive in an open conversation are read there.
  document.addEventListener('inferno:unread', (event) => update(event.detail));

  whileVisible(async () => {
    try {
      /** @type {{ alerts: number, conversations: number }} */
      const { alerts, conversations } = await request(routes.badges);
      update({ alerts: Number(alerts) || 0, conversations: Number(conversations) || 0 });
    } catch { /* transient */ }
  }, (settings.pollSeconds || 60) * 1000);
}
