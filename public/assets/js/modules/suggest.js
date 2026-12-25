import { $$, caret, debounce, icon, phrase, request, settings, typeText } from './dom.js';
import { emojiFace, emojiText } from './emoji.js';
import { position } from './popovers.js';

/**
 * What can be suggested, as the server lists it.
 * @typedef {{ username: string, avatar: string | null, initial: string, hue: number }} MemberItem
 * @typedef {{ group: true, username: string, title: string }} GroupItem
 * @typedef {{ name: string, count: number }} TagItem
 * @typedef {MemberItem | GroupItem | TagItem | import('./emoji.js').Emoji} Suggestion
 */

/**
 * How a field is read and written.
 * @template {Suggestion} [T=any]
 * @typedef {object} Strategy
 * @property {(input: HTMLInputElement | HTMLTextAreaElement) => string | null} match what is being typed, if it is a name
 * @property {(input: HTMLInputElement | HTMLTextAreaElement, item: T, query: string) => void} insert
 */

/**
 * Name autocomplete (ARIA combobox + listbox) for a text field: member
 * names by default (and the names of groups, with `params: { groups: '1' }`),
 * tag names with `route: 'tags'`, or whatever `find` returns for a name
 * (emoji). The strategy decides what is being typed (`match`) and how a
 * chosen name is written back (`insert`): "@mentions" and ":emoji:" in the
 * editor, comma separated names in the conversation recipients and thread
 * tags fields.
 */
export class MemberSuggest {
  /**
   * @param {HTMLInputElement | HTMLTextAreaElement} input
   * @param {Strategy & { route?: 'mentions' | 'tags', params?: Record<string, string>, find?: (query: string) => Promise<Suggestion[]>, label?: string }} options
   */
  constructor(input, { match, insert, route = 'mentions', params = {}, find, label = phrase('posting.suggestions') }) {
    this.input = input;
    this.match = match;
    this.insert = insert;
    this.route = route;
    this.params = params;
    this.find = find ?? ((/** @type {string} */ query) => this.ask(query));
    this.list = document.createElement('div');
    this.list.className = 'menu mention-suggest';
    this.list.setAttribute('popover', 'manual');
    this.list.setAttribute('role', 'listbox');
    this.list.setAttribute('aria-label', label);
    this.list.id = `suggest-${Math.random().toString(36).slice(2)}`;
    // Inside a modal dialog the rest of the page is inert, so the list lives in the dialog;
    // elsewhere in the page's main landmark (a popover is drawn on top wherever it sits).
    (input.closest('dialog') || input.closest('main') || document.body).append(this.list);
    // A text field becomes a combobox here and not in the page's HTML: without the list
    // it would promise something that is not there. The message editor stays a textbox.
    this.combobox = input instanceof HTMLInputElement;
    input.setAttribute('aria-autocomplete', 'list');
    if (this.combobox) {
      input.setAttribute('role', 'combobox');
      input.setAttribute('aria-expanded', 'false');
    }
    /** @type {Suggestion[]} */
    this.items = [];
    this.active = 0;
    this.lookup = debounce((/** @type {string} */ query) => this.fetch(query), 160);
    input.addEventListener('blur', () => setTimeout(() => this.close(), 150));
  }

  query() {
    return this.match(this.input);
  }

  onInput() {
    const query = this.query();
    if (query) this.lookup(query);
    else this.close();
  }

  /** Asks the board for names. @param {string} query @returns {Promise<Suggestion[]>} */
  async ask(query) {
    const url = new URL(settings.routes?.[this.route] ?? '', location.origin);
    url.searchParams.set('q', query);
    for (const [key, value] of Object.entries(this.params)) url.searchParams.set(key, value);
    /** @type {{ results: Suggestion[] }} */
    const { results } = await request(url);
    return results;
  }

  /** @param {string} query */
  async fetch(query) {
    try {
      const items = await this.find(query);
      if (this.query() !== query) return;
      this.items = items;
      this.render();
    } catch {
      this.close();
    }
  }

  render() {
    if (!this.items.length) return this.close();
    this.active = 0;
    this.list.replaceChildren(...this.items.map((item, index) => {
      const option = document.createElement('button');
      option.type = 'button';
      option.tabIndex = -1;
      option.setAttribute('role', 'option');
      option.id = `${this.list.id}-${index}`;
      const label = document.createElement('span');
      if ('code' in item) {
        // An emoji and its name.
        const face = document.createElement('span');
        face.className = 'mention-suggest__emoji';
        face.append(emojiFace(item));
        label.textContent = `:${item.code}:`;
        option.append(face, label);
      } else if ('name' in item) {
        // A tag: its name and how many threads carry it.
        label.textContent = item.name;
        const count = document.createElement('span');
        count.className = 'mention-suggest__count';
        count.setAttribute('aria-hidden', 'true'); // a hint for the eye; the tag alone names the option
        count.textContent = String(item.count);
        option.append(label, count);
      } else if ('group' in item) {
        // A group: mentioning it alerts its members.
        const badge = document.createElement('span');
        badge.className = 'avatar avatar--xs mention-suggest__group';
        badge.append(icon('users'));
        label.textContent = item.username;
        const title = document.createElement('span');
        title.className = 'mention-suggest__count';
        title.textContent = item.title;
        option.append(badge, label, title);
      } else {
        const avatar = document.createElement('span');
        avatar.className = `avatar avatar--xs${item.avatar ? '' : ` avatar--hue-${item.hue}`}`;
        if (item.avatar) {
          const img = document.createElement('img');
          img.src = item.avatar;
          img.alt = '';
          avatar.append(img);
        } else {
          avatar.textContent = item.initial;
        }
        label.textContent = item.username;
        option.append(avatar, label);
      }
      // Keep the focus in the field while pressing, and choose on click, so the click
      // never lands on whatever was under the list once it closes.
      option.addEventListener('mousedown', (event) => event.preventDefault());
      option.addEventListener('click', () => this.choose(index));
      return option;
    }));
    this.highlight();
    if (!this.list.matches(':popover-open')) this.list.showPopover();
    position(this.list, this.input, 'start');
    // An editor has two lists, for names and for emoji: the open one is meant.
    this.input.setAttribute('aria-controls', this.list.id);
    if (this.combobox) this.input.setAttribute('aria-expanded', 'true');
  }

