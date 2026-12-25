import { $$, icon, phrase } from './dom.js';

/**
 * Media embeds with consent. Posts keep a plain link to the video or audio;
 * here it gets a card that says which provider would be contacted. Only a
 * click loads the player, from the provider's privacy-enhanced host. Where
 * the board serves a video's preview frame, the card sits below it. A
 * visitor may choose to always load one provider; that choice stays in
 * this browser and is never sent to the board.
 *
 * The board marks only links to sites it offers (EmbedSites). An id is what
 * it made of the link: "channel/name" on Twitch, "server/video" on PeerTube,
 * and "video/key" for a video on Vimeo that only people with its link can see.
 */
/** As Twitch writes a time. @param {number} seconds */
const time = (seconds) => `${Math.floor(seconds / 3600)}h${Math.floor((seconds % 3600) / 60)}m${seconds % 60}s`;
/**
 * @typedef {object} Provider
 * @property {string | ((id: string) => string)} name
 * @property {string | ((id: string) => string)} host
 * @property {(id: string) => boolean} valid
 * @property {(id: string, start: number, play: boolean) => string} src
 * @property {'video' | 'audio'} kind
 */
/** What one link would load. @typedef {{ id: string, name: string, host: string, key: string, kind: 'video' | 'audio', src: Provider['src'] }} Player */

/** @type {Record<string, Provider>} */
const PROVIDERS = {
  youtube: {
    name: 'YouTube',
    host: 'www.youtube-nocookie.com',
    valid: (id) => /^[A-Za-z0-9_-]{11}$/.test(id),
    src: (id, start, play) => `https://www.youtube-nocookie.com/embed/${id}?rel=0${start ? `&start=${start}` : ''}${play ? '&autoplay=1' : ''}`,
    kind: 'video',
  },
  vimeo: {
    name: 'Vimeo',
    host: 'player.vimeo.com',
    valid: (id) => /^\d{1,12}(\/[0-9a-f]{6,20})?$/.test(id),
    src: (id, start, play) => {
      const [video, hash] = id.split('/');
      return `https://player.vimeo.com/video/${video}?${hash ? `h=${hash}&` : ''}dnt=1${play ? '&autoplay=1' : ''}${start ? `#t=${Math.floor(start / 60)}m${start % 60}s` : ''}`;
    },
    kind: 'video',
  },
  twitch: {
    name: 'Twitch',
    host: (id) => (id.startsWith('clip/') ? 'clips.twitch.tv' : 'player.twitch.tv'),
    valid: (id) => /^(channel\/[a-z0-9_]{2,25}|video\/\d{1,20}|clip\/[A-Za-z0-9_-]{4,100})$/.test(id),
    src: (id, start, play) => {
      const [what, name] = id.split('/');
      // Twitch plays only on pages that say where they are.
      const common = `parent=${encodeURIComponent(window.location.hostname)}&autoplay=${play}`;
      if (what === 'clip') return `https://clips.twitch.tv/embed?clip=${name}&${common}`;
      return `https://player.twitch.tv/?${what}=${what === 'video' ? 'v' : ''}${name}&${common}${start ? `&time=${time(start)}` : ''}`;
    },
    kind: 'video',
  },
  peertube: {
    name: (id) => id.split('/')[0],
    host: (id) => id.split('/')[0],
    valid: (id) => /^[a-z0-9.-]{4,100}\/[A-Za-z0-9-]{20,36}$/.test(id),
    // p2p=0: viewers do not exchange parts of the video with each other.
    src: (id, start, play) => `https://${id.replace('/', '/videos/embed/')}?p2p=0${start ? `&start=${start}` : ''}${play ? '&autoplay=1' : ''}`,
    kind: 'video',
  },
  soundcloud: {
    name: 'SoundCloud',
    host: 'w.soundcloud.com',
    valid: (id) => /^[a-z0-9_-]{1,100}\/(sets\/)?[a-z0-9_-]{1,200}$/.test(id),
    src: (id, start, play) => `https://w.soundcloud.com/player/?url=${encodeURIComponent(`https://soundcloud.com/${id}`)}&auto_play=${play}`,
    kind: 'audio',
  },
  spotify: {
    name: 'Spotify',
    host: 'open.spotify.com',
    valid: (id) => /^(track|album|playlist|episode|show)\/[A-Za-z0-9]{22}$/.test(id),
    src: (id) => `https://open.spotify.com/embed/${id}`,
    kind: 'audio',
  },
};

const STORAGE_KEY = 'inferno.embeds.always';

/** @returns {Set<string>} */
function remembered() {
  try {
    return new Set(JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]'));
  } catch {
    return new Set();
  }
}

/** @param {string} provider */
function remember(provider) {
  const set = remembered();
  set.add(provider);
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify([...set]));
  } catch {
    // Storage may be unavailable (private mode); the choice then lasts for this page only.
  }
}

