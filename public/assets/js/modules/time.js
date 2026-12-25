import { $, $$, phrase, request, settings } from './dom.js';

/**
 * The times on a page: keeps the recent ones current ("5 minutes ago"), and
 * shows all of them in the browser's time zone to guests and to members who
 * chose none. The wording is the server's (see RelativeTime), so nothing
 * changes where both agree on the zone.
 */
const TIMES = 'time[data-ts], time[data-until], time[data-moment]';
/** @type {Intl.DateTimeFormatOptions} */
const FULL = { dateStyle: 'long', timeStyle: 'short' };
const HOUR = 3600;
const DAY = 24 * HOUR;

const locale = settings.locale || 'en';
/** @type {Map<string, Intl.DateTimeFormat>} */
const formatters = new Map();
/** The zone the page's times are written in. */
let zone = settings.timezone || 'UTC';

/** @param {number} seconds @param {Intl.DateTimeFormatOptions} options */
function write(seconds, options, inZone = zone, language = locale) {
  const key = JSON.stringify([language, inZone, options]);
  const formatter = formatters.get(key) ?? new Intl.DateTimeFormat(language, { ...options, timeZone: inZone });
  formatters.set(key, formatter);
  return formatter.format(seconds * 1000);
}

/** The browser's time zone, or '' when it does not say. */
function browserZone() {
  try {
    return new Intl.DateTimeFormat().resolvedOptions().timeZone || '';
  } catch {
    return '';
  }
}

/** Whether clocks in both zones agree all year round, as in Berlin and Paris. @param {string} first @param {string} second */
function agree(first, second) {
  if (first === second) return true;
  const now = Date.now() / 1000;
  try {
    return Array.from({ length: 13 }, (_, month) => now + month * 30 * DAY).every((at) => write(at, FULL, first, 'en') === write(at, FULL, second, 'en'));
  } catch {
    return false; // The server knows a zone this browser does not.
  }
}

/** The day a time falls on: its year, and a number that grows by one from day to day. @param {number} seconds */
function day(seconds) {
  const [month, date, year] = write(seconds, { year: 'numeric', month: 'numeric', day: 'numeric' }, zone, 'en-US').split('/').map(Number);
  return { year, number: Date.UTC(year, month - 1, date) / (DAY * 1000) };
}

/** As RelativeTime::format(). @param {number} seconds @param {number} now @returns {string} */
function past(seconds, now) {
  const ago = now - seconds;
  if (ago < 60) return phrase('time.just_now');
  if (ago < HOUR) return phrase('time.minutes_ago', { count: Math.floor(ago / 60) });
  const [today, then] = [day(now), day(seconds)];
  const time = write(seconds, { timeStyle: 'short' });
  switch (today.number - then.number) {
    case 0: return ago < 4 * HOUR ? phrase('time.hours_ago', { count: Math.floor(ago / HOUR) }) : phrase('time.today_at', { time });
    case 1: return phrase('time.yesterday_at', { time });
    case 2: case 3: case 4: case 5: case 6: return phrase('time.weekday_at', { day: write(seconds, { weekday: 'long' }), time });
    default: return write(seconds, { month: 'short', day: 'numeric', ...(today.year === then.year ? {} : { year: 'numeric' }) });
  }
}

/** As RelativeTime::until(). @param {number} seconds @param {number} now @returns {string} */
function ahead(seconds, now) {
  const left = seconds - now;
  if (left <= 0) return past(seconds, now);
  if (left < 60) return phrase('time.in_a_moment');
  if (left < HOUR) return phrase('time.in_minutes', { count: Math.ceil(left / 60) });
  if (left < 4 * HOUR) return phrase('time.in_hours', { count: Math.round(left / HOUR) });
  const time = write(seconds, { timeStyle: 'short' });
  switch (day(seconds).number - day(now).number) {
    case 0: return phrase('time.today_at', { time });
    case 1: return phrase('time.tomorrow_at', { time });
    default: return write(seconds, FULL);
  }
}

/** @param {Element} element @param {string} text */
function setText(element, text) {
  if (element.textContent !== text) element.textContent = text;
}

/** Writes the times in a part of the page anew, in the zone of its script. @param {Element} root */
function localize(root) {
  const now = Math.floor(Date.now() / 1000);
  for (const element of [...(root instanceof HTMLTimeElement && root.matches(TIMES) ? [root] : []), ...$$(TIMES, root)]) {
    const seconds = Date.parse(element.dateTime) / 1000;
    if (Number.isNaN(seconds)) continue;
    const { moment, until } = element.dataset;
    if (moment !== undefined) {
      setText(element, write(seconds, { dateStyle: /** @type {Intl.DateTimeFormatOptions['dateStyle']} */ (moment), timeStyle: 'short' }));
      continue;
    }
    setText(element, until === undefined ? past(seconds, now) : ahead(seconds, now));
    element.title = write(seconds, FULL);
  }
}

/** Times whose wording still changes: those of the last and next two days. */
function refresh() {
  const now = Math.floor(Date.now() / 1000);
  for (const element of $$('time[data-ts], time[data-until]')) {
    const seconds = Date.parse(element.dateTime) / 1000;
    if (Math.abs(now - seconds) < 2 * DAY) setText(element, element.dataset.until === undefined ? past(seconds, now) : ahead(seconds, now));
  }
}

/** The member's account takes the browser's zone over, for the next page and for e-mails. @param {string} address @param {string} own */
function tellServer(address, own) {
  const told = `${settings.timezone}>${own}`;
  try {
    if (sessionStorage.getItem('inferno-zone') === told) return;
    sessionStorage.setItem('inferno-zone', told);
  } catch {
    // Without storage, it is told once per page until the server knows.
  }
  request(address, { method: 'POST', body: { timezone: own } }).catch(() => {});
}

export function initTime() {
  const own = browserZone();
  for (const field of $$('input[data-browser-zone]')) field.value = own;
  if (settings.followsBrowser && own !== '' && !agree(own, zone)) {
    zone = own;
    localize(document.body);
    new MutationObserver((changes) => {
      for (const { addedNodes } of changes) {
        for (const node of addedNodes) if (node instanceof Element) localize(node);
      }
    }).observe(document.body, { childList: true, subtree: true });
    // A form with a time in it is in the zone the page was written in: the next page tells.
    if (settings.routes?.timezone && !$('input[type="datetime-local"]')) tellServer(settings.routes.timezone, own);
  }
  setInterval(refresh, 30_000);
}
