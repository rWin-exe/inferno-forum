import { phrase, request, settings, targetOf } from './dom.js';

/**
 * Emoji for the message editor: the board's own and the built-in ones, a
 * popover to choose from, and the search behind it and behind ":na…".
 */
/**
 * A built-in emoji is a character, one of the board's own a picture with a label.
 * @typedef {{ code: string, words: string[] } & ({ character: string } | { character?: undefined, url: string, label: string })} Emoji
 * @typedef {{ title: string, emoji: Emoji[] }} EmojiGroup
 */
/** @type {Promise<EmojiGroup[]> | null} */
let loading = null;

/** Lower case and without accents, so that "kussen" finds "küssen". @param {string} text */
const fold = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/** All emoji in groups; asked for once, when a page first needs them. */
export function emojiGroups() {
  loading ??= load().catch((error) => {
    loading = null;
    throw error;
  });
  return loading;
}

/** @returns {Promise<EmojiGroup[]>} */
async function load() {
  /** @type {{ groups: { title: string, own?: boolean, emoji: [code: string, shown: string, words: string, still?: string | null][] }[] }} */
  const { groups } = await request(settings.routes?.emoji ?? '');
  return groups.map(({ title, own, emoji }) => ({
    title,
    emoji: emoji.map(([code, shown, label, still]) => {
      const words = fold(label).split(/[\s,]+/).filter(Boolean);
      // Of the board's own, animations wait here as a still.
      return own ? { code, words, url: still ?? shown, label } : { code, words, character: shown };
    }),
  }));
}

/** How well an emoji fits what is being typed; null for not at all. @param {Emoji} emoji @param {string[]} terms */
function rank(emoji, terms) {
  let total = 0;
  for (const term of terms) {
    if (emoji.code === term) total += 0;
    else if (emoji.code.startsWith(term)) total += 1;
    else if (emoji.words.includes(term)) total += 2;
    else if (emoji.code.split(/[_-]/).some((part) => part.startsWith(term))) total += 3;
    else if (emoji.words.some((word) => word.startsWith(term))) total += 4;
    else if (term.length > 2 && emoji.code.includes(term)) total += 5;
    else return null;
  }
  return total;
}

/** The emoji that fit, best first. @param {string} query */
export async function findEmoji(query, limit = Infinity) {
  const terms = fold(query).replaceAll(':', '').split(/\s+/).filter(Boolean);
  return (await emojiGroups())
    .flatMap((group) => group.emoji)
    .flatMap((emoji) => {
      const fit = rank(emoji, terms);
      return fit === null ? [] : [{ emoji, fit }];
    })
    .sort((a, b) => a.fit - b.fit)
    .slice(0, limit)
    .map((found) => found.emoji);
}

/** What stands for an emoji in lists: the character, or the picture. @param {Emoji} emoji */
export function emojiFace(emoji) {
  if (emoji.character !== undefined) return document.createTextNode(emoji.character);
  const image = document.createElement('img');
  image.src = emoji.url;
  image.alt = emoji.label;
  image.loading = 'lazy';
  image.className = 'emoji';
  return image;
}

/** What is written into the message: the character itself, or the name of a picture. @param {Emoji} emoji @param {string} before */
export function emojiText(emoji, before) {
  // Right after a word, the colon would belong to it.
  return emoji.character ?? `${/[\p{L}\p{N}:]$/u.test(before) ? ' ' : ''}:${emoji.code}: `;
}

/**
 * The popover of an editor's emoji button: a search field that keeps the
 * focus (ARIA combobox) and a listbox beside it that the arrow keys walk
 * through, by rows as well.
 */
export class EmojiPicker {
  /**
   * @param {HTMLButtonElement} button
   * @param {(emoji: Emoji) => void} choose
   */
  constructor(button, choose) {
    this.choose = choose;
    /** @type {Emoji[]} */
    this.emoji = [];
    /** @type {HTMLElement | null} */
    this.active = null;
    // Whether the arrow keys belong to the list rather than to the text of the search field.
    this.walking = false;
    const id = `emoji-${Math.random().toString(36).slice(2)}`;

    this.popover = document.createElement('div');
    this.popover.className = 'menu emoji-picker';
    this.popover.id = id;
    this.popover.popover = 'auto';
    this.popover.tabIndex = -1;
    this.popover.dataset.anchored = '';
    this.popover.setAttribute('role', 'dialog');
    this.popover.setAttribute('aria-label', phrase('emoji.insert'));

    this.search = document.createElement('input');
    this.search.type = 'search';
    this.search.className = 'input';
    this.search.autocomplete = 'off';
    this.search.placeholder = phrase('emoji.search');
    for (const [name, value] of Object.entries({
      role: 'combobox', 'aria-label': phrase('emoji.search'), 'aria-autocomplete': 'list', 'aria-expanded': 'true', 'aria-controls': `${id}-list`,
    })) this.search.setAttribute(name, value);

    this.list = document.createElement('div');
    this.list.className = 'emoji-picker__list';
    this.list.id = `${id}-list`;
    this.list.setAttribute('role', 'listbox');
    this.list.setAttribute('aria-label', phrase('emoji.suggestions'));

    // For the eye: what the marked emoji is called. A screen reader reads the option itself.
    this.caption = document.createElement('p');
    this.caption.className = 'emoji-picker__caption';
    this.caption.setAttribute('aria-hidden', 'true');

    this.status = document.createElement('p');
    this.status.className = 'emoji-picker__status';
    this.status.setAttribute('role', 'status');

    this.popover.append(this.search, this.status, this.list, this.caption);
    (button.closest('dialog') || button.closest('main') || document.body).append(this.popover);
    button.setAttribute('popovertarget', id);

    this.popover.addEventListener('toggle', (event) => { if (event.newState === 'open') this.open(); });
    this.popover.addEventListener('focusout', (event) => {
      if (event.relatedTarget instanceof Node && !this.popover.contains(event.relatedTarget)) this.popover.hidePopover();
    });
    this.search.addEventListener('input', () => this.render());
    this.search.addEventListener('keydown', (event) => this.onKeydown(event));
    // The focus stays in the search field while an emoji is pressed.
    this.list.addEventListener('mousedown', (event) => event.preventDefault());
    this.list.addEventListener('click', (event) => this.pick(targetOf(event)?.closest('[role="option"]')));
    this.list.addEventListener('pointerover', (event) => {
      const option = targetOf(event)?.closest('[role="option"]');
      if (option) this.describe(option);
    });
  }

