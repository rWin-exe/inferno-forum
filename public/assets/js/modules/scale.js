/**
 * Pictures larger than the board shows them are scaled down in the browser
 * before they are uploaded. That saves waiting and data, lets photos from a
 * phone fit the size limit, and what else is in the file, such as the place
 * it was taken at, stays on the device. The server scales whatever still
 * arrives too large.
 */
/** @type {Record<string, number>} */
const QUALITY = { 'image/jpeg': 0.92, 'image/png': 1, 'image/webp': 0.9 };
/** A phone may not have the memory for more. */
const MAX_PIXELS = 100_000_000;
/** The largest canvas every browser can draw on. */
const MAX_CANVAS = 4096 * 4096;

/** Whether a WebP file moves; a canvas would keep its first frame only. @param {File} file */
async function isAnimated(file) {
  if (file.type !== 'image/webp') return false;
  const header = new Uint8Array(await file.slice(0, 21).arrayBuffer());
  return String.fromCharCode(...header.slice(12, 16)) === 'VP8X' && (header[20] & 2) !== 0;
}

/** What to upload for a file: a copy with no side longer than `longest` pixels, or the file itself. @param {File} file @param {number} longest */
export async function scaledDown(file, longest) {
  if (!(longest > 0) || !(file.type in QUALITY) || await isAnimated(file)) return file;
  const image = new Image();
  try {
    await new Promise((resolve, reject) => {
      image.addEventListener('load', resolve);
      image.addEventListener('error', reject);
      image.src = URL.createObjectURL(file);
    });
    // Turned the way the camera was held, and in the colours of the screen: the browser sees to both.
    const { naturalWidth, naturalHeight } = image;
    const ratio = longest / Math.max(naturalWidth, naturalHeight);
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(naturalWidth * ratio));
    canvas.height = Math.max(1, Math.round(naturalHeight * ratio));
    if (ratio >= 1 || naturalWidth * naturalHeight > MAX_PIXELS || canvas.width * canvas.height > MAX_CANVAS) return file;
    await image.decode();
    const context = canvas.getContext('2d');
    if (!context) return file;
    context.imageSmoothingQuality = 'high';
    context.drawImage(image, 0, 0, canvas.width, canvas.height);
    /** @type {Blob | null} */
    const copy = await new Promise((resolve) => { canvas.toBlob(resolve, file.type, QUALITY[file.type]); });
    // A browser that cannot write a format writes PNG instead.
    return copy && copy.type === file.type && copy.size < file.size ? new File([copy], file.name, { type: file.type }) : file;
  } catch {
    return file; // Not a picture this browser can read: the server says what is wrong with it.
  } finally {
    URL.revokeObjectURL(image.src);
  }
}