/** What a figure would load: the provider with the name and the host that go with this link. @param {HTMLElement} figure @returns {Player | null} */
function describe(figure) {
  const site = figure.dataset.embed ?? '';
  const provider = Object.hasOwn(PROVIDERS, site) ? PROVIDERS[site] : null;
  const id = figure.dataset.embedId || '';
  if (!provider || !provider.valid(id)) return null;
  /** @param {Provider['name']} value */
  const of = (value) => (typeof value === 'function' ? value(id) : value);
  const host = of(provider.host);
  // PeerTube runs on many servers: agreeing to one is not agreeing to all.
  return { id, name: of(provider.name), host, key: site === 'peertube' ? `peertube:${host}` : site, kind: provider.kind, src: provider.src };
}

/**
 * @template {keyof HTMLElementTagNameMap} T
 * @param {T} tag
 * @param {string} className
 * @param {string} [text]
 */
function element(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

/**
 * @param {HTMLElement} figure
 * @param {Player} provider
 * @param {boolean} play
 */
function load(figure, provider, play) {
  const start = Number.parseInt(figure.dataset.embedStart || '0', 10) || 0;
  const frame = document.createElement('iframe');
  frame.src = provider.src(provider.id, start, play);
  frame.title = phrase('embeds.title', { provider: provider.name });
  frame.loading = 'lazy';
  frame.referrerPolicy = 'strict-origin-when-cross-origin';
  frame.allow = 'autoplay; encrypted-media; fullscreen; picture-in-picture';
  frame.setAttribute('allowfullscreen', '');
  frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox');
  figure.querySelector('.embed__card')?.remove();
  figure.querySelector(':scope > .embed__preview')?.remove();
  figure.querySelector(':scope > img')?.remove();
  figure.classList.remove('has-poster');
  figure.classList.add('is-loaded');
  figure.prepend(frame);
}

/**
 * The video's preview frame, which the board serves itself (so showing it
 * contacts nobody else), with a play sign over it. A click on it is a click
 * on the card's load button; keyboards use that button. A frame that does
 * not load leaves just the card.
 * @param {HTMLElement} figure
 */
function preview(figure) {
  const img = figure.querySelector(':scope > img');
  if (!img) return null;
  const wrap = element('div', 'embed__preview');
  const play = element('span', 'embed__play');
  play.append(icon('play'));
  img.replaceWith(wrap);
  wrap.append(img, play);
  figure.classList.add('has-poster');
  const drop = () => {
    wrap.remove();
    figure.classList.remove('has-poster');
  };
  if (img.complete && img.naturalWidth === 0) {
    drop();
    return null;
  }
  img.addEventListener('error', drop, { once: true });
  return wrap;
}

/** @param {HTMLElement} figure */
function decorate(figure) {
  if (figure.dataset.embedReady) return;
  figure.dataset.embedReady = '1';
  const provider = describe(figure);
  if (!provider) return;
  figure.classList.add(`embed--${provider.kind}`);
  if (remembered().has(provider.key)) {
    load(figure, provider, false);
    return;
  }

  const card = element('div', 'embed__card');
  card.append(element('p', 'embed__notice', phrase('embeds.notice', { provider: provider.name, host: provider.host })));
  const actions = element('div', 'embed__actions');
  const button = element('button', 'btn btn--primary btn--small', phrase('embeds.load', { provider: provider.name }));
  button.type = 'button';
  const label = element('label', 'embed__remember');
  const checkbox = document.createElement('input');
  checkbox.type = 'checkbox';
  label.append(checkbox, element('span', '', phrase('embeds.remember', { provider: provider.name })));
  actions.append(button, label);
  card.append(actions);
  const frame = provider.kind === 'video' ? preview(figure) : null;
  if (frame) {
    frame.after(card);
    frame.addEventListener('click', () => button.click());
  } else {
    figure.prepend(card);
  }

  button.addEventListener('click', () => {
    if (checkbox.checked) {
      remember(provider.key);
      // Other players of this provider on the page follow the choice.
      for (const other of $$(`figure.embed[data-embed="${figure.dataset.embed}"]:not(.is-loaded)`)) {
        const same = other === figure ? null : describe(other);
        if (same?.key === provider.key) load(other, same, false);
      }
    }
    load(figure, provider, true);
  });
}

export function initEmbeds() {
  $$('figure.embed[data-embed]').forEach(decorate);
  // Posts arrive later too: live updates, quick replies, edits and previews.
  new MutationObserver((records) => {
    for (const record of records) {
      for (const node of record.addedNodes) {
        if (!(node instanceof HTMLElement)) continue;
        if (node.matches('figure.embed[data-embed]')) decorate(node);
        node.querySelectorAll('figure.embed[data-embed]').forEach(decorate);
      }
    }
  }).observe(document.body, { childList: true, subtree: true });
}
