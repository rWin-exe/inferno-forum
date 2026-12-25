/**
 * The installer's only script: offers the browser's time zone as the board's,
 * as long as none was chosen. Without it, the choice starts with UTC.
 */
const choice = document.querySelector('select[data-browser-zone]');
const zone = new Intl.DateTimeFormat().resolvedOptions().timeZone;
if (choice && zone && !zone.startsWith('Etc/')) {
  // Browsers still name some zones as they used to be called, such as Asia/Calcutta. The board knows those, its list does not.
  if (![...choice.options].some((option) => option.value === zone)) choice.append(new Option(zone.replaceAll('_', ' '), zone));
  choice.value = zone;
}
