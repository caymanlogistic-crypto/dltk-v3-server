'use strict';
(() => {
  const minimumWidth=44;
  const maximumWidth=1200;
  // Encode the share inside the range accepted by the shared preferences API.
  const layoutUnits=maximumWidth-minimumWidth;
  const sum=values=>values.reduce((total,value)=>total+value,0);
  const encodeShare=(width,available)=>minimumWidth+Math.round(width*layoutUnits/available);
  const decodeShare=units=>Number.isFinite(units) ? (units-minimumWidth)/layoutUnits : null;

  function distribute(available,weights,requested,minimums,fitControls) {
    if (!requested.some(Number.isFinite)) {
      const proportions=weights.map(weight=>weight/sum(weights));
      if (!fitControls || proportions.every((share,index)=>share*available>=minimums[index])) return proportions;
    }
    const remaining=available-sum(minimums);
    const preferred=requested.map((width,index)=>Number.isFinite(width) ? Math.max(0,width-minimums[index]) : 0);
    const preferredTotal=sum(preferred);
    const fixed=Math.min(remaining,preferredTotal);
    const fixedScale=preferredTotal ? fixed/preferredTotal : 0;
    const automatic=weights.map((weight,index)=>Number.isFinite(requested[index]) ? 0 : weight);
    const extraWeights=automatic.some(Boolean) ? automatic : weights;
    const extraTotal=sum(extraWeights);
    return weights.map((_,index)=>(minimums[index]+preferred[index]*fixedScale+(remaining-fixed)*extraWeights[index]/extraTotal)/available);
  }

  function create(api,error) {
    const layouts=new Map();
    const orders=new Map();

    function layout(scope,initialWidths) {
      if (layouts.has(scope)) return layouts.get(scope);
      const endpoint='analytics-widths?'+scope;
      const state={saved:{},defaults:{},draft:new Map(),watchers:new Set()};
      const redraw=()=>state.watchers.forEach(paint=>paint());
      const receive=data=>{
        state.saved=data.widths;
        state.defaults=data.defaults;
      };
      const system=new URLSearchParams(scope).get('layoutScope')==='system';
      state.read=key=>state.draft.has(key)
        ? state.draft.get(key).width??(system ? null : state.defaults[key])
        : state.saved[key]??state.defaults[key];
      let queue=Promise.resolve();
      if (initialWidths) receive(initialWidths);
      else queue=api(endpoint).then(receive).catch(error).finally(redraw);
      let timer=null,failed=false;
      function persist() {
        timer=null;
        failed=false;
        queue=queue.then(async ()=>{
          if (!state.draft.size) return true;
          const batch=new Map(state.draft);
          const widths=Object.fromEntries(Array.from(batch,([column,change])=>[column,change.width]));
          try {
            receive(await api(endpoint,{changes:{widths}}));
            for (const [column,change] of batch) {
              if (state.draft.get(column)===change) state.draft.delete(column);
            }
            failed=false;
          } catch (failure) {
            failed=true;
            error(failure);
          }
          redraw();
          return !failed;
        });
      }
      state.save=(key,width)=>{
        state.draft.set(key,{width});
        redraw();
        if (!initialWidths) return persist();
        // One POST for a series of arrow keys. A month link flushes the last value.
        clearTimeout(timer);
        timer=setTimeout(persist,180);
      };
      state.flush=retry=>{
        if (timer!==null || (retry && failed)) {
          clearTimeout(timer);
          persist();
        }
        return state.draft.size ? queue : null;
      };
      layouts.set(scope,state);
      return state;
    }

    function orderLayout(scope,keys) {
      if (orders.has(scope)) return orders.get(scope);
      const endpoint='analytics-order?'+scope;
      const state={order:keys,draft:null,watchers:new Set()};
      const redraw=()=>state.watchers.forEach(paint=>paint());
      const receive=({order})=>{
        if (order?.length===keys.length && keys.every(key=>order.includes(key))) state.order=order;
      };
      let queue=api(endpoint).then(receive).catch(error).finally(redraw);
      state.read=()=>state.draft??state.order;
      state.save=order=>{
        state.draft=order;
        redraw();
        queue=queue.then(async ()=>{
          if (state.draft!==order) return;
          try {
            receive(await api(endpoint,{changes:{order}}));
            if (state.draft===order) state.draft=null;
          } catch (failure) {
            error(failure);
          }
          redraw();
        });
      };
      orders.set(scope,state);
      return state;
    }

    function attachOrder({scope,wrap,table,keys,editable}) {
      const state=orderLayout(scope,keys);
      const heading=table.tHead.rows[0];
      const groups=[table.querySelector('colgroup'),heading,...Array.from(table.tBodies).flatMap(body=>Array.from(body.rows)),
        ...table.tFoot.rows].filter(row=>row.children.length===keys.length);
      const footers=groups.filter(row=>row.hasAttribute('data-analytics-total'));
      const controls=new AbortController();
      const on=(target,name,handler,capture=false)=>target.addEventListener(name,handler,{capture,signal:controls.signal});
      let drag=null;
      let frame=0;
      const keyOf=cell=>cell.dataset.analyticsColumnKey;
      const geometry=(node,property,value)=>node.style.setProperty('--vitrine-column-drag-'+property,value+'px');

      function paint() {
        const order=state.read();
        if (drag && Array.from(heading.cells).some((cell,index)=>keyOf(cell)!==order[index])) stop();
        const focused=table.contains(document.activeElement) ? document.activeElement : null;
        for (const group of groups) {
          const children=Array.from(group.children);
          if (children.every((child,index)=>keyOf(child)===order[index])) continue;
          const byKey=new Map(children.map(child=>[keyOf(child),child]));
          group.append(...order.map(key=>byKey.get(key)));
        }
        for (const footer of footers) {
          const label=footer.querySelector('th[scope="row"]');
          let span=1;
          for (const cell of footer.querySelectorAll('[data-analytics-footer-gap]')) cell.hidden=false;
          for (let cell=label.nextElementSibling;cell?.hasAttribute('data-analytics-footer-gap');cell=cell.nextElementSibling) {
            cell.hidden=true;
            span++;
          }
          label.colSpan=span;
        }
        if (focused && document.activeElement!==focused) focused.focus({preventScroll:true});
      }

      function move(source,target,after) {
        if (source===target) return;
        const before=state.read();
        const order=before.filter(key=>key!==source);
        order.splice(order.indexOf(target)+Number(after),0,source);
        if (order.some((key,index)=>key!==before[index])) state.save(order);
      }

      function beginPreview() {
        const bounds=wrap.getBoundingClientRect();
        const positions=Array.from(heading.cells,cell=>{
          const rect=cell.getBoundingClientRect();
          return {key:keyOf(cell),left:rect.left-bounds.left,right:rect.right-bounds.left};
        });
        const origin=positions.findIndex(item=>item.key===drag.source);
        const {left,right}=positions[origin];
        const layer=document.createElement('div'), gap=document.createElement('div'), copy=document.createElement('div');
        layer.className='vitrine-column-drag-preview';
        gap.className='vitrine-column-drag-gap';
        copy.className='vitrine-column-drag-copy';
        layer.setAttribute('aria-hidden','true');
        layer.inert=true;
        layer.append(gap,copy);
        geometry(layer,'size',right-left);
        document.body.append(layer);
        document.body.classList.add('display-column-dragging');
        table.dataset.columnDragging='';
        return {positions,origin,layer,gap,copy,startScroll:wrap.scrollLeft,width:right-left,grab:drag.startX-bounds.left-left,
          cells:groups.slice(1).flatMap(row=>Array.from(row.cells)),affected:[],destination:-1};
      }

      function updateCopy(preview,top,bottom,tableTop) {
        if (preview.top===top && preview.bottom===bottom && preview.tableTop===tableTop) return;
        const samples=[];
        for (const cell of preview.cells) {
          if (keyOf(cell)!==drag.source || cell.hidden) continue;
          const rect=cell.getBoundingClientRect();
          if (rect.bottom<=top || rect.top>=bottom) continue;
          const style=getComputedStyle(cell);
          const sample=document.createElement('div');
          const text=document.createElement('span');
          text.textContent=cell.innerText.trim();
          sample.append(text);
          geometry(sample,'top',rect.top-top);
          geometry(sample,'height',rect.height);
          const properties={background:style.background,color:style.color,font:style.font,align:style.textAlign,padding:style.paddingInline};
          for (const [name,value] of Object.entries(properties)) sample.style.setProperty('--vitrine-column-drag-'+name,value);
          samples.push(sample);
        }
        preview.copy.replaceChildren(...samples);
        preview.top=top;
        preview.bottom=bottom;
        preview.tableTop=tableTop;
      }

      function shift(preview,destination) {
        if (destination===preview.destination) return;
        for (const cell of preview.affected) {
          delete cell.dataset.columnDragOrigin;
          cell.style.removeProperty('--vitrine-column-drag-offset');
        }
        preview.affected=[];
        preview.destination=destination;
        if (destination<0) return;
        const {positions,origin,width}=preview;
        const step=Math.sign(destination-origin);
        const changed=new Set(positions.slice(Math.min(origin,destination),Math.max(origin,destination)+1).map(item=>item.key));
        for (const cell of preview.cells) {
          const key=keyOf(cell);
          if (!changed.has(key) || cell.hidden || cell.colSpan>1) continue;
          if (key===drag.source) cell.dataset.columnDragOrigin='';
          else geometry(cell,'offset',-step*width);
          preview.affected.push(cell);
        }
      }

      function queuePreview() {
        if (drag?.preview && !frame) frame=requestAnimationFrame(paintPreview);
      }

      function paintPreview(time,allowScroll=true) {
        frame=0;
        if (!drag?.preview) return;
        const {preview,x,y}=drag;
        const {layer,copy,gap,width,origin}=preview;
        const rect=wrap.getBoundingClientRect();
        const viewport=window.visualViewport;
        const left=Math.max(viewport?.offsetLeft??0,rect.left+wrap.clientLeft);
        const right=Math.min(rect.left+wrap.clientLeft+wrap.clientWidth,(viewport?.offsetLeft??0)+(viewport?.width??innerWidth));
        const top=Math.max(rect.top+wrap.clientTop,viewport?.offsetTop??0);
        const bottom=Math.min(rect.top+wrap.clientTop+wrap.clientHeight,(viewport?.offsetTop??0)+(viewport?.height??innerHeight));
        const inside=x>=left && x<right && y>=top && y<bottom;
        layer.hidden=!inside;
        if (!inside) {
          shift(preview,-1);
          return;
        }
        const previous=wrap.scrollLeft;
        if (allowScroll && wrap.scrollWidth>wrap.clientWidth) {
          const edge=Math.min(36,(right-left)/3);
          const depth=x<left+edge ? x-left-edge : Math.max(0,x-right+edge);
          if (depth) wrap.scrollLeft+=depth*Math.min(32,time-(preview.lastTime??time-16))/22;
        }
        preview.lastTime=time;
        const offset=rect.left+preview.startScroll-wrap.scrollLeft;
        const positions=preview.positions;
        let destination=origin;
        const crosses=(index,step)=>{
          const item=positions[index];
          const midpoint=offset+(item.left+item.right)/2;
          const jitter=Math.min(3,(item.right-item.left)/6);
          const passed=(preview.destination-index)*step>=0 && preview.destination>=0;
          return (x-midpoint)*step>(passed ? -jitter : jitter);
        };
        while (destination<positions.length-1 && crosses(destination+1,1)) destination++;
        if (destination===origin) while (destination>0 && crosses(destination-1,-1)) destination--;
        updateCopy(preview,top,bottom,rect.top);
        shift(preview,destination);
        const target=positions[destination];
        geometry(layer,'left',left);
        geometry(layer,'top',top);
        geometry(layer,'width',right-left);
        geometry(layer,'height',bottom-top);
        geometry(gap,'x',offset+(destination>origin ? target.right-width : target.left)-left);
        geometry(copy,'x',x-preview.grab-left);
        if (wrap.scrollLeft!==previous) queuePreview();
      }

      function stop() {
        const current=drag;
        if (!current) return;
        if (frame) cancelAnimationFrame(frame);
        frame=0;
        if (current.preview) {
          shift(current.preview,-1);
          current.preview.layer.remove();
          document.body.classList.remove('display-column-dragging');
          delete table.dataset.columnDragging;
        }
        drag=null;
        if (current.button.hasPointerCapture(current.id)) current.button.releasePointerCapture(current.id);
      }

      if (editable) {
        on(table,'pointerdown',event=>{
          const button=event.target.closest('[data-column-drag]');
          if (!button || event.button!==0 || !event.isPrimary || drag) return;
          event.preventDefault();
          button.focus({preventScroll:true});
          button.setPointerCapture(event.pointerId);
          drag={button,source:keyOf(button.closest('th')),id:event.pointerId,startX:event.clientX,x:event.clientX,y:event.clientY};
        });
        on(table,'pointermove',event=>{
          if (drag?.id!==event.pointerId) return;
          drag.x=event.clientX;
          drag.y=event.clientY;
          if (!drag.preview && Math.abs(drag.x-drag.startX)>=4) drag.preview=beginPreview();
          queuePreview();
        });
        on(table,'pointerup',event=>{
          if (drag?.id!==event.pointerId) return;
          const {source,preview}=drag;
          if (preview) {
            if (frame) cancelAnimationFrame(frame);
            drag.x=event.clientX;
            drag.y=event.clientY;
            paintPreview(performance.now(),false);
          }
          const destination=preview?.destination??-1;
          stop();
          if (destination>=0 && destination!==preview.origin) {
            move(source,preview.positions[destination].key,destination>preview.origin);
          }
        });
        for (const name of ['pointercancel','lostpointercapture']) {
          on(table,name,event=>{if (drag?.id===event.pointerId) stop();});
        }
        for (const name of ['blur','resize','pagehide']) on(window,name,stop);
        on(wrap,'scroll',queuePreview);
        on(window,'scroll',queuePreview,true);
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
          const source=keyOf(button.closest('th'));
          const order=state.read();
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

    function attachColumns({scope,initialWidths,wrap,columns,headers,keys=headers.map((_,index)=>'c'+index),weights,editable,minimumTableWidth=0,minimumColumnWidths=[]}) {
      const state=layout(scope,initialWidths);
      const availableWidth=()=>minimumTableWidth ? Math.max(wrap.clientWidth,minimumTableWidth)
        : Math.max(wrap.clientWidth,wrap.querySelector('table')?.clientWidth??0);
      const min=index=>minimumColumnWidths[index] || Math.min(minimumWidth,Math.floor(availableWidth()/headers.length));
      const minimums=()=>headers.map((_,index)=>min(index));
      const max=index=>Math.min(maximumWidth,Math.max(min(index),availableWidth()-sum(minimums())+min(index)));
      const grips=[];
      let preview=null;
      function paint() {
        const available=availableWidth();
        if (!available) return;
        const requested=keys.map((key,index)=>{
          if (preview?.index===index) return preview.width;
          const share=decodeShare(state.read(key));
          return share===null ? null : share*available;
        });
        const fitControls=minimumColumnWidths.some(Boolean) || wrap.querySelector('[data-analytics-column-order]')!==null;
        const shares=distribute(available,weights,requested,minimums(),fitControls);
        columns.forEach((column,index)=>{
          const width=minimumTableWidth ? `${available*shares[index]}px` : `${100*shares[index]}%`;
          column.style.setProperty('--analytics-column-width',width);
        });
        grips.forEach(grip=>grip.update());
      }
      if (editable) headers.forEach((header,index)=>{
        grips.push(window.VitrineColumnResize.attach(header,{
          label:header.querySelector('.vitrine-column-label')?.textContent.trim() || header.title,
          read:()=>header.getBoundingClientRect().width,
          minimum:()=>min(index),
          maximum:()=>max(index),
          preview:width=>{
            preview=width===null ? null : {index,width};
            paint();
          },
          commit:width=>{
            preview=null;
            const units=width===null ? null : encodeShare(width,availableWidth());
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

    function attachDivider({scope,initialWidths,container,gutter,list,editable}) {
      const state=layout(scope,initialWidths);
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

    function flushWidths(retry=false) {
      const pending=[],scopes=[];
      for (const [scope,state] of layouts) {
        const save=state.flush(retry);
        if (save) {
          scopes.push(scope);
          pending.push(save);
        }
      }
      return {scopes,pending:pending.length ? Promise.all(pending).then(results=>results.every(Boolean)) : null};
    }

    return {attachColumns,attachDivider,attachOrder,flushWidths};
  }

  window.WorkspaceAnalyticsColumns=Object.freeze({create});
})();
