import { caret, debounce, errorMessage, fragment, need, phrase, request, setHtml, settings, targetOf, toast, typeText } from './dom.js';
import { EmojiPicker, emojiText, findEmoji } from './emoji.js';
import { scaledDown } from './scale.js';
import { MemberSuggest, emojiStrategy, mentionStrategy } from './suggest.js';

/**
 * Markdown composer: toolbar, keyboard shortcuts, server-rendered preview,
 * autosaved drafts, drag & drop / paste uploads, an emoji picker and
 * autocomplete for @mentions and :emoji:.
 * Without JavaScript the plain textarea still submits normally.
 */
/** @type {Record<string, [open: string, close: string, sample: string]>} */
const WRAPS = {
  bold: ['**', '**', 'posting.sample_bold'],
  italic: ['_', '_', 'posting.sample_italic'],
  strike: ['~~', '~~', 'posting.sample_text'],
};
/** With Ctrl or Command. @type {Record<string, string>} */
const SHORTCUTS = { b: 'bold', i: 'italic', k: 'link' };
/** The last part of the space for a message: from here on, the editor says how much is left. */
const NEARLY_FULL = 0.9;
/** Characters as people see them and the server counts them: an emoji is one, whatever it is made of. */
const segments = 'Segmenter' in Intl ? new Intl.Segmenter() : null;
/** @param {string} text */
const lengthOf = (text) => [...(segments?.segment(text) ?? text)].length;

export class Editor {
  /** @param {HTMLElement} root */
  constructor(root) {
    this.root = root;
    this.input = need('textarea[data-editor-input]', root);
    this.preview = need('[data-preview]', root);
    this.status = root.querySelector('[data-editor-status]');
    this.count = root.querySelector('[data-editor-count]');
    this.attachments = root.querySelector('[data-attachments]');
    this.form = root.closest('form');
    this.draftKey = root.dataset.draftKey || '';
    this.attachmentKey = this.form?.querySelector('input[name="attachment_key"]')?.value || '';
    this.titleInput = this.form?.querySelector('input[data-draft-title]') ?? null;
    this.uploading = 0;
    /** @type {{ submitter: HTMLElement | null } | null} */
    this.sendWhenUploaded = null;
    this.statusTimer = 0;
    /** @type {MemberSuggest | null} */
    this.mentions = null;
    /** @type {MemberSuggest | null} */
    this.emoji = null;
    root.editor = this;

    root.querySelectorAll('[data-md]').forEach((button) =>
      button.addEventListener('click', () => this.command(button.dataset.md ?? '')));
    root.querySelectorAll('[data-tab]').forEach((tab) =>
      tab.addEventListener('click', () => this.showTab(tab.dataset.tab ?? 'write')));

    this.input.addEventListener('keydown', (event) => this.onKeydown(event));
    this.input.addEventListener('input', () => {
      this.showSpaceSoon();
      this.saveDraftSoon();
      this.mentions?.onInput();
      this.emoji?.onInput();
    });
    this.titleInput?.addEventListener('input', () => this.saveDraftSoon());
    this.saveDraftSoon = debounce(() => this.saveDraft(), 1500);
    // Not with every letter: screen readers read it out.
    this.showSpaceSoon = debounce(() => this.showSpace(), 400);
    this.showSpace();

    const upload = root.querySelector('input[data-upload]');
    if (upload && this.attachmentKey) {
      upload.addEventListener('change', () => { this.upload([...(upload.files ?? [])]); upload.value = ''; });
      this.enableDrop();
      // Sent while a file is still on its way, a message would arrive without it: it waits.
      this.form?.addEventListener('submit', (event) => {
        if (this.uploading === 0) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        this.sendWhenUploaded = { submitter: event.submitter };
        this.setStatus(phrase('posting.waiting_for_upload'), { stay: true });
      }, { capture: true });
    }
    this.attachments?.addEventListener('click', (event) => {
      const target = targetOf(event);
      const chip = target?.closest('[data-file]');
      if (chip && target?.closest('[data-file-insert]')) this.insert(chip.dataset.file ?? '');
      else if (chip && target?.closest('[data-file-delete]')) this.deleteFile(chip);
    });
    // Forum posts can mention groups as well as members.
    /** @type {Record<string, string>} */
    const params = root.hasAttribute('data-group-mentions') ? { groups: '1' } : {};
    if (settings.routes?.mentions) this.mentions = new MemberSuggest(this.input, { ...mentionStrategy, params });
    if (settings.routes?.emoji) {
      this.emoji = new MemberSuggest(this.input, { ...emojiStrategy, find: (query) => findEmoji(query, 8), label: phrase('emoji.suggestions') });
      const button = root.querySelector('button[data-emoji-button]');
      if (button) new EmojiPicker(button, (emoji) => this.insert(emojiText(emoji, this.input.value.slice(0, caret(this.input)))));
    }
  }

