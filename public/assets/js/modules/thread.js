import { $, errorMessage, fragment, need, on, phrase, press, request, scrollBehavior, setHtml, switchIcon, toast, whileVisible } from './dom.js';
import { initEditors } from './editor.js';

/**
 * Posts to add to the page: their markup, and the id of the last one.
 * @typedef {{ html?: string, last_id?: number, unread?: number }} NewPosts
 */

/**
 * Thread page enhancements: AJAX replies, quoting, inline editing,
 * reactions, watching and live updates. Every action also works as a
 * plain form submission without JavaScript.
 */
export function initThread() {
  const list = $('[data-post-list]');
  if (!list) return;
  const replyForm = $('form[data-quick-reply]');
  const replyEditor = () => replyForm?.querySelector('[data-editor]')?.editor;

  // Saved replies go in where the cursor is; without JavaScript the link opens the thread with it in the reply box.
  on('click', '[data-saved-reply]', async (event, link) => {
    const editor = replyEditor();
    if (!editor) return;
    event.preventDefault();
    try {
      /** @type {{ text?: string }} */
      const data = await request(link.dataset.savedReply ?? '');
      editor.insert(String(data.text ?? ''));
      link.closest('details')?.removeAttribute('open');
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Quick reply
  replyForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = need('button[type="submit"]', replyForm);
    button.disabled = true;
    try {
      const body = new FormData(replyForm);
      // The server sends every post after this page's last one (also replies others
      // wrote meanwhile), or, from an earlier page, where the reply is.
      body.set('after', list.dataset.lastPost || '0');
      body.set('last_page', list.dataset.liveUpdates ? '1' : '0');
      /** @type {NewPosts & { redirect?: string, post_id: number, message: string }} */
      const data = await request(replyForm.action, { method: 'POST', body });
      replyEditor()?.clear();
      if (data.redirect) {
        window.location.assign(data.redirect);
        return;
      }
      if (data.html) {
        const added = appendPosts(list, data);
        // Replies the live bar offered are on the page now.
        const bar = $('[data-live-bar]');
        if (bar) bar.hidden = true;
        const own = list.querySelector(`[data-post="${data.post_id}"]`) ?? added.at(-1);
        own?.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
        // Keyboard and screen reader users continue from their own reply, not from the top of the page.
        focusPost(own);
      }
      toast(data.message);
    } catch (error) {
      toast(errorMessage(error), 'error');
    } finally {
      button.disabled = false;
    }
  });

  // Quote into the reply editor
  on('click', 'a[data-quote]', async (event, link) => {
    const editor = replyEditor();
    if (!editor) return;
    event.preventDefault();
    try {
      /** @type {{ markdown: string }} */
      const data = await request(link.href);
      editor.appendBlock(data.markdown);
      replyForm?.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Inline editing
  on('click', 'a[data-inline-edit]', async (event, link) => {
    event.preventDefault();
    const post = link.closest('[data-post]');
    const body = post?.querySelector('[data-post-body]');
    if (!post || !body || post.querySelector('[data-edit-form]')) return;
    try {
      const html = await request(link.href, { as: 'html' });
      const original = [...body.childNodes];
      setHtml(body, html);
      body.classList.remove('message-body');
      initEditors(body);
      const form = need('form[data-edit-form]', body);
      const restore = () => { body.replaceChildren(...original); body.classList.add('message-body'); link.focus(); };
      form.querySelector('[data-edit-cancel]')?.addEventListener('click', (e) => { e.preventDefault(); restore(); });
      form.addEventListener('submit', async (submitEvent) => {
        submitEvent.preventDefault();
        try {
          /** @type {{ html: string, title?: string | null, message: string }} */
          const data = await request(form.action, { method: 'POST', body: new FormData(form) });
          const updated = need('[data-post]', fragment(data.html));
          post.replaceWith(updated);
          initEditors(updated);
          // Focus returns to where editing started; the old link left with the old post.
          (updated.querySelector('[data-inline-edit]') ?? updated.querySelector('a, button'))?.focus();
          const title = $('[data-thread-title]');
          if (title?.lastChild && data.title && post.querySelector('[data-edit-form] input[name="title"]')) {
            title.lastChild.textContent = ` ${data.title}`;
          }
          toast(data.message);
        } catch (error) {
          toast(errorMessage(error), 'error');
        }
      });
      form.querySelector('textarea')?.focus();
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Reactions
  on('submit', 'form[data-react-form]', async (event, form) => {
    event.preventDefault();
    const post = form.closest('[data-post]');
    if (!post) return;
    const popover = form.closest('[popover]');
    try {
      /** @type {{ html: string, reaction_id: number | null }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form) });
      setHtml(need('[data-reaction-summary]', post), data.html);
      const trigger = need('[data-react-trigger]', post);
      const chosen = data.reaction_id
        ? form.closest('.reaction-picker')?.querySelector(`input[name="reaction_id"][value="${data.reaction_id}"]`)?.closest('form')?.querySelector('button')
        : null;
      post.querySelectorAll('.reaction-picker button').forEach((b) => {
        b.classList.toggle('is-selected', b === chosen);
        b.setAttribute('aria-pressed', String(b === chosen));
      });
      trigger.classList.toggle('is-active', Boolean(chosen));
      need('[data-react-default]', trigger).hidden = Boolean(chosen);
      need('[data-react-current]', trigger).hidden = !chosen;
      if (chosen) {
        need('[data-react-emoji]', trigger).textContent = chosen.textContent.trim();
        need('[data-react-title]', trigger).textContent = chosen.title;
      }
      popover?.hidePopover();
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Watch toggle
  on('submit', 'form[data-watch-form]', async (event, form) => {
    event.preventDefault();
    try {
      /** @type {{ watching: boolean, message: string }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form) });
      const button = need('button', form);
      press(button, data.watching);
      need('[data-watch-label]', form).textContent = (data.watching ? button.dataset.labelOn : button.dataset.labelOff) ?? '';
      toast(data.message);
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Bookmarks toggle in place; the icon switches between the two sprite symbols.
  on('submit', 'form[data-bookmark-form]', async (event, form) => {
    event.preventDefault();
    try {
      /** @type {{ bookmarked: boolean, message: string }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form) });
      const button = need('button', form);
      press(button, data.bookmarked);
      need('[data-bookmark-label]', form).textContent = (data.bookmarked ? button.dataset.labelOn : button.dataset.labelOff) ?? '';
      switchIcon(button, data.bookmarked ? 'bookmark-check' : 'bookmark');
      toast(data.message);
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  // Helpful votes on replies in question threads: the count updates in place.
  on('submit', 'form[data-helpful-form]', async (event, form) => {
    event.preventDefault();
    try {
      /** @type {{ voted: boolean, count: number }} */
      const data = await request(form.action, { method: 'POST', body: new FormData(form) });
      press(need('button', form), data.voted);
      need('input[name="helpful"]', form).value = data.voted ? '0' : '1';
      const count = need('[data-helpful-count]', form);
      count.textContent = data.count > 0 ? String(data.count) : '';
      count.hidden = data.count === 0;
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  initLiveUpdates(list);
}

/**
 * Moves focus to a post without scrolling again; the post is focusable from
 * script only, so it does not become a tab stop.
 * @param {HTMLElement | null | undefined} post
 */
function focusPost(post) {
  if (!post) return;
  if (!post.hasAttribute('tabindex')) post.setAttribute('tabindex', '-1');
  post.focus({ preventScroll: true });
}

/**
 * Adds the posts of an answer to the end of the page, except those that another answer brought already.
 * @param {HTMLElement} list
 * @param {NewPosts} data
 */
function appendPosts(list, data) {
  const nodes = fragment(data.html ?? '');
  const posts = () => [...nodes.children].filter((node) => node instanceof HTMLElement);
  for (const post of posts()) {
    if (list.querySelector(`[data-post="${CSS.escape(post.dataset.post ?? '')}"]`)) post.remove();
  }
  const added = posts();
  list.append(nodes);
  added.forEach((post) => initEditors(post));
  list.dataset.lastPost = String(Math.max(Number(list.dataset.lastPost) || 0, Number(data.last_id) || 0));
  if (data.unread !== undefined) {
    document.dispatchEvent(new CustomEvent('inferno:unread', { detail: { conversations: data.unread } }));
  }
  return added;
}

/**
 * Polls for replies posted since the page loaded (only on the last page,
 * only while the tab is visible) and offers to show them inline. In a
 * conversation they appear by themselves while its end is on the screen.
 * @param {HTMLElement} list
 */
function initLiveUpdates(list) {
  const url = list.dataset.liveUpdates;
  const bar = $('[data-live-bar]');
  if (!url || !bar) return;
  const label = need('[data-live-label]', bar);
  const status = $('[data-live-status]');
  const follows = list.hasAttribute('data-live-follow');
  let announced = 0;

  /** @param {boolean} render @returns {Promise<NewPosts & { count: number }>} */
  const ask = (render) => request(`${url}?after=${encodeURIComponent(list.dataset.lastPost || '0')}${render ? '&render=1' : ''}`);
  const endInView = () => {
    const { bottom } = list.getBoundingClientRect();
    return bottom > 0 && bottom <= window.innerHeight;
  };
  /** @param {number} count */
  const announce = (count) => {
    // Announced once per new count, not on every poll.
    if (status && count !== announced) {
      status.textContent = phrase(follows ? 'conversations.new_messages_status' : 'forum.new_replies_status', { count });
      announced = count;
    }
  };

  /**
   * The messages move up and the reply box stays where it is. When nobody
   * is writing in it, that ends where it would hide the start of what is new.
   */
  const follow = async () => {
    const box = $('[data-quick-reply]');
    const before = box?.getBoundingClientRect().top ?? 0;
    const added = appendPosts(list, await ask(true));
    if (added.length === 0) return;
    if (box) {
      const grown = box.getBoundingClientRect().top - before;
      const header = $('.app-header')?.offsetHeight ?? 0;
      const room = box.contains(document.activeElement) ? grown : added[0].getBoundingClientRect().top - header - 16;
      window.scrollBy({ top: Math.max(0, Math.min(grown, room)), behavior: 'instant' });
    }
    bar.hidden = true;
    announced = 0;
    announce(added.length);
  };

  const check = async () => {
    try {
      const { count } = await ask(false);
      if (count === 0) return;
      if (follows && endInView()) {
        await follow();
        return;
      }
      label.textContent = phrase(follows ? 'conversations.new_messages' : 'forum.new_replies_available', { count });
      bar.hidden = false;
      announce(count);
    } catch { /* transient */ }
  };

  need('[data-live-load]', bar).addEventListener('click', async () => {
    try {
      const data = await ask(true);
      const [first] = data.html ? appendPosts(list, data) : [];
      if (first) {
        first.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
        focusPost(first);
      }
      bar.hidden = true;
      announced = 0;
      if (status) status.textContent = '';
    } catch (error) {
      toast(errorMessage(error), 'error');
    }
  });

  whileVisible(check, (Number(list.dataset.liveSeconds) || 25) * 1000);
}
