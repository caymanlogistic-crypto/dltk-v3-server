'use strict';
function fitTimeColumn() {
  const header = document.querySelector('th.vitrine-time-column');
  if (!header || header.hidden) return;
  const style = getComputedStyle(header);
  const label = header.querySelector('.vitrine-column-label');
  const table=header.closest('table');
  const horizontalInsets = style => parseFloat(style.paddingLeft) + parseFloat(style.paddingRight)
    + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth);
  let width = label.getBoundingClientRect().width + horizontalInsets(style);
  const periodCell = table.querySelector('td[data-compact-input="time-range"]');
  if (periodCell) {
    const cellStyle=getComputedStyle(periodCell);
    const context=document.createElement('canvas').getContext('2d');
    context.font=cellStyle.fontWeight+' '+cellStyle.fontSize+' '+cellStyle.fontFamily;
    width=Math.max(width,context.measureText('08:00–20:00').width+horizontalInsets(cellStyle)+2);
  }
  const size=Math.ceil(width)+'px';
  if (table.style.getPropertyValue('--time-column-width')!==size) table.style.setProperty('--time-column-width',size);
}
fitTimeColumn();
let timeColumnFrame=0;
function scheduleTimeColumn() {
  if (timeColumnFrame) return;
  timeColumnFrame=requestAnimationFrame(()=>{
    timeColumnFrame=0;
    fitTimeColumn();
  });
}
document.fonts.ready.then(scheduleTimeColumn);
window.addEventListener('vitrine-columns-updated',scheduleTimeColumn);
const folders = Array.from(document.querySelectorAll('.vitrine-folder'));
function placeMenu(folder, trigger) {
  const {bottom, left} = trigger.getBoundingClientRect();
  folder.style.setProperty('--vitrine-menu-top', bottom + 'px');
  folder.style.setProperty('--vitrine-menu-left', left + 'px');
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
