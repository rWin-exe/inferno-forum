import { $, $$, errorMessage, icon, need, on, phrase, request, scrollBehavior, toast } from './dom.js';

/**
 * Collecting quotes across the pages of a thread, and quoting a selection.
 *
 * "Add to quote" collects a whole post; selecting text in a post offers to
 * quote just that passage, at once or for later. The collection is kept per
 * thread in localStorage, so it survives page changes and is shared between
 * tabs; where storage is blocked it lasts for the page. When the member
 * inserts it, the server builds every quote the way it builds a single one,
 * from the posts as they are then, and leaves out those the member can no
 * longer see.
 *
 * A passage is turned back into Markdown from the selected part of the
 * rendered post, so emphasis, links, code, lists and spoilers survive, and
 * characters that would read as formatting are escaped. Text selected inside
 * a quote is credited to the post it was quoted from, not to the post quoting
 * it. Quotes within a selection are left out, as when quoting a whole post.
 */

const MAX_COLLECTED = 30; // PostController::MAX_QUOTES
const MAX_PASSAGE = 10000; // PostController::MAX_PASSAGE

/**
 * What can be quoted: a post, or a passage of it, perhaps from the post it quotes.
 * @typedef {{ post: number, text?: string, quote?: number, name?: string }} Item
 */

export function initQuotes() {
  const bar = $('[data-multi-quote]');
  const form = $('[data-quick-reply]');
  const list = $('[data-post-list]');
  if (!bar || !form || !list) return;

  const collection = new Collection(`inferno:quotes:${bar.dataset.thread}`);
  const count = need('[data-multi-quote-count]', bar);
  const status = $('[data-multi-quote-status]');
  const announce = () => {
    if (status) status.textContent = phrase('posting.quotes_collected', { count: collection.items.length });
  };

  const sync = () => {
    const total = collection.items.length;
    bar.hidden = total === 0;
    count.textContent = phrase('posting.quotes_collected', { count: total });
    for (const button of $$('[data-multi-quote-toggle]', list)) {
      const collected = collection.has(Number(button.dataset.multiQuoteToggle));
      button.setAttribute('aria-pressed', String(collected));
      button.classList.toggle('is-active', collected);
    }
  };

  const actions = {
    /** @param {Item} item */
    add(item) {
      if (collection.items.length >= MAX_COLLECTED) {
        toast(phrase('posting.quotes_full', { max: MAX_COLLECTED }), 'error');
        return;
      }
      collection.add(item);
      sync();
      announce();
    },
    /** The Markdown of each item, built by the server; null for what can no longer be quoted. @param {Item[]} items @returns {Promise<(string | null)[]>} */
    async build(items) {
      /** @type {{ quotes?: (string | null)[] }} */
      const data = await request(bar.dataset.url ?? '', { method: 'POST', body: { quotes: items } });
      return data.quotes ?? [];
    },
    /** @param {string[]} parts */
    insert(parts) {
      const editor = form.querySelector('[data-editor]')?.editor;
      if (!editor || parts.length === 0) return;
      editor.appendBlock(parts.join('\n'));
      form.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
    },
  };

  on('click', '[data-multi-quote-toggle]', (event, button) => {
    const id = Number(button.dataset.multiQuoteToggle);
    if (!collection.has(id)) {
      actions.add({ post: id });
      return;
    }
    collection.remove(id);
    sync();
    announce();
  });

  bar.querySelector('[data-multi-quote-clear]')?.addEventListener('click', () => {
    collection.clear();
    sync();
    announce();
  });

  const insertButton = bar.querySelector('button[data-multi-quote-insert]');
  insertButton?.addEventListener('click', async () => {
    const items = collection.sorted();
    if (items.length === 0) return;
    insertButton.disabled = true;
    try {
      const parts = (await actions.build(items)).flatMap((quote) => (quote ? [quote] : []));
      actions.insert(parts);
      collection.clear();
      sync();
      if (parts.length < items.length) toast(phrase('posting.quotes_missing', { count: items.length - parts.length }), 'error');
    } catch (error) {
      toast(errorMessage(error), 'error');
    } finally {
      insertButton.disabled = false;
    }
  });

  // Another tab collected or inserted quotes for this thread.
  window.addEventListener('storage', (event) => {
    if (event.key !== collection.key) return;
    collection.load();
    sync();
  });
  // A new reply or an edited post comes in as new markup: show whether it is collected.
  new MutationObserver(sync).observe(list, { childList: true });

  initSelection(list, actions);
  sync();
}

