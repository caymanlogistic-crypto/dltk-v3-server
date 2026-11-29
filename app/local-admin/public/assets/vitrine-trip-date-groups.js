'use strict';
(() => {
  const dateKey=/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/;

  function create(ids,withDayDrafts=false,plannedDrafts=[]) {
    let markers=[];
    let plannedStart=-1;
    let starts=new Map(), before=[], keys=[];
    let dayEnds=new Map(), slots=new Map(), rowKeys=[], rowPositions=new Map();

    function replace(rowIds,nextMarkers) {
      markers=nextMarkers;
      const firstPlanned=markers.find(marker=>marker.key==='planned');
      plannedStart=plannedDrafts.length && firstPlanned ? rowIds.indexOf(firstPlanned.rowId) : -1;
      const byId=new Map();
      for (const marker of markers) {
        if (!byId.has(marker.rowId)) byId.set(marker.rowId,[]);
        byId.get(marker.rowId).push(marker);
      }
      starts=new Map();
      before=[0];
      keys=[];
      dayEnds=new Map();
      slots=new Map();
      rowKeys=[];
      let group=null;
      rowIds.forEach((id,index)=>{
        const dividers=byId.get(id);
        if (dividers) {
          starts.set(index,dividers);
          group=dividers.at(-1);
        }
        const leadCount=index===plannedStart ? plannedDrafts.length : 0;
        const top=index+before[index];
        if (leadCount) {
          plannedDrafts.forEach((key,slot)=>slots.set(key,{index,units:top+slot}));
          rowKeys.push(...plannedDrafts);
        }
        keys.push(group?.key ?? '');
        rowKeys.push(String(id));
        const end=index===rowIds.length-1 || byId.has(rowIds[index+1]);
        if (withDayDrafts && end && index+1!==plannedStart && /^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(group?.key ?? '')) {
          const base=Number(group.key.replaceAll('-',''))*10;
          const draftKeys=[String(-base-1),String(-base-2)];
          dayEnds.set(index,draftKeys);
          const firstDraft=top+leadCount+(dividers?.length ?? 0)+1;
          draftKeys.forEach((key,slot)=>slots.set(key,{key:group.key,anchor:group.rowId,index,slot,units:firstDraft+slot}));
          rowKeys.push(...draftKeys);
        }
        before.push(before[index]+leadCount+(dividers?.length ?? 0)+(dayEnds.get(index)?.length ?? 0));
      });
      rowPositions=new Map(rowKeys.map((key,index)=>[key,index]));
    }

    function remove(previous,remaining) {
      const kept=new Set(remaining);
      const next=[];
      let pending=[];
      previous.forEach((id,index)=>{
        const dividers=starts.get(index);
        if (dividers) pending=[...pending.filter(marker=>marker.key==='planned'),...dividers];
        if (pending.length && kept.has(id)) {
          next.push(...pending.map(marker=>({...marker,rowId:id})));
          pending=[];
        }
      });
      replace(remaining,next);
    }

    let currentToday;
    function paintToday(divider) {
      const today = divider.dataset.tripDateKey === currentToday;
      divider.toggleAttribute('data-trip-today',today);
      divider.firstElementChild.firstElementChild.textContent =
        divider.dataset.tripDateLabel+(today ? ' — СЕГОДНЯ' : '');
    }
    function refreshToday(body) {
      const today = window.VitrineCalendar.todayKey();
      if (today !== currentToday) {
        currentToday = today;
        body.querySelectorAll('[data-trip-date-divider]').forEach(paintToday);
      }
      return today;
    }

    function rowsWithDividers(rows,start,body,colspan,draftRow) {
      refreshToday(body);
      const mounted=new Map(Array.from(body.querySelectorAll('[data-trip-date-divider]'), row=>[row.dataset.tripDateDivider,row]));
      const result=[];
      rows.forEach((row,offset)=>{
        const index=start+offset;
        if (index===plannedStart) for (const key of plannedDrafts) result.push(draftRow(key));
        const key=keys[index];
        if (dateKey.test(key)) row.dataset.tripDate=key;
        else delete row.dataset.tripDate;
        for (const marker of starts.get(index) ?? []) {
          const markerId=marker.key;
          let divider=mounted.get(markerId);
          if (!divider) {
            divider=document.createElement('tr');
            divider.dataset.tripDateDivider=markerId;
            divider.setAttribute('aria-hidden','true');
            const span=document.createElement('span');
            divider.insertCell().append(span);
          }
          divider.firstElementChild.colSpan=colspan;
          divider.dataset.tripDateKey=marker.key;
          divider.dataset.tripDateLabel=marker.label;
          paintToday(divider);
          result.push(divider);
        }
        result.push(row);
        for (const key of dayEnds.get(index) ?? []) result.push(draftRow(key));
      });
      return result;
    }

    let initial=[];
    try { initial=JSON.parse(document.getElementById('vitrine-trip-date-groups').content); } catch {}
    replace(ids,initial);
    return {
      replace,remove,rowsWithDividers,refreshToday,
      get rowKeys(){return rowKeys;},
      rowIndex:key=>rowPositions.get(key),
      keyAt:index=>keys[index],
      draft:key=>slots.get(key),
      agrees: next=>JSON.stringify(next)===JSON.stringify(markers),
      units: (index,includeDivider=false)=>index+(before[index]??0)+(includeDivider
        ? (starts.get(index)?.length ?? 0)+(index===plannedStart ? plannedDrafts.length : 0) : 0),
      draftUnits:key=>slots.get(key).units,
      indexAt(offset,height,length) {
        let lo=0,hi=length-1;
        while (lo<hi) {
          const mid=Math.ceil((lo+hi)/2);
          if ((mid+before[mid])*height<=offset) lo=mid;
          else hi=mid-1;
        }
        return lo;
      }
    };
  }
  window.VitrineTripDateGroups=Object.freeze({create});
})();
