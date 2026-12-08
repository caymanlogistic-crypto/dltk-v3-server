'use strict';
(() => {
  function attach(header,{read,preview,commit,minimum=()=>44,maximum=()=>1200,tabIndex=0,canDrag=()=>true,label,ariaLabel}) {
    const grip=document.createElement('span');
    grip.className='display-column-resize';
    grip.tabIndex=tabIndex;
    grip.setAttribute('role','separator');
    grip.setAttribute('aria-orientation','vertical');
    grip.setAttribute('aria-label',ariaLabel??'Ширина столбца '+label);
    const constrain=width=>Math.max(minimum(),Math.min(maximum(),Math.round(width)));
    function update() {
      grip.setAttribute('aria-valuemin',String(minimum()));
      grip.setAttribute('aria-valuemax',String(maximum()));
      grip.setAttribute('aria-valuenow',String(Math.round(read())));
    }
    let drag=null,frame=0;
    function finish(event,cancel=false) {
      if (!drag || event.pointerId!==drag.id) return;
      if (frame) cancelAnimationFrame(frame);
      frame=0;
      const {x,start}=drag;
      drag=null;
      document.body.classList.remove('is-column-resizing');
      const width=constrain(start+event.clientX-x);
      if (cancel || width===Math.round(start)) preview(null);
      else commit(width);
      update();
    }
    grip.addEventListener('focus',update);
    grip.addEventListener('pointerdown',event=>{
      if (event.button!==0 || drag) return;
      event.preventDefault();
      event.stopPropagation();
      if (!canDrag()) return;
      const start=read();
      drag={id:event.pointerId,x:event.clientX,start,width:start};
      grip.setPointerCapture(event.pointerId);
      document.body.classList.add('is-column-resizing');
    });
    grip.addEventListener('pointermove',event=>{
      if (!drag || event.pointerId!==drag.id) return;
      event.stopPropagation();
      drag.width=constrain(drag.start+event.clientX-drag.x);
      if (!frame) frame=requestAnimationFrame(()=>{
        frame=0;
        if (drag) preview(drag.width);
        update();
      });
    });
    grip.addEventListener('pointerup',finish);
    grip.addEventListener('pointercancel',event=>finish(event,true));
    grip.addEventListener('lostpointercapture',event=>finish(event,true));
    grip.addEventListener('click',event=>event.stopPropagation());
    grip.addEventListener('dblclick',event=>{
      event.preventDefault();
      event.stopPropagation();
      commit(null);
      update();
    });
    grip.addEventListener('keydown',event=>{
      if (!['ArrowLeft','ArrowRight','Home'].includes(event.key)) return;
      event.preventDefault();
      event.stopPropagation();
      const step=event.shiftKey ? 1 : 10;
      commit(event.key==='Home' ? null : constrain(read()+(event.key==='ArrowLeft' ? -step : step)));
      update();
    });
    header.append(grip);
    update();
    return {update,detach() {
      if (frame) cancelAnimationFrame(frame);
      frame=0;
      if (drag) document.body.classList.remove('is-column-resizing');
      drag=null;
    }};
  }

  window.VitrineColumnResize=Object.freeze({attach});
})();