/** The quotes collected for one thread: {post} for a whole post, with text for a passage. */
class Collection {
  /** @param {string} key */
  constructor(key) {
    this.key = key;
    /** @type {Item[]} */
    this.items = [];
    this.load();
  }

  load() {
    try {
      const stored = JSON.parse(localStorage.getItem(this.key) ?? '[]');
      this.items = Array.isArray(stored) ? stored.filter(isItem).slice(0, MAX_COLLECTED) : [];
    } catch {
      this.items = [];
    }
  }

  /** Whether the whole post is collected. @param {number} post */
  has(post) {
    return this.items.some((item) => item.post === post && item.text === undefined);
  }

  /** @param {Item} item */
  add(item) {
    /** @param {Item} other */
    const same = (other) => other.post === item.post && other.text === item.text && other.quote === item.quote;
    if (!this.items.some(same)) this.items.push(item);
    this.save();
  }

  /** Takes the whole post out again; passages of it stay. @param {number} post */
  remove(post) {
    this.items = this.items.filter((item) => item.post !== post || item.text !== undefined);
    this.save();
  }

  clear() {
    this.items = [];
    this.save();
  }

  /** In thread order; passages of one post in the order they were collected. */
  sorted() {
    return this.items.toSorted((a, b) => a.post - b.post);
  }

  save() {
    try {
      if (this.items.length > 0) localStorage.setItem(this.key, JSON.stringify(this.items));
      else localStorage.removeItem(this.key);
    } catch {
      // Storage blocked or full: the collection lasts for this page.
    }
  }
}

/** Whether something from the browser's storage can be quoted. @param {any} item @returns {item is Item} */
function isItem(item) {
  return item !== null && typeof item === 'object'
    && Number.isSafeInteger(item.post) && item.post > 0
    && (item.text === undefined || (typeof item.text === 'string' && item.text.length <= MAX_PASSAGE))
    && (item.quote === undefined || (Number.isSafeInteger(item.quote) && item.quote >= 0))
    && (item.name === undefined || typeof item.name === 'string');
}

/**
 * Selecting text in one post offers to quote it at once or to collect it.
 * The buttons appear below the end of the selection, clear of the menu that
 * phones show above it; the selection stays while they are pressed.
 * @param {HTMLElement} list
 * @param {{ add(item: Item): void, build(items: Item[]): Promise<(string | null)[]>, insert(parts: string[]): void }} actions
 */
function initSelection(list, actions) {
  const toolbar = document.createElement('div');
  toolbar.className = 'quote-selection';
  toolbar.setAttribute('role', 'toolbar');
  toolbar.setAttribute('aria-label', phrase('posting.quote_selection'));
  toolbar.hidden = true;
  const quoteButton = toolButton('quote', phrase('posting.quote'));
  const collectButton = toolButton('quote-plus', phrase('posting.multi_quote'));
  toolbar.append(quoteButton, collectButton);
  // In the main landmark, with the posts, so that it is found among them.
  (list.closest('main') ?? document.body).append(toolbar);

  /** @type {Item | null} */
  let pending = null;
  let timer = 0;
  const hide = () => {
    toolbar.hidden = true;
    pending = null;
  };
  // The selection as it is when a button is pressed, which may have changed
  // since the buttons appeared; the last one found if it has gone since.
  const take = () => {
    clearTimeout(timer);
    const selection = document.getSelection();
    const item = selection && !selection.isCollapsed ? selectedPassage(list)?.item ?? null : pending;
    hide();
    selection?.removeAllRanges();
    return item;
  };

  document.addEventListener('selectionchange', () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      const found = selectedPassage(list);
      if (!found) {
        hide();
        return;
      }
      pending = found.item;
      toolbar.hidden = false;
      place(toolbar, found.rect);
    }, 180);
  });
  for (const type of ['pointerdown', 'mousedown']) toolbar.addEventListener(type, (event) => event.preventDefault());
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !toolbar.hidden) hide();
  });

  quoteButton.addEventListener('click', async () => {
    const item = take();
    if (!item) return;
    try {
      const [quote] = await actions.build([item]);
      if (quote) actions.insert([quote]);
      else toast(phrase('posting.quote_unavailable'), 'error');
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });
  collectButton.addEventListener('click', () => {
    const item = take();
    if (item) actions.add(item);
  });
}

/** @param {string} name @param {string} label */
function toolButton(name, label) {
  const button = document.createElement('button');
  button.type = 'button';
  button.append(icon(name), document.createTextNode(label));
  return button;
}

