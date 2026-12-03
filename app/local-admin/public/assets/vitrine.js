'use strict';
function fitTimeColumn() {
  const header = document.querySelector('th.vitrine-time-column');
  if (!header || header.hidden) return;
  const style = getComputedStyle(header);
  const label = header.querySelector('.vitrine-column-label');
  const width = Math.ceil(label.getBoundingClientRect().width + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight) + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth));
  header.closest('table').style.setProperty('--time-column-width',width + 'px');
}
fitTimeColumn();
document.fonts.ready.then(fitTimeColumn);
window.addEventListener('vitrine-columns-updated',fitTimeColumn);
const folders = Array.from(document.querySelectorAll('.vitrine-folder'));
function placeMenu(folder, trigger) {
  const {bottom, right} = trigger.getBoundingClientRect();
  folder.style.setProperty('--vitrine-menu-top', bottom + 'px');
  folder.style.setProperty('--vitrine-menu-end', (document.documentElement.clientWidth - right) + 'px');
}
folders.forEach(folder => {
  const trigger = folder.querySelector('summary');
  trigger.addEventListener('click', () => placeMenu(folder, trigger));
  folder.addEventListener('toggle', () => {
    if (!folder.open) return;
    folders.forEach(other => { if (other !== folder) other.open = false; });
    placeMenu(folder, trigger);
  });
});
document.querySelector('.vitrine-topnav')?.addEventListener('scroll', () => {
  const openFolder = folders.find(folder => folder.open);
  if (openFolder) placeMenu(openFolder, openFolder.querySelector('summary'));
});
document.addEventListener('click', event => {
  folders.forEach(folder => { if (folder.open && !folder.contains(event.target)) folder.open = false; });
});
document.addEventListener('keydown', event => {
  if (event.key !== 'Escape') return;
  folders.forEach(folder => { if (folder.open) { folder.open = false; folder.querySelector('summary').focus(); } });
});
window.addEventListener('resize', () => folders.forEach(folder => { folder.open = false; }));
