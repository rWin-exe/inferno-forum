import { initTime } from './modules/time.js';

/**
 * Inside a frame on another website (layouts/embed.html): shows the times in
 * the reader's time zone, and tells the page around it how tall the content
 * is. The number goes to whichever website holds the frame; it says nothing
 * about the reader.
 */
initTime();

const tell = () => parent.postMessage({ infernoComments: document.documentElement.getBoundingClientRect().height }, '*');

if (parent !== window) {
  new ResizeObserver(tell).observe(document.documentElement);
  addEventListener('load', tell);
}
