'use strict';
(() => {
  const firstVacatedSlot=10000;
  function tailSize({canDraft,count,gaps,previousGaps}) {
    return canDraft ? Math.max(0,3-previousGaps,10-count-gaps) : 0;
  }
  function create(ids,withDayDrafts) {
    const dateMeta=document.getElementById('vitrine-trip-date-groups');
    const daysAhead=Number(dateMeta?.dataset.daysAhead ?? 0);
    const groupByMonth=dateMeta?.hasAttribute('data-group-by-month') ?? false;
    let markers=[], entries=[], dates=[], units=[], rowKeys=[], rowPositions=new Map();
    let days=new Map(), slots=new Map(), recordPositions=new Map(), dayRows=new Map(), tailStarts=new Map(), dayGeometry=new Map();
    let datedRequired=[];
    const slotKey=(day,number)=>'-'+day.replaceAll('-','')+String(number).padStart(number<=10 ? 2 : 4,'0');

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
      dayRows=new Map();
      tailStarts=new Map();
      dayGeometry=new Map();
      datedRequired=[];
      let index=0, previousMonth=null;
      function addRow(key) {
        rowPositions.set(key,rowKeys.length);
        rowKeys.push(key);
        entries.push(key);
      }
      for (const marker of markers) {
        const month=marker.month??null;
        const divider=groupByMonth ? month!==null && month!==previousMonth : marker.key!=='undated';
        previousMonth=month;
        days.set(marker.key,entries.length);
        if (divider) entries.push(marker);
        const first=index, start=entries.length;
        const canDraft=withDayDrafts && /^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/.test(marker.key);
        const gaps=canDraft ? marker.slots?.before??[] : [];
        const geometry={start:days.get(marker.key),count:marker.count,canDraft,gaps:gaps.length,
          previousGaps:gaps.filter(([,slot])=>slot<firstVacatedSlot).length,next:marker.slots?.next??1};
        const tail=Math.min(tailSize(geometry),Math.max(0,firstVacatedSlot-geometry.next));
        const free=gaps.length+tail;
        const vacatedLabels=new Map();
        if (geometry.previousGaps<gaps.length) {
          const reserved=gaps.map(([,slot])=>slot).sort((a,b)=>a-b);
          const used=new Set(reserved);
          for (let slot=geometry.next;slot<geometry.next+tail;slot++) used.add(slot);
          let label=1;
          for (const slot of reserved) {
            if (slot<firstVacatedSlot) continue;
            while (used.has(label)) label++;
            vacatedLabels.set(slot,label++);
          }
        }
        let gap=0, empty=0, next=marker.slots?.next??1;
        function addSlot(number) {
          const key=slotKey(marker.key,number);
          slots.set(key,{key:marker.key,anchor:marker.rowId,index:first,units:entries.length,slot:++empty,free,number,
            label:vacatedLabels.get(number)??number});
          addRow(key);
        }
        for (let before=0;before<=marker.count;before++) {
          while(gap<gaps.length && gaps[gap][0]===before) addSlot(gaps[gap++][1]);
          if (before===marker.count) break;
          dates[index]=marker.key;
          units[index]=entries.length;
          const key=String(rowIds[index]);
          recordPositions.set(key,index++);
          addRow(key);
        }
        geometry.tailStart=entries.length;
        for (let i=0;i<tail;i++) addSlot(next++);
        geometry.end=entries.length;
        dayGeometry.set(marker.key,geometry);
        if (/^\d{4}-\d{2}-\d{2}$/.test(marker.key) && (geometry.count || geometry.gaps)) datedRequired.push(marker.key);
        dayRows.set(marker.key,entries.slice(start));
        tailStarts.set(marker.key,next);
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
        const old=previous.slice(index,index+marker.count);
        const group=old.filter(id=>kept.has(id));
        index+=marker.count;
        if (!group.length && !marker.keepWhenEmpty && (groupByMonth || !/^\d{4}-\d{2}-\d{2}$/.test(marker.key))) return [];
        const projected={...marker,rowId:group[0]??null,count:group.length};
        if (marker.slots) {
          const positions=[0];
          for (const id of old) positions.push(positions[positions.length-1]+Number(kept.has(id)));
          projected.slots={...marker.slots,before:marker.slots.before.map(([before,slot])=>[positions[before],slot])};
        }
        return [projected];
      });
      replace(remaining,next);
    }

    function reorderedManifest(ids,{before,after,slots:nextSlots={}},today,filtered=false) {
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
        const layout=nextSlots[marker.key];
        if ((marker.slots && !layout) || group.join(',')!==before[marker.key].join(',')) return null;
        const moved=after[marker.key];
        const hasGaps=Boolean(layout?.before.length);
        matched++;
        if (!filtered && !moved.length && !hasGaps && marker.key===firstDated && marker.key<today) recalculatesStart=true;
        if (moved.length || (!filtered && (hasGaps || /^\d{4}-\d{2}-\d{2}$/.test(marker.key) && marker.key<=lastDay))) {
          nextMarkers.push({...marker,rowId:moved[0]??null,count:moved.length,...(layout ? {slots:layout} : {})});
        }
        nextIds.push(...moved);
      }
      if (matched!==Object.keys(before).length || recalculatesStart) return null;
      return {rowIds:nextIds,tripDateGroups:nextMarkers,tripDateToday:today};
    }

    function dragLayout(source, target, filtered, today) {
      const sourceSlot=slots.get(source);
      const record=recordPositions.get(source), from=dates[record], sourceUnit=sourceSlot?.units ?? units[record];
      if (sourceUnit===undefined) return null;
      if (groupByMonth) {
        const boundary=target?.boundary??sourceUnit;
        return {offset:unit=>target ? Number(unit>=boundary)-Number(unit>sourceUnit) : 0,
          gapOffset:height=>unitOffset(boundary,height)-Number(sourceUnit<boundary)*height};
      }
      if (!target) return {destination:sourceUnit,offset:()=>0};
      if (sourceSlot || !from || !/^\d{4}-\d{2}-\d{2}$/.test(from)) {
        const boundary=target.boundary+Number(Boolean(target.slotKey && target.after));
        const destination=boundary-Number(sourceUnit<boundary);
        return {destination,offset:unit=>Number(unit>=boundary)-Number(unit>sourceUnit)};
      }
      const {day, boundary, slotKey}=target;
      const slot=slots.get(slotKey);
      const changes=[];
      for (const key of new Set([from,day])) {
        let geometry=dayGeometry.get(key);
        if (!geometry) return null;
        const removes=key===from, receives=key===day;
        const next={...geometry,count:geometry.count-Number(removes)+Number(receives)};
        let ranks=next.count-geometry.count;
        if (receives && slot) {
          if (slot.units<geometry.tailStart) {
            next.gaps--;
            if (slot.number<firstVacatedSlot) next.previousGaps--;
            ranks--;
          } else {
            const leading=slot.units-geometry.tailStart;
            next.gaps+=leading;
            next.previousGaps+=leading;
            next.next+=leading+1;
            ranks+=leading;
          }
        }
        let disappears=!next.count && filtered && !receives;
        if (!filtered && today && !next.count && !next.gaps && !receives) {
          disappears=key>horizon(today);
          if (key===datedRequired[0] && key<today) {
            // Continuous windows begin at the first day with saved data or at Today.
            const first=[day,today,datedRequired[1]].filter(Boolean).sort()[0];
            const firstUnit=dayGeometry.get(first)?.start;
            if (firstUnit!==undefined && firstUnit>geometry.start) {
              disappears=true;
              geometry={...geometry,end:firstUnit};
            }
          }
        }
        const newTail=Math.min(tailSize(next),Math.max(0,firstVacatedSlot-next.next));
        const end=disappears ? geometry.start : geometry.tailStart+ranks+newTail;
        changes.push({key,geometry,removes,receives,end,disappears});
      }
      let destination=boundary-Number(from===day && sourceUnit<boundary);
      for (const change of changes) {
        if (change.key!==day && change.geometry.start<boundary) destination+=change.end-change.geometry.end;
      }
      function offset(unit) {
        let shift=0;
        for (const {geometry,removes,receives,end,disappears} of changes) {
          if (unit<geometry.start) continue;
          if (unit>=geometry.end) {
            shift+=end-geometry.end;
            continue;
          }
          if (disappears || (receives && slot?.units===unit)) return null;
          const local=Number(receives && !slot && unit>=boundary)-Number(removes && unit>sourceUnit);
          if (unit>=geometry.tailStart && unit+local>=end) return null;
          shift+=local;
        }
        return shift;
      }
      return {destination,offset};
    }

    function dragTarget(unit,after) {
      const entry=entries[unit];
      if (typeof entry!=='string') {
        return entry ? {unit,day:entry.key,boundary:dayGeometry.get(entry.key).tailStart,row:null,after} : null;
      }
      const slot=slots.get(entry);
      if (slot) return {unit,day:slot.key,boundary:unit,row:null,slotKey:entry,after};
      return {unit,day:dates[recordPositions.get(entry)]??'flat',boundary:unit+Number(after),row:Number(entry),after};
    }

    function neighboringTarget(id,down,canChangeDay) {
      const record=recordPositions.get(id);
      const step=down ? 1 : -1;
      const slot=slots.get(id);
      const day=slot?.key ?? dates[record] ?? 'flat';
      if (slot || !dates[record] || !/^\d{4}-\d{2}-\d{2}$/.test(day)) {
        const current=slot?.units ?? units[record];
        const target=dragTarget(current+step,down);
        if (!target || (target.day!==day && (!slot || !canChangeDay))) return null;
        return {target:target.row,date:target.day,after:down,...(target.slotKey ? {draftSlot:Number(target.slotKey)} : {})};
      }
      const adjacent=dates[record+step];
      if (adjacent===day) return {target:Number(entries[units[record+step]]),date:day,after:down};
      if (!canChangeDay) return null;
      const group=markers[markers.findIndex(marker=>marker.key===day)+step];
      if (!group || !/^\d{4}-\d{2}-\d{2}$/.test(group.key)) return null;
      const first=recordPositions.get(String(group.rowId));
      const unit=units[first+(down ? 0 : group.count-1)];
      return {target:group.count ? Number(entries[unit]) : null,date:group.key,after:!down};
    }

    function horizon(today) {
      const day=new Date(today+'T00:00:00Z');
      day.setUTCDate(day.getUTCDate()+daysAhead);
      return day.toISOString().slice(0,10);
    }

    function groupSlotProjection(day) {
      return entries[days.get(day)]?.slots??null;
    }

    let currentToday;
    function paintToday(divider) {
      const key=divider.dataset.tripDateKey;
      const today=groupByMonth ? key.slice(0,7)===currentToday.slice(0,7) : key===currentToday;
      divider.toggleAttribute('data-trip-today',today);
      const label=divider.firstElementChild.firstElementChild;
      label.firstChild.nodeValue=divider.dataset.tripDateLabel+(today && !groupByMonth ? ' — СЕГОДНЯ' : '');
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
          const label=document.createElement('span');
          label.append(document.createTextNode(''));
          if (entry.summary!==undefined) label.append(document.createElement('small'));
          else divider.setAttribute('aria-hidden','true');
          divider.insertCell().append(label);
        }
        divider.firstElementChild.colSpan=colspan;
        divider.dataset.tripDateKey=entry.key;
        divider.dataset.tripDateLabel=entry.label;
        paintToday(divider);
        if (entry.summary!==undefined) {
          divider.dataset.tripMonthSummary=entry.summary;
          const label=divider.firstElementChild.firstElementChild;
          label.lastElementChild.textContent=' · '+entry.summary;
          label.title=label.textContent;
        }
        return divider;
      });
    }

    function unitOffset(unit,height) {
      return unit*height;
    }

    function unitAtOffset(position,height) {
      return Math.floor(position/height);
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
      const saved=dayRows.get(day);
      const keys=insertBefore ? saved.filter(key=>slots.has(key)) : [...saved];
      const extra=new Map();
      const start=insertBefore ? 0 : keys.indexOf(anchor);
      const firstExtra=tailStarts.get(day);
      const usedLabels=new Set(saved.map(key=>slots.get(key)?.label));
      let label=firstExtra;
      for (let slot=firstExtra;withDayDrafts && slot<firstVacatedSlot && keys.length<start+count;slot++) {
        const key=slotKey(day,slot);
        keys.push(key);
        while (usedLabels.has(label)) label++;
        extra.set(key,{key:day,anchor:marker.rowId,label:label++});
      }
      return {day,keys,extra};
    }

    let initial=[];
    try { initial=JSON.parse(dateMeta.content); } catch {}
    replace(ids,initial);
    return {
      replace,remove,reorderedManifest,rowsWithDividers,refreshToday,groupSlotProjection,firstRecord,neighboringTarget,pasteRows,
      offset:unitOffset,unitAtOffset,
      get rowKeys(){return rowKeys;},
      get length(){return entries.length;},
      rowIndex:key=>rowPositions.get(key),
      dayUnits:key=>days.get(key),
      dragLayout,
      dragTarget,
      rowUnit:key=>slots.get(key)?.units ?? units[recordPositions.get(key)],
      matchesMounted(unit,row) {
        const entry=entries[unit];
        if (typeof entry==='string') return row.dataset.rowNumber===entry;
        return Boolean(entry && row.dataset.tripDateDivider===entry.key && row.dataset.tripDateLabel===entry.label &&
          row.dataset.tripMonthSummary===entry.summary);
      },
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
        return Math.max(0,firstRecord(unitAtOffset(offset,height)+1)-1);
      }
    };
  }
  window.VitrineTripDateGroups=Object.freeze({create});
})();