/** @param {HTMLElement} toolbar @param {DOMRect} rect */
function place(toolbar, rect) {
  const width = toolbar.offsetWidth;
  const viewport = document.documentElement.clientWidth;
  const left = Math.max(8, Math.min(rect.left + rect.width / 2 - width / 2, viewport - width - 8));
  toolbar.style.left = `${left + window.scrollX}px`;
  toolbar.style.top = `${rect.bottom + window.scrollY + 8}px`;
}

/** @param {Node} node */
const elementOf = (node) => (node instanceof Element ? node : node.parentElement);

/**
 * The passage selected in one post of the list, as an item to quote, with
 * where the selection ends; null unless the selection lies in one post.
 * @param {HTMLElement} list
 */
function selectedPassage(list) {
  const selection = document.getSelection();
  if (!selection || selection.isCollapsed || selection.rangeCount !== 1) return null;
  const range = selection.getRangeAt(0);
  const body = elementOf(range.startContainer)?.closest('[data-post-body]');
  if (!body || elementOf(range.endContainer)?.closest('[data-post-body]') !== body || !list.contains(body)) return null;
  if (body.querySelector('[data-edit-form]')) return null;
  const post = Number(body.closest('[data-post]')?.dataset.post);
  if (!Number.isSafeInteger(post) || post <= 0) return null;

  // Inside a quote, the passage belongs to the post it was quoted from.
  let root = body;
  /** @type {Item} */
  let item = { post };
  const quote = elementOf(range.commonAncestorContainer)?.closest('blockquote.quote');
  if (quote && body.contains(quote)) {
    const quoted = quote.querySelector(':scope > .quote__body');
    if (!quoted || (!quoted.contains(range.startContainer) && !quoted.contains(range.endContainer))) return null;
    root = quoted;
    item = { post, quote: Number(quote.dataset.postId) || 0, name: quote.querySelector(':scope > .quote__source')?.textContent.trim() ?? '' };
  }
  const clamped = range.cloneRange();
  if (!root.contains(range.startContainer)) clamped.setStart(root, 0);
  if (!root.contains(range.endContainer)) clamped.setEnd(root, root.childNodes.length);

  const text = passageMarkdown(clamped, root);
  if (text === '') return null;
  const rects = range.getClientRects();
  return { item: { ...item, text }, rect: rects.length > 0 ? rects[rects.length - 1] : range.getBoundingClientRect() };
}

// Formatting that can enclose a whole selection; it is not part of the selected contents.
const AROUND = new Set(['strong', 'b', 'em', 'i', 'del', 's', 'code', 'pre', 'a']);

/** Markdown for the part of a rendered post that the range covers. @param {Range} range @param {Element} root */
export function passageMarkdown(range, root) {
  /** @type {Node} */
  let content = range.cloneContents();
  for (let element = elementOf(range.commonAncestorContainer); element && element !== root; element = element.parentElement) {
    if (!AROUND.has(element.localName) && !element.matches('.spoiler-inline')) continue;
    const shell = element.cloneNode(false);
    shell.appendChild(content);
    content = shell;
  }
  const box = document.createElement('div');
  box.append(content);
  return limit(blocksOf(box));
}

/** @param {string[]} blocks */
function limit(blocks) {
  let text = '';
  for (const block of blocks) {
    const next = text === '' ? block : `${text}\n\n${block}`;
    if (next.length > MAX_PASSAGE) return text === '' ? block.slice(0, MAX_PASSAGE) : text;
    text = next;
  }
  return text;
}

