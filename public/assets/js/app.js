/**
 * Inferno Forum client entry point (native ES modules, no build step).
 * Every enhancement is optional: without JavaScript all features work
 * through normal links and form submissions.
 */
import { initAlerts } from './modules/alerts.js';
import { initAppearance } from './modules/appearance.js';
import { initBatch } from './modules/batch.js';
import { initBulk } from './modules/bulk.js';
import { initCharts } from './modules/charts.js';
import { initEditors } from './modules/editor.js';
import { initEmbeds } from './modules/embeds.js';
import { initGifs } from './modules/gifs.js';
import { initImages } from './modules/images.js';
import { initLinkCards } from './modules/links.js';
import { initPopovers } from './modules/popovers.js';
import { initPolls } from './modules/poll.js';
import { initQuotes } from './modules/quotes.js';
import { initProofOfWork } from './modules/pow.js';
import { initPasskeys } from './modules/passkeys.js';
import { initPwa } from './modules/pwa.js';
import { initSignIn } from './modules/signin.js';
import { initSimilar } from './modules/similar.js';
import { initNameFields } from './modules/suggest.js';
import { initThread } from './modules/thread.js';
import { initTime } from './modules/time.js';
import { initUi } from './modules/ui.js';
import { initVotes } from './modules/votes.js';
import { initWarnings } from './modules/warnings.js';

document.documentElement.classList.replace('no-js', 'js');

for (const init of [initPopovers, initUi, initEditors, initNameFields, initSimilar, initThread, initQuotes, initPolls, initVotes, initBulk, initBatch, initProofOfWork, initEmbeds, initLinkCards, initImages, initGifs, initPasskeys, initSignIn, initAlerts, initTime, initPwa, initAppearance, initCharts, initWarnings]) {
  try {
    init();
  } catch (error) {
    console.error(`Inferno: ${init.name} failed`, error);
  }
}