  highlight() {
    [...this.list.children].forEach((child, index) => child.setAttribute('aria-selected', String(index === this.active)));
    this.input.setAttribute('aria-activedescendant', `${this.list.id}-${this.active}`);
  }

  /** Returns true when the key was handled by the suggestion list. @param {KeyboardEvent} event */
  onKeydown(event) {
    if (!this.list.matches(':popover-open')) return false;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      this.active = (this.active + (event.key === 'ArrowDown' ? 1 : -1) + this.items.length) % this.items.length;
      this.highlight();
      return true;
    }
    if (event.key === 'Enter' || event.key === 'Tab') {
      event.preventDefault();
      this.choose(this.active);
      return true;
    }
    if (event.key === 'Escape') {
      this.close();
      return true;
    }
    return false;
  }

  /** @param {number} index */
  choose(index) {
    const item = this.items[index];
    const query = this.query();
    if (!item || query === null) return this.close();
    this.insert(this.input, item, query);
    this.input.dispatchEvent(new Event('input', { bubbles: true }));
    this.close();
  }

  close() {
    if (this.list.matches(':popover-open')) this.list.hidePopover();
    if (this.combobox) this.input.setAttribute('aria-expanded', 'false');
    this.input.removeAttribute('aria-activedescendant');
  }
}

/** "@name" mentions inside a message editor. @type {Strategy<MemberItem | GroupItem>} */
export const mentionStrategy = {
  match(input) {
    const match = input.value.slice(0, caret(input)).match(/(?:^|[\s(])@([\p{L}\p{N}._-]{1,25})$/u);
    return match ? match[1] : null;
  },
  insert(input, item, query) {
    const name = /\s/.test(item.username) ? `@"${item.username}" ` : `@${item.username} `;
    typeText(input, name, caret(input) - query.length - 1, caret(input));
  },
};

/** ":emoji:" inside a message editor, from two letters on; ":D" and "12:30" are left alone. @type {Strategy<import('./emoji.js').Emoji>} */
export const emojiStrategy = {
  match(input) {
    const match = input.value.slice(0, caret(input)).match(/(?:^|[^\p{L}\p{N}:]):([\p{L}\p{N}_+-]{2,32})$/u);
    return match ? match[1] : null;
  },
  insert(input, item, query) {
    const start = caret(input) - query.length - 1;
    typeText(input, emojiText(item, input.value.slice(0, start)), start, caret(input));
  },
};

/** Comma separated names (conversation participants, thread tags). @type {Strategy<MemberItem | TagItem>} */
export const nameListStrategy = {
  match(input) {
    const before = input.value.slice(0, caret(input));
    const fragment = before.slice(before.lastIndexOf(',') + 1).trimStart();
    return fragment.length >= 1 && fragment.length <= 50 ? fragment : null;
  },
  insert(input, item) {
    const before = input.value.slice(0, caret(input));
    const after = input.value.slice(caret(input));
    const head = before.slice(0, before.lastIndexOf(',') + 1);
    const rest = after.includes(',') ? after.slice(after.indexOf(',') + 1) : '';
    const value = `${head}${head ? ' ' : ''}${'name' in item ? item.name : item.username}, `;
    input.value = value + rest.trimStart();
    input.setSelectionRange(value.length, value.length);
  },
};

/** A single name: picking a suggestion replaces what was typed. @type {Strategy<MemberItem>} */
export const singleNameStrategy = {
  match(input) {
    const value = input.value.trim().replace(/^@/, '');
    return value.length >= 1 && value.length <= 50 ? value : null;
  },
  insert(input, item) {
    input.value = item.username;
    input.setSelectionRange(input.value.length, input.value.length);
  },
};

export function initNameFields() {
  const fields = /** @type {const} */ ([
    ['input[data-member-names]', 'mentions', nameListStrategy],
    ['input[data-member-name]', 'mentions', singleNameStrategy],
    ['input[data-tag-names]', 'tags', nameListStrategy],
  ]);
  for (const [selector, route, strategy] of fields) {
    $$(selector).forEach((input) => {
      if (input.memberSuggest || !settings.routes?.[route]) return;
      const suggest = new MemberSuggest(input, { ...strategy, route });
      input.memberSuggest = suggest;
      input.addEventListener('input', () => suggest.onInput());
      input.addEventListener('keydown', (event) => suggest.onKeydown(event));
    });
  }
}