  value() {
    return this.input.value;
  }

  clear() {
    this.input.value = '';
    this.showSpace();
    this.attachments?.replaceChildren();
    this.showTab('write');
  }

  focus() {
    this.input.focus();
    this.input.setSelectionRange(this.input.value.length, this.input.value.length);
  }

  /**
   * Writes text where the cursor is, in place of what is selected.
   * @param {string} text
   * @param {{ select?: [from: number, to: number] | null, quietly?: boolean }} [options] select: which part of it to select afterwards
   */
  insert(text, { select = null, quietly = false } = {}) {
    const { selectionStart: start, selectionEnd: end } = this.input;
    typeText(this.input, text, start, end, { quietly });
    if (select) this.input.setSelectionRange(start + select[0], start + select[1]);
  }

  /** Says how much still fits once the message is nearly as long as the board allows, or how much is too much. */
  showSpace() {
    const limit = Number(this.root.dataset.maxLength) || settings.maxMessage;
    if (!this.count || !limit) return;
    const left = this.input.value.length < limit * NEARLY_FULL ? limit : limit - lengthOf(this.input.value.trim());
    this.count.hidden = left > limit * (1 - NEARLY_FULL);
    if (this.count.hidden) return;
    this.count.textContent = phrase(left < 0 ? 'posting.characters_over' : 'posting.characters_left', { count: Math.abs(left) });
    this.count.classList.toggle('is-over', left < 0);
  }

  /** Appends a block (e.g. a quote) on its own paragraph at the end. @param {string} text */
  appendBlock(text) {
    const { length } = this.input.value.trimEnd();
    typeText(this.input, `${length > 0 ? '\n\n' : ''}${text.trim()}\n\n`, length, this.input.value.length);
    this.focus();
  }

  /** What a button of the toolbar does. @param {string} name */
  command(name) {
    const { selectionStart: start, selectionEnd: end, value } = this.input;
    const selected = value.slice(start, end);
    const multiline = selected.includes('\n');

    if (WRAPS[name]) {
      const [open, close, sample] = WRAPS[name];
      const text = selected || phrase(sample);
      this.insert(open + text + close, { select: [open.length, open.length + text.length] });
      return;
    }
    switch (name) {
      case 'link': {
        const text = selected || phrase('posting.sample_link');
        const markdown = `[${text}](https://)`;
        this.insert(markdown, { select: [text.length + 3, markdown.length - 1] });
        break;
      }
      case 'code':
        if (multiline || !selected) {
          const body = selected || phrase('posting.sample_code');
          this.insert(`\n\`\`\`\n${body}\n\`\`\`\n`, { select: [5, 5 + body.length] });
        } else {
          this.insert(`\`${selected}\``, { select: [1, 1 + selected.length] });
        }
        break;
      case 'quote':
      case 'list':
      case 'olist':
      case 'heading': {
        const prefix = { quote: '> ', list: '- ', olist: null, heading: '### ' }[name];
        const lines = (selected || '').split('\n');
        const text = lines.map((line, i) => (prefix ?? `${i + 1}. `) + line).join('\n');
        const lineStart = start === 0 || value[start - 1] === '\n' ? '' : '\n';
        this.insert(lineStart + text, { select: [lineStart.length + text.length, lineStart.length + text.length] });
        break;
      }
      case 'spoiler': {
        const text = selected || phrase('posting.sample_spoiler');
        if (multiline) this.insert(`[spoiler]\n${selected}\n[/spoiler]`);
        else this.insert(`||${text}||`, { select: [2, 2 + text.length] });
        break;
      }
      case 'mention':
        this.insert(start > 0 && !/\s/.test(value[start - 1]) ? ' @' : '@');
        this.mentions?.onInput();
        break;
    }
  }

  /** @param {KeyboardEvent} event */
  onKeydown(event) {
    if (this.mentions?.onKeydown(event) || this.emoji?.onKeydown(event)) return;
    const mod = event.ctrlKey || event.metaKey;
    if (mod && event.key === 'Enter') {
      event.preventDefault();
      this.form?.requestSubmit();
      return;
    }
    const command = mod ? SHORTCUTS[event.key.toLowerCase()] : undefined;
    if (command) {
      event.preventDefault();
      this.command(command);
    }
  }