  async open() {
    this.search.value = '';
    // A finger wants to press an emoji: no keyboard over half of the screen until the field is touched.
    (matchMedia('(pointer: fine)').matches ? this.search : this.popover).focus({ preventScroll: true });
    await this.render();
    this.list.scrollTop = 0;
  }

  async render() {
    const query = this.search.value.trim();
    let groups;
    try {
      groups = query === '' ? await emojiGroups() : [{ title: phrase('emoji.suggestions'), emoji: await findEmoji(query) }];
    } catch {
      this.status.textContent = phrase('errors.server_error');
      return;
    }
    if (query !== this.search.value.trim()) return;
    this.emoji = [];
    this.list.replaceChildren(...groups.filter((group) => group.emoji.length > 0).map((group) => this.group(group, query === '')));
    this.status.textContent = this.emoji.length === 0 ? phrase('emoji.none_found') : '';
    this.walking = false;
    // What is typed marks the best match, for Enter; an untouched list marks nothing.
    this.mark(query === '' ? null : this.options()[0] ?? null);
  }

  /** @param {EmojiGroup} group @param {boolean} titled */
  group({ title, emoji }, titled) {
    const group = document.createElement('div');
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', title);
    if (titled) {
      const heading = document.createElement('div');
      heading.className = 'emoji-picker__title';
      heading.setAttribute('aria-hidden', 'true');
      heading.textContent = title;
      group.append(heading);
    }
    const grid = document.createElement('div');
    grid.className = 'emoji-picker__grid';
    grid.append(...emoji.map((item) => {
      const option = document.createElement('button');
      option.type = 'button';
      option.tabIndex = -1;
      option.id = `${this.list.id}-${this.emoji.length}`;
      option.dataset.index = String(this.emoji.length);
      option.setAttribute('role', 'option');
      option.setAttribute('aria-selected', 'false');
      option.append(emojiFace(item));
      this.emoji.push(item);
      return option;
    }));
    group.append(grid);
    return group;
  }

  options() {
    return [...this.list.querySelectorAll('[role="option"]')];
  }

  /** @param {HTMLElement | null} option */
  mark(option) {
    this.active?.setAttribute('aria-selected', 'false');
    this.active = option;
    if (!option) {
      this.search.removeAttribute('aria-activedescendant');
      this.caption.textContent = '';
      return;
    }
    option.setAttribute('aria-selected', 'true');
    this.search.setAttribute('aria-activedescendant', option.id);
    option.scrollIntoView({ block: 'nearest' });
    this.describe(option);
  }

  /** @param {HTMLElement} option */
  describe(option) {
    const emoji = this.emoji[Number(option.dataset.index)];
    const { code } = emoji;
    const label = 'label' in emoji ? emoji.label : '';
    this.caption.textContent = label && label !== code ? `:${code}: · ${label}` : `:${code}:`;
  }

  /** @param {HTMLElement | null | undefined} option */
  pick(option) {
    if (!option) return;
    const emoji = this.emoji[Number(option.dataset.index)];
    this.popover.hidePopover();
    this.choose(emoji);
  }

  /** @param {KeyboardEvent} event */
  onKeydown(event) {
    if (event.key === 'Enter') {
      event.preventDefault();
      this.pick(this.active);
      return;
    }
    // Where the page runs from right to left, the next emoji is the one on the left.
    const onward = getComputedStyle(this.popover).direction === 'rtl' ? -1 : 1;
    /** @type {Record<string, { by: 1 | -1, sideways: boolean }>} */
    const steps = {
      ArrowDown: { by: 1, sideways: false },
      ArrowUp: { by: -1, sideways: false },
      ArrowLeft: { by: onward === 1 ? -1 : 1, sideways: true },
      ArrowRight: { by: onward, sideways: true },
    };
    const step = steps[event.key];
    if (!step || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) {
      if (event.key.length === 1) this.walking = false;
      return;
    }
    if (step.sideways && !this.walking && this.search.value !== '') return;
    event.preventDefault();
    this.walking = true;
    const options = this.options();
    if (options.length === 0) return;
    if (!this.active) this.mark(options[step.by === 1 ? 0 : options.length - 1]);
    else if (step.sideways) this.mark(options[(options.indexOf(this.active) + step.by + options.length) % options.length]);
    else this.mark(neighbour(this.active, options, step.by));
  }
}

/**
 * The emoji above or below the marked one: the nearest in the nearest row, or itself in the last row.
 * @param {HTMLElement} marked
 * @param {HTMLElement[]} options
 * @param {1 | -1} direction
 */
function neighbour(marked, options, direction) {
  const here = marked.getBoundingClientRect();
  let best = { option: marked, rows: Infinity, aside: Infinity };
  for (const option of options) {
    const there = option.getBoundingClientRect();
    const rows = (there.top - here.top) * direction;
    if (rows < 2) continue;
    const aside = Math.abs(there.left - here.left);
    if (rows < best.rows - 2 || (rows < best.rows + 2 && aside < best.aside)) best = { option, rows, aside };
  }
  return best.option;
}
