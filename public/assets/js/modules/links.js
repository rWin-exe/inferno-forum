import { $$, fragment, request, settings, targetOf } from './dom.js';

/**
 * Cards of links. The board reads the pages that new links lead to in the
 * background; a line that still waits for its card asks for it a few times
 * and then stays a link. A preview picture that cannot be loaded goes away.
 */
const WAITING = 'p[data-link-card]:not([data-link-card=""])';
const PAUSES = [1500, 3000, 6000, 12000];
let timer = 0;

/** @param {number} attempt */
async function ask(attempt) {
  timer = 0;
  const lines = $$(WAITING);
  if (lines.length === 0 || !settings.routes?.linkCards) return;
  const keys = [...new Set(lines.map((line) => line.dataset.linkCard))];
  try {
    /** @type {{ cards: Record<string, string | undefined> }} */
    const { cards } = await request(`${settings.routes.linkCards}?keys=${encodeURIComponent(keys.join(','))}`);
    for (const line of $$(WAITING)) {
      const markup = cards[line.dataset.linkCard ?? ''];
      const link = line.querySelector('a');
      if (!markup || !link) continue;
      const card = fragment(markup).firstElementChild;
      const title = card?.querySelector('a.link-card__title');
      if (!card || !title) continue;
      // The card leads where the link did, also to a place within the page.
      title.href = link.href;
      const focused = document.activeElement === link;
      line.replaceWith(card);
      if (focused) title.focus();
    }
  } catch {
    // The links work without their cards.
  }
  if (attempt + 1 < PAUSES.length) wait(attempt + 1);
}

function wait(attempt = 0) {
  if (timer === 0 && document.querySelector(WAITING)) timer = setTimeout(() => ask(attempt), PAUSES[attempt]);
}

/** @param {Element} picture */
function dropPicture(picture) {
  picture.closest('.link-card')?.classList.remove('link-card--picture');
  picture.remove();
}

export function initLinkCards() {
  document.addEventListener('error', (event) => {
    const target = targetOf(event);
    if (target?.matches('.link-card__picture')) dropPicture(target);
  }, true);
  for (const picture of $$('img.link-card__picture')) {
    if (picture.complete && picture.currentSrc !== '' && picture.naturalWidth === 0) dropPicture(picture);
  }
  wait();
  // Posts arrive later too: live updates, quick replies and edits.
  new MutationObserver(() => wait()).observe(document.body, { childList: true, subtree: true });
}