// Never part of a quote: controls, hidden text, and media players added in the browser.
const SKIP = 'button, input, select, textarea, script, style, template, iframe, svg, audio, video, canvas, summary, .quote__source, .embed__card, .visually-hidden, [aria-hidden="true"], [hidden]';
const BLOCKS = new Set(['p', 'div', 'ul', 'ol', 'li', 'pre', 'blockquote', 'table', 'hr', 'details', 'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'section']);

/** @param {Element} element */
const isBlock = (element) => BLOCKS.has(element.localName);

/** The Markdown blocks (paragraphs, lists, code, ...) of an element's children. @param {Element} element @returns {string[]} */
function blocksOf(element) {
  /** @type {string[]} */
  const blocks = [];
  let inline = '';
  const flush = () => {
    const text = escapeStarts(tidy(inline));
    if (text !== '') blocks.push(text);
    inline = '';
  };
  for (const child of element.childNodes) {
    if (child instanceof Text) {
      inline += escapeText(collapse(child.data));
    } else if (child instanceof HTMLElement && !child.matches(SKIP)) {
      if (isBlock(child)) {
        flush();
        blocks.push(...block(child));
      } else {
        inline += inlineOf(child);
      }
    }
  }
  flush();
  return blocks;
}

/** @param {HTMLElement} element @returns {string[]} */
function block(element) {
  const name = element.localName;
  if (element.matches('blockquote.quote')) return [];
  if (name === 'pre') return [fenced(element)];
  if (/^h[1-6]$/.test(name)) {
    const text = tidy(childrenInline(element)).replace(/\n/g, ' ');
    // Posts render a heading of level n as h(n + 2); articles move theirs up and say which level it was.
    return text !== '' ? [`${'#'.repeat(Math.max(1, Number(element.dataset.level) || Number(name[1]) - 2))} ${text}`] : [];
  }
  if (name === 'ul' || name === 'ol') {
    const text = list(element);
    return text !== '' ? [text] : [];
  }
  if (name === 'blockquote') {
    const inner = blocksOf(element);
    return inner.length > 0 ? [inner.map((b) => b.split('\n').map((line) => (line === '' ? '>' : `> ${line}`)).join('\n')).join('\n>\n')] : [];
  }
  if (name === 'table') {
    const text = table(element);
    return text !== '' ? [text] : [];
  }
  if (name === 'hr') return ['---'];
  if (name === 'details' && element.matches('.spoiler')) {
    const inner = blocksOf(element.querySelector(':scope > .spoiler__body') ?? element);
    if (inner.length === 0) return [];
    const title = (element.querySelector(':scope > summary')?.textContent ?? '').replace(/["\]\n]/g, '').trim();
    const open = title !== '' && title !== 'Spoiler' ? `[spoiler="${title}"]` : '[spoiler]';
    return [`${open}\n${inner.join('\n\n')}\n[/spoiler]`];
  }
  if ((name === 'figure' && element.matches('.embed')) || element.matches('.link-card')) {
    const href = element.querySelector('a[href]')?.href ?? '';
    return /^https?:/i.test(href) ? [`<${href}>`] : [];
  }
  return blocksOf(element);
}

/** @param {HTMLElement} pre */
function fenced(pre) {
  const code = pre.querySelector('code') ?? pre;
  const text = code.textContent.replace(/\n$/, '');
  const lang = /^[\w+#.-]{1,30}$/.test(code.dataset.lang ?? '') ? code.dataset.lang : '';
  const fence = '`'.repeat(Math.max(3, ...(text.match(/`{3,}/g) ?? []).map((run) => run.length + 1)));
  return `${fence}${lang}\n${text}\n${fence}`;
}

/** @param {Element} element @returns {string} */
function list(element) {
  const ordered = element.localName === 'ol';
  let number = ordered ? Number.parseInt(element.getAttribute('start') ?? '1', 10) || 1 : 0;
  const items = [];
  for (const item of element.children) {
    if (item.localName !== 'li') continue;
    let marker = ordered ? `${number++}. ` : '- ';
    const box = item.querySelector(':scope > input[type="checkbox"], :scope > label > input[type="checkbox"], :scope > p:first-child > label > input[type="checkbox"]');
    const inner = blocksOf(item);
    if (inner.length === 0) continue;
    const indent = ' '.repeat(marker.length);
    if (box) marker += box.hasAttribute('checked') ? '[x] ' : '[ ] ';
    // A list whose items hold paragraphs keeps them apart.
    const lines = inner.join(item.querySelector(':scope > p') ? '\n\n' : '\n').split('\n');
    items.push(lines.map((line, i) => (i === 0 ? marker + line : line === '' ? '' : indent + line)).join('\n'));
  }
  return items.join('\n');
}

/** @param {Element} element */
function table(element) {
  const rows = [...element.querySelectorAll('tr')]
    .map((row) => [...row.children].filter((cell) => cell.localName === 'td' || cell.localName === 'th')
      .map((cell) => tidy(childrenInline(cell)).replace(/\n/g, ' ').replace(/\|/g, '\\|')))
    .filter((cells) => cells.length > 0);
  if (rows.length === 0) return '';
  const width = Math.max(...rows.map((cells) => cells.length));
  /** @param {string[]} cells */
  const line = (cells) => `| ${Array.from({ length: width }, (_, i) => cells[i] ?? '').join(' | ')} |`;
  return [line(rows[0]), line(Array(width).fill('---')), ...rows.slice(1).map(line)].join('\n');
}

/** @param {Element} element @returns {string} */
function childrenInline(element) {
  let text = '';
  for (const child of element.childNodes) {
    if (child instanceof Text) text += escapeText(collapse(child.data));
    else if (child instanceof HTMLElement && !child.matches(SKIP)) text += isBlock(child) ? ` ${childrenInline(child)} ` : inlineOf(child);
  }
  return text;
}

/** @param {HTMLElement} element */
function inlineOf(element) {
  const name = element.localName;
  if (name === 'br') return '\n';
  if (element.matches('.ext-image')) {
    const src = element.dataset.image ?? '';
    return /^https?:/i.test(src) ? `![${escapeText(element.dataset.imageAlt ?? '')}](${destination(src)})` : '';
  }
  // One of the board's own emoji: its name shows it again.
  if (name === 'img' && element.dataset.emoji) return `:${element.dataset.emoji}:`;
  if (element instanceof HTMLImageElement) return image(element);
  if (element.matches('.mention')) return mention(element.textContent.trim());
  if (name === 'code') return codeSpan(collapse(element.textContent));
  if (name === 'a') return link(element);
  if (element.matches('.spoiler-inline')) return wrap('||', childrenInline(element));
  if (name === 'strong' || name === 'b') return wrap('**', childrenInline(element));
  if (name === 'em' || name === 'i') return wrap('*', childrenInline(element));
  if (name === 'del' || name === 's') return wrap('~~', childrenInline(element));
  return childrenInline(element);
}

/** Images from other sites keep their address; the board's own (attachments, proxied copies) do not travel. @param {HTMLImageElement} element */
function image(element) {
  const src = element.getAttribute('src') ?? '';
  let url;
  try {
    url = new URL(src, document.baseURI);
  } catch {
    return '';
  }
  return /^https?:$/.test(url.protocol) && url.origin !== window.location.origin ? `![${escapeText(element.alt ?? '')}](${destination(url.href)})` : '';
}

/** @param {Element} element */
function link(element) {
  if (element.classList.contains('attachment')) return '';
  const label = childrenInline(element);
  let url;
  try {
    url = new URL(element.getAttribute('href') ?? '', document.baseURI);
  } catch {
    return label;
  }
  if (!['http:', 'https:', 'mailto:'].includes(url.protocol)) return label;
  const text = element.textContent.trim();
  if (text === element.getAttribute('href') || text === url.href) return `<${url.href}>`;
  return label.trim() !== '' ? `[${label}](${destination(url.href)})` : '';
}

/** Writes a mention, with quotation marks around a name that the short form would cut off. @param {string} text */
function mention(text) {
  const name = text.replace(/^@/, '').replace(/"/g, '').trim();
  if (name === '') return '';
  return /^[\p{L}\p{N}][\p{L}\p{M}\p{N}_.-]*$/u.test(name) && !/[._-]$/.test(name) ? `@${name}` : `@"${name}"`;
}

/** @param {string} text */
function codeSpan(text) {
  if (text === '') return '';
  const fence = '`'.repeat(Math.max(0, ...(text.match(/`+/g) ?? []).map((run) => run.length)) + 1);
  const pad = text.startsWith('`') || text.endsWith('`') ? ' ' : '';
  return `${fence}${pad}${text}${pad}${fence}`;
}

/** Wraps text in a marker, keeping the spaces around it outside. @param {string} marker @param {string} text */
function wrap(marker, text) {
  const [, before, core, after] = text.match(/^(\s*)([\s\S]*?)(\s*)$/) ?? ['', '', text, ''];
  return core === '' ? text : `${before}${marker}${core}${marker}${after}`;
}

/** An address as a link destination: parentheses and backslashes escaped, spaces and angle brackets encoded. @param {string} url */
const destination = (url) => url
  .replace(/[\\()]/g, '\\$&')
  .replace(/[<>\s]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase().padStart(2, '0')}`);
/** @param {string} text */
const collapse = (text) => text.replace(/[\t\n\r\f ]+/g, ' ');
/** @param {string} text */
const tidy = (text) => text.split('\n').map((line) => line.replace(/ {2,}/g, ' ').trim()).join('\n').replace(/\n{3,}/g, '\n\n').trim();

/**
 * Characters that would read as formatting. Tildes and bars only count in
 * pairs, "<" only before an address, and ":" only before an emoji name.
 * @param {string} text
 */
const escapeText = (text) => text.replace(
  /[\\`*_[\]]|~(?=~)|\|(?=\|)|<(?=(?:[hH][tT][tT][pP][sS]?|[mM][aA][iI][lL][tT][oO]):)|:(?=(?=[a-z0-9_+-]*[a-z])[a-z0-9_+-]{1,32}:)/g,
  '\\$&',
);

/** Line starts that would make a heading, quote, list or rule. @param {string} text */
const escapeStarts = (text) => text.split('\n')
  .map((line) => line.replace(/^[#>+=-]/, '\\$&').replace(/^(\d{1,9})([.)])/, '$1\\$2'))
  .join('\n');
