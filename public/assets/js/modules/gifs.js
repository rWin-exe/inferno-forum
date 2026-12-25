import { $$, icon, phrase } from './dom.js';

/**
 * Animated GIFs in messages get a button that plays and pauses them.
 *
 * The server marks them with "attachment--animated". The image shows a still
 * (the first frame, made at upload) and links to the animation, so without
 * this script a click opens the moving GIF. Here the still is swapped for the
 * animation in place. GIFs uploaded before stills were made show the
 * animation itself; pausing them draws the first frame onto a canvas.
 *
 * Playback starts by itself unless the reader asked for reduced motion or to
 * save data; the button always allows pausing (WCAG 2.2.2).
 */
const SELECTOR = 'a.attachment--animated';

function calm() {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches || navigator.connection?.saveData === true;
}

/** The first frame of a loaded GIF, as a canvas standing in for the image. @param {HTMLImageElement} image */
function stillOf(image) {
  const canvas = document.createElement('canvas');
  canvas.width = image.naturalWidth;
  canvas.height = image.naturalHeight;
  canvas.getContext('2d')?.drawImage(image, 0, 0);
  canvas.className = 'gif__still';
  canvas.setAttribute('role', 'img');
  canvas.setAttribute('aria-label', image.alt);
  return canvas;
}

/** @param {HTMLAnchorElement} link */
function decorate(link) {
  if (link.dataset.gifReady) return;
  link.dataset.gifReady = '1';
  const image = link.querySelector('img');
  if (!image) return;

  const animation = link.getAttribute('href') ?? '';
  const poster = image.getAttribute('src') !== animation ? image.getAttribute('src') : null;
  const holder = document.createElement('span');
  holder.className = 'gif';
  link.replaceWith(holder);
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'gif__toggle';
  holder.append(link, button);

  /** @type {HTMLCanvasElement | null} */
  let canvas = null;
  let playing = false;
  const freeze = () => {
    if (playing || canvas || !image.complete || image.naturalWidth === 0) return;
    canvas = stillOf(image);
    image.hidden = true;
    link.append(canvas);
  };
  const thaw = () => {
    if (!canvas) return;
    canvas.replaceWith();
    canvas = null;
    image.hidden = false;
  };
  /** @param {boolean} play */
  const set = (play) => {
    playing = play;
    holder.classList.toggle('is-playing', play);
    button.replaceChildren(icon(play ? 'pause' : 'play'), document.createTextNode('GIF'));
    button.setAttribute('aria-label', phrase(play ? 'attachments.gif_pause' : 'attachments.gif_play', { name: image.alt }));
    if (poster) {
      image.src = play ? animation : poster;
    } else if (play) {
      thaw();
    } else {
      freeze();
    }
  };
  if (!poster) image.addEventListener('load', freeze);
  button.addEventListener('click', () => set(!playing));
  set(!calm());
}

export function initGifs() {
  $$(SELECTOR).forEach(decorate);
  // Messages arrive later too: live updates, quick replies, edits and previews.
  new MutationObserver((records) => {
    for (const record of records) {
      for (const node of record.addedNodes) {
        if (!(node instanceof HTMLElement)) continue;
        if (node instanceof HTMLAnchorElement && node.matches(SELECTOR)) decorate(node);
        node.querySelectorAll(SELECTOR).forEach(decorate);
      }
    }
  }).observe(document.body, { childList: true, subtree: true });
}