  /** @param {string} tab */
  async showTab(tab) {
    this.root.querySelectorAll('[data-tab]').forEach((t) => t.setAttribute('aria-selected', String(t.dataset.tab === tab)));
    const previewing = tab === 'preview';
    this.input.hidden = previewing;
    this.preview.hidden = !previewing;
    if (!previewing || !settings.routes) return;

    if (!this.input.value.trim()) {
      this.preview.textContent = phrase('posting.nothing_to_preview');
      return;
    }
    this.preview.textContent = phrase('common.loading');
    try {
      const body = new FormData();
      body.set('message', this.input.value);
      body.set('attachment_key', this.attachmentKey);
      // A post being edited shows its own files as well.
      if (this.root.dataset.post) body.set('post_id', this.root.dataset.post);
      /** @type {{ html?: string }} */
      const data = await request(settings.routes.preview, { method: 'POST', body });
      setHtml(this.preview, data.html || '');
    } catch (error) {
      this.preview.textContent = errorMessage(error);
    }
  }

  async saveDraft() {
    if (!this.draftKey || !settings.routes?.draft) return;
    try {
      const body = new FormData();
      body.set('key', this.draftKey);
      body.set('message', this.input.value);
      if (this.titleInput) body.set('title', this.titleInput.value);
      // The draft keeps its files, so that they are there when it is continued.
      if (this.attachments?.querySelector('[data-file]')) body.set('attachment_key', this.attachmentKey);
      await request(settings.routes.draft, { method: 'POST', body });
      this.setStatus(phrase('posting.draft_saved'));
    } catch {
      /* Drafts are best effort. */
    }
  }

  /** @param {string} text */
  setStatus(text, { stay = false } = {}) {
    const { status } = this;
    if (!status) return;
    status.textContent = text;
    clearTimeout(this.statusTimer);
    if (!stay) this.statusTimer = setTimeout(() => { status.textContent = ''; }, 2500);
  }

  enableDrop() {
    /** @param {Event} event */
    const stop = (event) => { event.preventDefault(); event.stopPropagation(); };
    /** @type {const} */ (['dragenter', 'dragover']).forEach((type) => this.root.addEventListener(type, (event) => {
      if (event.dataTransfer?.types.includes('Files')) { stop(event); this.root.classList.add('is-dragging'); }
    }));
    /** @type {const} */ (['dragleave', 'drop']).forEach((type) => this.root.addEventListener(type, (event) => {
      stop(event);
      this.root.classList.remove('is-dragging');
      if (type === 'drop' && event.dataTransfer?.files.length) this.upload([...event.dataTransfer.files]);
    }));
    this.input.addEventListener('paste', (event) => {
      const files = [...(event.clipboardData?.files ?? [])].filter((f) => f.type.startsWith('image/'));
      if (files.length) { event.preventDefault(); this.upload(files); }
    });
  }

  /** @param {File[]} files */
  async upload(files) {
    const { routes } = settings;
    if (!routes) return;
    this.uploading += files.length;
    for (const file of files) {
      const chip = document.createElement('span');
      chip.className = 'attachment-chip is-uploading';
      chip.textContent = `${phrase('posting.uploading')} ${file.name}`;
      this.attachments?.append(chip);

      const body = new FormData();
      body.set('attachment_key', this.attachmentKey);
      try {
        body.set('file', await scaledDown(file, settings.maxImageSide ?? 0));
        /** @type {{ html: string, filename: string, markdown: string, is_image: boolean }} */
        const data = await request(routes.upload, { method: 'POST', body });
        chip.replaceWith(fragment(data.html));
        if (!this.sendWhenUploaded) this.setStatus(phrase('posting.uploaded', { name: data.filename }));
        if (data.is_image) {
          // Whoever writes in another field meanwhile, such as the title, stays there.
          const field = document.activeElement;
          this.insert(`\n${data.markdown}\n`, { quietly: field !== this.input && field?.matches('textarea, input:not([type=file])') === true });
        } else this.saveDraftSoon();
      } catch (error) {
        chip.remove();
        toast(errorMessage(error), 'error');
        // Without the file, the author decides whether the message goes out.
        this.sendWhenUploaded = null;
        this.setStatus('');
      }
      this.uploading -= 1;
    }
    if (this.uploading === 0 && this.sendWhenUploaded) {
      const { submitter } = this.sendWhenUploaded;
      this.sendWhenUploaded = null;
      this.form?.requestSubmit(submitter);
    }
  }

  /** Deletes a file that is not in a post yet, and takes it out of the text. @param {HTMLElement} chip */
  async deleteFile(chip) {
    try {
      await request(chip.dataset.deleteUrl ?? '', { method: 'POST' });
      if (chip.dataset.file) this.input.value = this.input.value.replaceAll(chip.dataset.file, '');
      chip.remove();
      this.saveDraftSoon();
      this.input.focus();
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  }
}

/** Brings the editors in a part of the page to life. @param {ParentNode} [root] */
export function initEditors(root = document) {
  root.querySelectorAll('[data-editor]').forEach((element) => element.editor ?? new Editor(element));
}

