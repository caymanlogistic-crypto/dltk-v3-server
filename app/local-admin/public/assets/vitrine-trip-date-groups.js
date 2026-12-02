'use strict';
(() => {
  function create(ids,withDayDrafts) {
    let markers=[], entries=[], dates=[], units=[], rowKeys=[], rowPositions=new Map();
    let days=new Map(), slots=new Map(), recordPositions=new Map();

    function replace(rowIds,nextMarkers) {
      markers=nextMarkers;
      entries=[];
      dates=[];
      units=[];
      rowKeys=[];
      rowPositions=new Map();
      days=new Map();
      slots=new Map();
      recordPositions=new Map();
      let index=0;
      function addRow(key) {
        rowPositions.set(key,rowKeys.length);
        rowKeys.push(key);
        entries.push(key);
      }
      for (const marker of markers) {
        days.set(marker.key,entries.length);
        entries.push(marker);
        const first=index;
        for (const end=index+marker.count;index<end;index++) {
          dates[index]=marker.key;
          units[index]=entries.length;
          recordPositions.set(String(rowIds[index]),index);
          addRow(String(rowIds[index]));
        }
        if (!withDayDrafts || !/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(marker.key)) continue;
        const base=Number(marker.key.replaceAll('-',''))*100;
        const free=Math.max(3,10-marker.count);
        for (let slot=1;slot<=free;slot++) {
          const key=String(-base-slot);
          slots.set(key,{key:marker.key,anchor:marker.rowId,index:first,units:entries.length,slot,free});
          addRow(key);
        }
      }
      for (;index<rowIds.length;index++) {
        units[index]=entries.length;
        addRow(String(rowIds[index]));
      }
    }

    function remove(previous,remaining) {
      const kept=new Set(remaining);
      let index=0;
      const next=markers.flatMap(marker=>{
        const group=previous.slice(index,index+marker.count).filter(id=>kept.has(id));
        index+=marker.count;
        if (!group.length && !/^\d{4}-\d{2}-\d{2}$/.test(marker.key)) return [];
        return [{...marker,rowId:group[0]??null,count:group.length}];
      });
      replace(remaining,next);
    }

    function reorderedManifest(ids,{before,after},today,filtered=false) {
      if (!markers.length) return null;
      const nextIds=[],nextMarkers=[];
      let index=0, matched=0, recalculatesStart=false;
      const firstDated=markers.find(marker=>marker.rowId!==null && /^\d{4}-\d{2}-\d{2}$/.test(marker.key))?.key;
      const lastDay=horizon(today);
      for (const marker of markers) {
        const group=ids.slice(index,index+marker.count);
        index+=marker.count;
        if (!Object.hasOwn(before,marker.key)) {
          nextIds.push(...group);
          nextMarkers.push(marker);
          continue;
        }
        if (group.join(',')!==before[marker.key].join(',')) return null;
        const moved=after[marker.key];
        matched++;
        if (!filtered && !moved.length && marker.key===firstDated && marker.key<today) recalculatesStart=true;
        if (moved.length || (!filtered && marker.key<=lastDay)) {
          nextMarkers.push({...marker,rowId:moved[0]??null,count:moved.length});
        }
        nextIds.push(...moved);
      }
      if (matched!==Object.keys(before).length || recalculatesStart) return null;
      return {rowIds:nextIds,tripDateGroups:nextMarkers,tripDateToday:today};
    }

    function neighboringTarget(id,down,canChangeDay) {
      const record=recordPositions.get(id);
      const day=dates[record];
      if (!day) return null;
      const step=down ? 1 : -1;
      const adjacent=dates[record+step];
      if (adjacent===day) return {target:Number(entries[units[record+step]]),date:day,after:down};
      if (!canChangeDay) return null;
      const group=markers[markers.findIndex(marker=>marker.key===day)+step];
      if (!group || !/^\d{4}-\d{2}-\d{2}$/.test(group.key)) return null;
      const unit=days.get(group.key)+(down ? 1 : group.count);
      return {target:group.count ? Number(entries[unit]) : null,date:group.key,after:!down};
    }

    function horizon(today) {
      const day=new Date(today+'T00:00:00Z');
      day.setUTCDate(day.getUTCDate()+7);
      return day.toISOString().slice(0,10);
    }

    let currentToday;
    function paintToday(divider) {
      const today=divider.dataset.tripDateKey===currentToday;
      divider.toggleAttribute('data-trip-today',today);
      divider.firstElementChild.firstElementChild.textContent=
        divider.dataset.tripDateLabel+(today ? ' — СЕГОДНЯ' : '');
    }
    function refreshToday(body) {
      const today=window.VitrineCalendar.todayKey();
      if (today!==currentToday) {
        currentToday=today;
        body.querySelectorAll('[data-trip-date-divider]').forEach(paintToday);
      }
      return today;
    }

    function rowsWithDividers(start,end,body,colspan,draftRow,recordRow) {
      refreshToday(body);
      const mounted=new Map(Array.from(body.querySelectorAll('[data-trip-date-divider]'),row=>[row.dataset.tripDateDivider,row]));
      return entries.slice(start,end).map(entry=>{
        if (typeof entry==='string') {
          if (slots.has(entry)) return draftRow(entry);
          return recordRow(Number(entry));
        }
        let divider=mounted.get(entry.key);
        if (!divider) {
          divider=document.createElement('tr');
          divider.dataset.tripDateDivider=entry.key;
          divider.setAttribute('aria-hidden','true');
          divider.insertCell().append(document.createElement('span'));
        }
        divider.firstElementChild.colSpan=colspan;
        divider.dataset.tripDateKey=entry.key;
        divider.dataset.tripDateLabel=entry.label;
        paintToday(divider);
        return divider;
      });
    }

    function firstRecord(unit) {
      let lo=0,hi=units.length;
      while (lo<hi) {
        const mid=Math.floor((lo+hi)/2);
        if (units[mid]<unit) lo=mid+1;
        else hi=mid;
      }
      return lo;
    }

    function pasteRows(anchor,count,insertBefore) {
      const day=slots.get(anchor)?.key ?? dates[recordPositions.get(anchor)];
      const divider=days.get(day);
      if (divider===undefined || !/^20\d{2}-\d{2}-\d{2}$/.test(day)) return null;
      const marker=entries[divider];
      const firstDraft=divider+1+marker.count;
      const free=withDayDrafts ? Math.max(3,10-marker.count) : 0;
      const first=insertBefore ? firstDraft : divider+1;
      const keys=entries.slice(first,firstDraft+free);
      const extra=new Map();
      const start=insertBefore ? 0 : keys.indexOf(anchor);
      for (let slot=free+1;withDayDrafts && keys.length<start+count;slot++) {
        const key='-'+day.replaceAll('-','')+String(slot).padStart(slot<=10 ? 2 : 4,'0');
        keys.push(key);
        extra.set(key,{key:day,anchor:marker.rowId});
      }
      return {day,keys,extra};
    }

    let initial=[];
    try { initial=JSON.parse(document.getElementById('vitrine-trip-date-groups').content); } catch {}
    replace(ids,initial);
    return {
      replace,remove,reorderedManifest,rowsWithDividers,refreshToday,firstRecord,neighboringTarget,pasteRows,
      get rowKeys(){return rowKeys;},
      get length(){return entries.length;},
      rowIndex:key=>rowPositions.get(key),
      dayUnits:key=>days.get(key),
      dayEndUnits(key) {
        const index=markers.findIndex(marker=>marker.key===key);
        return days.get(markers[index+1]?.key) ?? entries.length;
      },
      viewportEntry(unit) {
        const entry=entries[unit];
        if (typeof entry!=='string') return entry ? {day:entry.key} : null;
        const slot=slots.get(entry);
        return slot ? {day:slot.key} : {row:entry,day:dates[recordPositions.get(entry)]};
      },
      keyAt:index=>dates[index],
      draft:key=>slots.get(key),
      agrees:next=>JSON.stringify(next)===JSON.stringify(markers),
      units:index=>units[index]??entries.length,
      draftUnits:key=>slots.get(key).units,
      indexAt(offset,height) {
        return Math.max(0,firstRecord(Math.floor(offset/height)+1)-1);
      }
    };
  }
  window.VitrineTripDateGroups=Object.freeze({create});
})();
