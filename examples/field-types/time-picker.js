'use strict';

// The Vitrine time picker also serves hour intervals in the slot editor.
(() => {
  const pad = value => String(value).padStart(2,'0');
  const optionMarkup = (count, label) => Array.from({length:count},(_,value) =>
    '<button type="button" class="ui-time-option" role="option" aria-selected="false" '+
    'tabindex="-1" data-value="'+value+'" aria-label="'+label+' '+pad(value)+'">'+pad(value)+'</button>').join('');
  let active;

  function attach(panel, field, slot) {
    const wrapper = document.createElement('span');
    wrapper.className = slot ? 'input-group' : 'ui-time-field';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = slot ? 'input-affix is-suffix' : 'ui-time-toggle';
    toggle.setAttribute('aria-label',slot ? 'Открыть выбор периода' : 'Открыть выбор времени');
    toggle.setAttribute('aria-haspopup','dialog');
    toggle.setAttribute('aria-expanded','false');
    toggle.innerHTML = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>';
    field.before(wrapper);
    wrapper.append(field,toggle);
    let popup;
    let selected;

    function close(refocus=false) {
      if (!popup) return;
      popup.remove();
      popup = null;
      active = null;
      toggle.setAttribute('aria-expanded','false');
      toggle.removeAttribute('aria-controls');
      if (refocus && field.isConnected) field.focus({preventScroll:true});
    }

    function focusOption(option) {
      const list = option.parentElement;
      list.querySelector('[tabindex="0"]')?.setAttribute('tabindex','-1');
      option.tabIndex = 0;
      option.focus({preventScroll:true});
      const optionBounds = option.getBoundingClientRect();
      const listBounds = list.getBoundingClientRect();
      if (optionBounds.top<listBounds.top) list.scrollTop -= listBounds.top-optionBounds.top;
      else if (optionBounds.bottom>listBounds.bottom) list.scrollTop += optionBounds.bottom-listBounds.bottom;
    }

    function select(option) {
      const part = Number(option.parentElement.dataset.part);
      selected[part] = Number(option.dataset.value);
      const previous = option.parentElement.querySelector('[aria-selected="true"]');
      previous?.classList.remove('is-selected');
      previous?.setAttribute('aria-selected','false');
      option.setAttribute('aria-selected','true');
      option.classList.add('is-selected');
      if (part===0) {
        option.parentElement.querySelector('[tabindex="0"]')?.setAttribute('tabindex','-1');
        option.tabIndex = 0;
        const options = [...popup.querySelectorAll('[data-part="1"] button')];
        options.forEach(button => { button.disabled = false; });
        focusOption(options[selected[1] ?? (slot ? selected[0] : 0)]);
        return;
      }
      const digits = selected.map(pad).join('');
      const mask = slot ? window.VitrineSlot : window.VitrineCompactInput.time;
      const suffix = slot ? mask.read(field.value).slice(4) : '';
      field.value = mask.format(digits+suffix);
      field.setSelectionRange(field.value.length,field.value.length);
      field.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertReplacementText'}));
      close(true);
    }

    function open() {
      if (field.disabled) return;
      if (popup) { close(true); return; }
      active?.close();
      window.dispatchEvent(new Event('vitrine-preview-time-opening'));
      selected = [null,null];
      const mask = slot ? window.VitrineSlot : window.VitrineCompactInput.time;
      const digits = mask.read(field.value);
      const first = slot ? 'Начало' : 'Часы';
      const second = slot ? 'Окончание' : 'Минуты';
      const name = slot ? 'Выбор периода' : 'Выбор времени';
      popup = document.createElement('div');
      popup.id = 'vitrine-preview-time-menu';
      popup.className = 'ui-time-picker';
      popup.setAttribute('role','dialog');
      popup.setAttribute('aria-label',name);
      popup.setAttribute('popover','manual');
      popup.innerHTML = '<div class="ui-time-columns"><div><div class="ui-time-label" id="vitrine-time-first">'+first+
        '</div><div class="ui-time-list" role="listbox" tabindex="-1" aria-labelledby="vitrine-time-first" data-part="0">'+
        optionMarkup(24,first)+'</div></div><div><div class="ui-time-label" id="vitrine-time-second">'+second+
        '</div><div class="ui-time-list" role="listbox" tabindex="-1" aria-labelledby="vitrine-time-second" data-part="1">'+
        optionMarkup(slot ? 24 : 60,second)+'</div></div></div>';
      const [hours,ends] = popup.querySelectorAll('.ui-time-list');
      for (const option of ends.children) option.disabled = true;
      popup.addEventListener('click',event => {
        const option = event.target.closest('button:not(:disabled)');
        if (option) select(option);
      });
      popup.addEventListener('keydown',event => {
        if (event.key==='Escape') {
          event.preventDefault();
          event.stopPropagation();
          close(true);
          return;
        }
        const option = event.target.closest('button[data-value]');
        if (!option) return;
        const list = option.parentElement;
        if (event.key==='Tab') {
          const adjacent = Number(list.dataset.part)+(event.shiftKey ? -1 : 1);
          const nextOption = popup.querySelector('[data-part="'+adjacent+'"] [tabindex="0"]');
          event.stopPropagation();
          if (nextOption) {
            event.preventDefault();
            focusOption(nextOption);
          } else {
            close();
            toggle.focus({preventScroll:true});
          }
          return;
        }
        const value = Number(option.dataset.value);
        const last = list.children.length-1;
        const next = {ArrowUp:value-1,ArrowDown:value+1,Home:0,End:last}[event.key];
        if (next===undefined) return;
        event.preventDefault();
        event.stopPropagation();
        focusOption(list.children[Math.max(0,Math.min(last,next))]);
      });
      panel.append(popup);
      active = {close,contains:target=>wrapper.contains(target)||popup?.contains(target)};
      toggle.setAttribute('aria-expanded','true');
      toggle.setAttribute('aria-controls',popup.id);
      popup.showPopover();
      const anchor = wrapper.getBoundingClientRect();
      popup.style.left = Math.max(8,Math.min(anchor.left,innerWidth-popup.offsetWidth-8))+'px';
      popup.style.top = Math.max(8,anchor.bottom+popup.offsetHeight+5<innerHeight-8
        ? anchor.bottom+5 : anchor.top-popup.offsetHeight-5)+'px';
      const hour = digits.length===4 || (slot && digits.length>=4) ? Number(digits.slice(0,2)) : 0;
      const end = Number(digits.slice(2,4));
      if (digits.length>=4 && ends.children[end]) selected[1] = end;
      focusOption(hours.children[hour] ?? hours.children[0]);
    }

    toggle.addEventListener('click',open);
    field.addEventListener('keydown',event => {
      if (event.altKey && event.key==='ArrowUp') {
        event.preventDefault();
        event.stopPropagation();
        open();
      }
    });
  }

  window.addEventListener('vitrine-editor-opened',() => {
    const panel = document.querySelector('.vitrine-editor');
    const field = panel.querySelector('#vitrine-editor-field');
    const cell = document.querySelector('[data-edit-cell].is-editing');
    const slot = cell?.dataset.kind==='slot';
    if (field && (slot || cell?.dataset.compactInput==='time')) attach(panel,field,slot);
  });
  window.addEventListener('vitrine-preview-date-opening',()=>active?.close());
  window.addEventListener('vitrine-editor-closed',()=>active?.close());
  window.addEventListener('resize',()=>active?.close());
  document.addEventListener('pointerdown',event => {
    if (active && !active.contains(event.target)) active.close();
  });
})();
