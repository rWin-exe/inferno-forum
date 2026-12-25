/*
 * Shows the comments on this page from a board that runs Inferno Forum.
 *
 *   <script src="https://forum.example/embed/comments.js" async></script>
 *
 * The comments appear where the script stands. Attributes, all optional:
 *   data-url       the page's address; otherwise its rel="canonical" or location
 *   data-theme     "light" or "dark"; otherwise as the page's background is
 *   data-language  such as "en" or "de"; otherwise the reader's
 *   data-title     what screen readers call the frame; otherwise "Comments"
 *   data-button    loads nothing until the reader presses a button with this text
 *
 * Neither this script nor the frame sets cookies or stores anything.
 */
(() => {
  const script = document.currentScript;
  if (!(script instanceof HTMLScriptElement)) return;
  const { url, theme, language, title = 'Comments', button } = script.dataset;

  /** "dark" or "light", whichever the comments will stand on; pages without a background are white. */
  const surroundings = () => {
    for (let element = script.parentElement; element; element = element.parentElement) {
      const colour = getComputedStyle(element).backgroundColor;
      const [red, green, blue, alpha = 1] = (colour.match(/^rgba?\((.+)\)$/)?.[1].match(/[\d.]+/g) ?? []).map(Number);
      if (red === undefined && colour !== 'transparent') return ''; // written in another way: as the reader prefers
      if (alpha > 0) return red * 0.299 + green * 0.587 + blue * 0.114 < 128 ? 'dark' : 'light';
    }
    const follows = /dark/.test(getComputedStyle(document.documentElement).colorScheme);
    return follows && matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
  };

  /** @param {Element} place */
  const show = (place) => {
    const source = new URL('comments', script.src);
    const page = url || document.querySelector('link[rel="canonical"]')?.href || location.href;
    source.searchParams.set('url', new URL(page, location.href).href);
    source.searchParams.set('theme', theme || surroundings());
    if (language) source.searchParams.set('language', language);
    const frame = document.createElement('iframe');
    frame.title = title;
    frame.loading = 'lazy';
    frame.referrerPolicy = 'no-referrer';
    Object.assign(frame.style, { display: 'block', width: '100%', height: '320px', border: '0' });
    // The frame says how tall its content is, whenever that changes.
    addEventListener('message', (event) => {
      if (event.source !== frame.contentWindow || event.origin !== source.origin) return;
      const height = Number(event.data?.infernoComments);
      if (height > 0) frame.style.height = `${Math.min(Math.ceil(height), 30000)}px`;
    });
    frame.src = source.href;
    place.replaceWith(frame);
    return frame;
  };

  if (!button) {
    const place = document.createElement('span');
    script.after(place);
    show(place);
    return;
  }
  const place = document.createElement('button');
  script.after(place);
  place.type = 'button';
  place.textContent = button;
  place.addEventListener('click', () => show(place).focus());
})();
