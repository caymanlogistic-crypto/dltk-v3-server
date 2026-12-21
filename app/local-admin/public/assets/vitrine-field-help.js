'use strict';
(() => {
  function createFieldHelp(dialog) {
    let open;
    function clearButton(button) {
      button.setAttribute('aria-expanded', 'false');
      button.removeAttribute('aria-controls');
    }
    function close(restoreFocus = false) {
      if (!open) return;
      const {button, balloon} = open;
      open = null;
      clearButton(button);
      balloon.close();
      if (restoreFocus && button.getClientRects().length) button.focus({preventScroll:true});
    }
    function field(label, help, id) {
      if (!help) return null;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'vitrine-field-icon';
      button.textContent = '?';
      button.dataset.ezzFieldHelpControl = '';
      button.setAttribute('aria-label', 'Как заполняется поле «' + label + '»');
      button.setAttribute('aria-expanded', 'false');
      button.addEventListener('click', () => {
        const wasOpen = open?.button === button;
        close();
        if (wasOpen) return;

        const content = document.createElement('div');
        content.id = id + '-help';
        const lines = [help.source && 'Источник — ' + help.source, help.text].filter(Boolean);
        for (const text of lines) {
          const line = document.createElement('div');
          line.textContent = text;
          content.append(line);
        }
        const balloon = window.PlanexNotifications?.show({
          tone:'info', title:label, message:lines.join(' '), content,
          persistent:true,
          onDismiss() {
            if (open?.button !== button) return;
            open = null;
            clearButton(button);
          },
        });
        if (!balloon) return;
        open = {button, balloon};
        button.setAttribute('aria-expanded', 'true');
        button.setAttribute('aria-controls', content.id);
      });
      return button;
    }
    dialog.addEventListener('keydown', event => {
      if (event.key === 'Escape' && !event.defaultPrevented && open) {
        event.preventDefault();
        close(true);
      }
    });
    dialog.addEventListener('beforetoggle', event => {
      if (event.target === dialog && event.newState === 'closed') close();
    });
    return {field, close};
  }

  function fieldControl(element, helpButton) {
    if (!helpButton) return element;
    const wrapper = document.createElement('div');
    wrapper.className = 'vitrine-ezz-field-control';
    wrapper.append(element, helpButton);
    return wrapper;
  }
  window.VitrineFieldHelp = {create:createFieldHelp, control:fieldControl};
})();
