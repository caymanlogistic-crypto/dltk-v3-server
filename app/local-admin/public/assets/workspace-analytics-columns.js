'use strict';
(() => {
  const minimumWidth=44;
  const maximumWidth=1200;
  // Encode the share inside the range accepted by the shared preferences API.
  const layoutUnits=maximumWidth-minimumWidth;
  const sum=values=>values.reduce((total,value)=>total+value,0);
  const encodeShare=(width,available)=>minimumWidth+Math.round(width*layoutUnits/available);
  const decodeShare=units=>Number.isFinite(units) ? (units-minimumWidth)/layoutUnits : null;

  function distribute(available,weights,requested,minimum) {
    if (!requested.some(Number.isFinite)) return weights.map(weight=>weight/sum(weights));
    const remaining=available-minimum*weights.length;
    const preferred=requested.map(width=>Number.isFinite(width) ? Math.max(0,width-minimum) : 0);
    const preferredTotal=sum(preferred);
    const fixed=Math.min(remaining,preferredTotal);
    const fixedScale=preferredTotal ? fixed/preferredTotal : 0;
    const automatic=weights.map((weight,index)=>Number.isFinite(requested[index]) ? 0 : weight);
    const extraWeights=automatic.some(Boolean) ? automatic : weights;
    const extraTotal=sum(extraWeights);
    return weights.map((_,index)=>(minimum+preferred[index]*fixedScale+(remaining-fixed)*extraWeights[index]/extraTotal)/available);
  }

  function create(api,error) {
    const layouts=new Map();

    function layout(scope) {
      if (layouts.has(scope)) return layouts.get(scope);
      const endpoint='analytics-widths?'+scope;
      const state={saved:{},defaults:{},draft:new Map(),order:null,orderDraft:null,watchers:new Set()};
      const redraw=()=>state.watchers.forEach(paint=>paint());
      const receive=data=>{
        state.saved=data.widths;
        state.defaults=data.defaults;
        if (Array.isArray(data.order)) state.order=data.order;
      };
      const system=new URLSearchParams(scope).get('layoutScope')==='system';
      state.read=key=>state.draft.has(key)
        ? state.draft.get(key).width??(system ? null : state.defaults[key])
        : state.saved[key]??state.defaults[key];
      let queue=api(endpoint).then(receive).catch(error).finally(redraw);
      state.save=(key,width)=>{
        state.draft.set(key,{width});
        redraw();
        queue=queue.then(async ()=>{
          if (!state.draft.size) return;
          const batch=new Map(state.draft);
          const widths=Object.fromEntries(Array.from(batch,([column,change])=>[column,change.width]));
          try {
            receive(await api(endpoint,{changes:{widths}}));
            for (const [column,change] of batch) {
              if (state.draft.get(column)===change) state.draft.delete(column);
            }
          } catch (failure) {
            error(failure);
          }
          redraw();
        });
      };
      state.readOrder=keys=>{
        const order=state.orderDraft?.keys??state.order;
        return order?.length===keys.length && keys.every(key=>order.includes(key)) ? order : keys;
      };
      state.saveOrder=keys=>{
        const change={keys};
        state.orderDraft=change;
        redraw();
        queue=queue.then(async ()=>{
          if (state.orderDraft!==change) return;
          try {
            receive(await api(endpoint,{changes:{order:keys}}));
            if (state.orderDraft===change) state.orderDraft=null;
          } catch (failure) {
            error(failure);
          }
          redraw();
        });
      };
      layouts.set(scope,state);
      return state;
    }

    function attachOrder({scope,wrap,table,keys,editable}) {
      const state=layout(scope);
      const heading=table.tHead.rows[0];
      const groups=[table.querySelector('colgroup'),heading,...Array.from(table.tBodies).flatMap(body=>Array.from(body.rows)),
        ...table.tFoot.rows].filter(row=>row.children.length===keys.length);
      const footer=table.tFoot.rows[0];
      const label=footer.querySelector('th[scope="row"]');
      const controls=new AbortController();
      const on=(target,name,handler)=>target.addEventListener(name,handler,{signal:controls.signal});
      let drag=null;
      let marker=null;

      function paint() {
        const order=state.readOrder(keys);
        const focused=table.contains(document.activeElement) ? document.activeElement : null;
        for (const group of groups) {
          const children=Array.from(group.children);
          if (children.every((child,index)=>child.dataset.analyticsColumnKey===order[index])) continue;
          const byKey=new Map(children.map(child=>[child.dataset.analyticsColumnKey,child]));
          group.append(...order.map(key=>byKey.get(key)));
        }
        let span=1;
        for (const cell of footer.querySelectorAll('[data-analytics-footer-gap]')) cell.hidden=false;
        for (let cell=label.nextElementSibling;cell?.hasAttribute('data-analytics-footer-gap');cell=cell.nextElementSibling) {
          cell.hidden=true;
          span++;
        }
        label.colSpan=span;
        if (focused && document.activeElement!==focused) focused.focus({preventScroll:true});
      }

      function move(source,target,after) {
        if (source===target) return;
        const before=state.readOrder(keys);
        const order=before.filter(key=>key!==source);
        order.splice(order.indexOf(target)+Number(after),0,source);
        if (order.some((key,index)=>key!==before[index])) state.saveOrder(order);
      }

      function setMarker(next) {
        if (marker) delete marker.header.dataset.analyticsColumnDrop;
        marker=next;
        if (marker) marker.header.dataset.analyticsColumnDrop=marker.after ? 'after' : 'before';
      }

      function aim(event) {
        const {left,right,top,bottom}=wrap.getBoundingClientRect();
        if (Math.abs(event.clientX-drag.startX)<4 || event.clientX<left || event.clientX>=right ||
            event.clientY<top || event.clientY>=bottom) return null;
        for (const header of heading.cells) {
          const bounds=header.getBoundingClientRect();
          if (event.clientX>=bounds.left && event.clientX<bounds.right) {
            return {header,after:event.clientX>=bounds.left+bounds.width/2};
          }
        }
        return null;
      }

      function stop() {
        const current=drag;
        drag=null;
        setMarker(null);
        if (current?.button.hasPointerCapture(current.id)) current.button.releasePointerCapture(current.id);
      }

      if (editable) {
        on(table,'pointerdown',event=>{
          const button=event.target.closest('[data-column-drag]');
          if (!button || event.button!==0 || !event.isPrimary || drag) return;
          event.preventDefault();
          button.focus({preventScroll:true});
          button.setPointerCapture(event.pointerId);
          drag={button,source:button.closest('th').dataset.analyticsColumnKey,id:event.pointerId,startX:event.clientX};
        });
        on(table,'pointermove',event=>{
          if (drag?.id===event.pointerId) setMarker(aim(event));
        });
        on(table,'pointerup',event=>{
          if (drag?.id!==event.pointerId) return;
          const {source}=drag;
          const target=aim(event);
          stop();
          if (target) move(source,target.header.dataset.analyticsColumnKey,target.after);
        });
        for (const name of ['pointercancel','lostpointercapture']) {
          on(table,name,event=>{if (drag?.id===event.pointerId) stop();});
        }
        for (const name of ['blur','resize','pagehide']) on(window,name,stop);
        on(table,'keydown',event=>{
          const button=event.target.closest('[data-column-drag]');
          if (!button) return;
          if (event.key==='Escape' && drag) {
            event.preventDefault();
            stop();
            return;
          }
          if (!['ArrowLeft','ArrowRight'].includes(event.key) || drag) return;
          event.preventDefault();
          const source=button.closest('th').dataset.analyticsColumnKey;
          const order=state.readOrder(keys);
          const step=event.key==='ArrowRight' ? 1 : -1;
          const target=order[order.indexOf(source)+step];
          if (target) move(source,target,step>0);
        });
      }
      state.watchers.add(paint);
      paint();
      return ()=>{
        stop();
        controls.abort();
        state.watchers.delete(paint);
      };
    }

    function attachColumns({scope,wrap,columns,headers,keys=headers.map((_,index)=>'c'+index),weights,editable}) {
      const state=layout(scope);
      const min=()=>Math.min(minimumWidth,Math.floor(wrap.clientWidth/headers.length));
      const max=()=>Math.min(maximumWidth,Math.max(min(),wrap.clientWidth-min()*(headers.length-1)));
      const grips=[];
      let preview=null;
      function paint() {
        const available=wrap.clientWidth;
        if (!available) return;
        const requested=keys.map((key,index)=>{
          if (preview?.index===index) return preview.width;
          const share=decodeShare(state.read(key));
          return share===null ? null : share*available;
        });
        const shares=distribute(available,weights,requested,min());
        columns.forEach((column,index)=>column.style.setProperty('--analytics-column-width',100*shares[index]+'%'));
        grips.forEach(grip=>grip.update());
      }
      if (editable) headers.forEach((header,index)=>{
        grips.push(window.VitrineColumnResize.attach(header,{
          label:header.title,
          read:()=>header.getBoundingClientRect().width,
          minimum:min,
          maximum:max,
          preview:width=>{
            preview=width===null ? null : {index,width};
            paint();
          },
          commit:width=>{
            preview=null;
            const units=width===null ? null : encodeShare(width,wrap.clientWidth);
            state.save(keys[index],units);
          }
        }));
      });
      state.watchers.add(paint);
      const observer=new ResizeObserver(paint);
      observer.observe(wrap);
      return ()=>{
        state.watchers.delete(paint);
        observer.disconnect();
        grips.forEach(grip=>grip.detach());
      };
    }

    function attachDivider({scope,container,gutter,list,editable}) {
      const state=layout(scope);
      let preview=null;
      let grip;
      const available=()=>container.clientWidth-gutter.offsetWidth;
      const limit=name=>parseFloat(getComputedStyle(container).getPropertyValue(name))||0;
      function paint() {
        const share=preview ?? decodeShare(state.read('c0'));
        if (share===null) container.style.removeProperty('--analytics-list-size');
        else container.style.setProperty('--analytics-list-size','calc(var(--analytics-panel-space) * '+share+')');
        if (gutter.offsetWidth) grip?.update();
      }
      if (editable) {
        grip=window.VitrineColumnResize.attach(gutter,{
          ariaLabel:'Граница между таблицами',
          read:()=>list.getBoundingClientRect().width,
          minimum:()=>limit('--analytics-list-min'),
          maximum:()=>Math.max(limit('--analytics-list-min'),available()-limit('--analytics-panel-min')),
          preview:width=>{
            preview=width===null ? null : width/available();
            paint();
          },
          commit:width=>{
            preview=null;
            state.save('c0',width===null ? null : encodeShare(width,available()));
          }
        });
      }
      state.watchers.add(paint);
      const observer=new ResizeObserver(paint);
      observer.observe(container);
      return ()=>{
        state.watchers.delete(paint);
        observer.disconnect();
        grip?.detach();
      };
    }

    return {attachColumns,attachDivider,attachOrder};
  }

  window.WorkspaceAnalyticsColumns=Object.freeze({create});
})();
