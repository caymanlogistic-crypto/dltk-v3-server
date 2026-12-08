'use strict';
(() => {
  const minimumWidth=44;
  const maximumWidth=1200;
  // Encode the share inside the range accepted by the shared preferences API.
  const layoutUnits=maximumWidth-minimumWidth;
  const sum=values=>values.reduce((total,value)=>total+value,0);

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
      const state={saved:{},defaults:{},draft:new Map(),watchers:new Set()};
      const redraw=()=>state.watchers.forEach(paint=>paint());
      const receive=data=>{
        state.saved=data.widths;
        state.defaults=data.defaults;
      };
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
      layouts.set(scope,state);
      return state;
    }

    return function attach({scope,wrap,columns,headers,weights,editable}) {
      const state=layout(scope);
      const min=()=>Math.min(minimumWidth,Math.floor(wrap.clientWidth/headers.length));
      const max=()=>Math.min(maximumWidth,Math.max(min(),wrap.clientWidth-min()*(headers.length-1)));
      const keys=headers.map((_,index)=>'c'+index);
      const grips=[];
      let preview=null;
      function paint() {
        const available=wrap.clientWidth;
        if (!available) return;
        const requested=keys.map((key,index)=>{
          if (preview?.index===index) return preview.width;
          const preferred=state.draft.has(key) ? state.draft.get(key).width : state.saved[key];
          const units=preferred??state.defaults[key];
          return Number.isFinite(units) ? (units-minimumWidth)*available/layoutUnits : null;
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
            const units=width===null ? null
              : minimumWidth+Math.round(width*layoutUnits/wrap.clientWidth);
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
    };
  }

  window.WorkspaceAnalyticsColumns=Object.freeze({create});
})();
