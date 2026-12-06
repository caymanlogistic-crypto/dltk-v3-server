"""Complete order statuses and confirmed fields in the isolated International QA register."""

import argparse
from collections import Counter, defaultdict
from datetime import date
import json
from pathlib import Path
import re
import sys

import pymysql

from import_international_workbook import DB_NAME, DB_PORT, POSITION_LOOKUP, data_dump, normalize, verify_target


PROGRESS = {
    1:"Погружено", 2:"Отправлено", 3:"Прибыло", 4:"Выгружено",
    5:"Выезд с терминала", 6:"Выдано клиенту",
}
COLORS = {
    "Погружено":"#F7F2D2", "Отправлено":"#DFDBF1", "Прибыло":"#D8E6F4",
    "Выгружено":"#DCEAD4", "Выезд с терминала":"#CFE9E4", "Выдано клиенту":"#DCEAD4",
    "Не погружено":"#F7E1CB", "Отменено":"#F4D9DA",
}
EXPLICIT = {
    "выдан клиенту":"Выдано клиенту", "выдано клиенту":"Выдано клиенту",
    "погружен":"Погружено", "погружено":"Погружено",
    "не погружен":"Не погружено", "не погружено":"Не погружено",
    "отменен":"Отменено", "отменён":"Отменено", "отменено":"Отменено",
    "перевозка закрыта":"Перевозка закрыта",
    "забукирован":"Забукирован", "ждём место":"Ждём место",
}
RANK = {
    "loaded":1, "departed":2, "border_arrived":2, "border_departed":2,
    "sea_departed":2, "rail_handover":2, "rail_departed":2, "arrived":3, "rail_arrived":3,
    "unloaded_destination":4, "gate_out":5, "delivered":6,
}
QUANTITIES = {"П-ЖД","М-ЖД","П-море","АО ЦК (море+жд)","авто РФ",
              "2024  море+жд архив","Прямое море","жд 2024 архив","Прямое авто Китай Архив"}
TITLES = {"A":"Статус заявки","F":"Email клиента","L":"Тип контейнера","M":"Количество контейнеров",
          "R":"Тип перевозки","AB":"ETA"}


def source_stage(title, events, order_date, as_of):
    observed = []
    for kind,moment,_ in events:
        rank = (3 if title=="П-море" else 2) if kind=="sea_arrived" else RANK.get(kind)
        if rank and moment and 2020<=moment.year and moment.date()<=as_of and (not order_date or moment.date()>=order_date):
            observed.append((moment.date(),rank))
    highest = 0
    for day in sorted({moment for moment,_ in observed}):
        on_day = [rank for moment,rank in observed if moment==day]
        if min(on_day)<highest:
            return None
        highest = max(on_day)
    return highest


def common(values):
    values = set(values)
    return next(iter(values)) if len(values)==1 else None


def quantity(title,cells,details,known_types):
    type_entry = known_types.get(normalize(details.get("container_type","")))
    if title not in QUANTITIES or not type_entry or not type_entry[2]:
        return None
    col = POSITION_LOOKUP[title]["quantity"]
    cell = cells.get(col,{})
    value = cell.get("value")
    if cell.get("type")=="number" and 1<=value<=1000 and int(value)==value:
        return str(int(value))
    if cell.get("type")=="text":
        value=value.strip()
        if re.fullmatch(r"[1-9][0-9]{0,3}",value) and int(value)<=1000:
            return value
    return None


def eta(position,events):
    _,title,_,_,_,order_date,transport = position
    if title not in {"2024  море+жд архив","жд 2024 архив","Прямое море","авто РФ"} or transport not in {"S+R","RAIL","Авто РФ"}:
        return None
    candidates = [(moment,only_day) for kind,moment,only_day in events if kind=="rail_planned_arrival"]
    target = common(candidates)
    if not target:
        return None
    moment,only_day = target
    if not moment or moment.year<2020 or (order_date and moment.date()<order_date):
        return None
    return moment.strftime("%d.%m.%Y" if only_day else "%d.%m.%Y %H:%M")


class Register:
    def __init__(self,cur,table):
        self.cur,self.table=cur,table
        cur.execute("SELECT b.field_key,c.id,c.scope,c.kind FROM catalog_bindings b "
                    "JOIN catalogs c ON c.id=b.catalog_id WHERE b.table_id=%s AND b.field_key IN ('A','L','R') "
                    "AND NOT EXISTS(SELECT 1 FROM catalog_bindings x WHERE x.catalog_id=c.id AND x.table_id<>b.table_id)",
                    (table,))
        found=cur.fetchall()
        self.catalogs={field:catalog for field,catalog,scope,kind in found if scope=="local"}
        if len(found)!=3 or set(self.catalogs)!={"A","L","R"} or not any(field=="A" and kind=="status" for field,_,_,kind in found):
            raise RuntimeError("Unexpected local catalogs for the International register.")
        cur.execute("SELECT e.catalog_id,e.id,e.name,e.active FROM catalog_entries e "
                    "WHERE e.catalog_id IN (%s,%s,%s)", tuple(self.catalogs.values()))
        entries=defaultdict(dict)
        for catalog,entry,name,active in cur.fetchall():
            entries[catalog][normalize(name)]=(entry,name,bool(active))
        self.choices={field:entries[catalog] for field,catalog in self.catalogs.items()}
        cur.execute("SELECT p.record_id,p.source_row_id,s.name,r.source_row,r.cells,p.details,p.order_date,p.transport_kind,p.client_id "
                    "FROM international_positions p JOIN records o ON o.id=p.record_id "
                    "JOIN international_source_rows r ON r.id=p.source_row_id JOIN international_import_sheets s ON s.id=r.sheet_id "
                    "WHERE o.table_id=%s AND o.archived=p.is_archive ORDER BY p.source_row_id", (table,))
        self.positions=defaultdict(list)
        self.position_clients=defaultdict(list)
        for record,source,title,line,cells,details,order_date,transport,client in cur.fetchall():
            self.positions[record].append((source,title,line,json.loads(cells),json.loads(details),order_date,transport))
            self.position_clients[record].append(client)
        cur.execute("SELECT m.source_row_id,m.event_kind,m.event_at,m.date_only FROM international_milestones m "
                    "JOIN international_positions p ON p.source_row_id=m.source_row_id "
                    "JOIN records o ON o.id=p.record_id WHERE o.table_id=%s AND o.archived=p.is_archive", (table,))
        self.events=defaultdict(list)
        for source,*event in cur.fetchall():
            self.events[source].append(event)
        cur.execute("SELECT f.party_id,f.emails FROM international_party_facts f JOIN international_source_rows r ON r.id=f.source_row_id "
                    "JOIN international_import_sheets s ON s.id=r.sheet_id WHERE s.sheet_kind='directory' AND f.emails IS NOT NULL")
        self.emails=defaultdict(set)
        for party,value in cur.fetchall():
            self.emails[party].update(json.loads(value))
        cur.execute("SELECT v.record_id,v.field_key,v.revision,v.value,v.status_id FROM cell_versions v "
                    "JOIN records r ON r.id=v.record_id WHERE r.table_id=%s", (table,))
        self.versions={(record,field):(revision,value,status) for record,field,revision,value,status in cur.fetchall()}
        cur.execute("SELECT f.record_id,f.field_key,f.entry_id FROM record_references f JOIN records r ON r.id=f.record_id "
                    "WHERE r.table_id=%s", (table,))
        self.references={(record,field):entry for record,field,entry in cur.fetchall()}

    def status(self,positions,row,as_of):
        source = {normalize(pos[4].get("status","")) for pos in positions}
        if source != {""}:
            explicit = common(EXPLICIT.get(value) for value in source)
            if explicit and (not row or normalize(row) in source):
                return explicit,"явный статус в источнике"
            return None,"составной статус или примечание в источнике"
        if row:
            return None,"раньше внесённый статус"
        stages = [source_stage(title,self.events[source],order_date,as_of)
                  for source,title,_,_,_,order_date,_ in positions]
        if None in stages:
            return None,"противоречивый порядок этапов"
        if not all(stages):
            return None,"недостаточно фактических этапов по всем позициям"
        return PROGRESS[min(stages)],"общий подтверждённый этап"

    def catalog_choice(self,field,names):
        name = common(normalize(value) if value else None for value in names)
        found = self.choices[field].get(name)
        return found if found and found[2] else None

    def proposals(self,as_of):
        cur=self.cur
        cur.execute("SELECT id,row_num,archived,values_json,baseline_json FROM records "
                    "WHERE table_id=%s ORDER BY row_num",(self.table,))
        changes,review = [],[]
        counts = Counter()
        for record,index,archived,values,baseline in cur.fetchall():
            if record not in self.positions:
                continue
            row,original=json.loads(values),json.loads(baseline)
            positions=self.positions[record]
            category="archive" if archived else "active"
            counts[category+"_orders"]+=1
            status,reason=self.status(positions,row.get("A",""),as_of)
            update={}
            if status and "A" in row:
                entry = self.choices["A"].get(normalize(status))
                version = self.versions.get((record,"A"))
                if row["A"]!=original.get("A") or (version and version[0]>0):
                    counts[category+"_manual"]+=1
                elif entry and not entry[2]:
                    review.append((category,index,"статус уже в архиве справочника",positions))
                elif row["A"]!=status or not version or version[2]!=(entry[0] if entry else None):
                    update["A"]=(status,None,reason)
                    counts[category+"_"+status]+=1
                else:
                    counts[category+"_already"]+=1
            elif not row.get("A"):
                review.append((category,index,reason,positions))
            else:
                counts[category+"_existing_notes"]+=1
            types = self.catalog_choice("L",(pos[4].get("container_type") for pos in positions))
            transport = self.catalog_choice("R",(pos[6] for pos in positions))
            party = common(self.position_clients[record])
            email = common(self.emails.get(party,()))
            count = quantity(positions[0][1],positions[0][3],positions[0][4],self.choices["L"]) if len(positions)==1 else None
            eta_value = common(eta(pos,self.events[pos[0]]) for pos in positions)
            candidates={"F":(email,None),"L":(types[1],types[0]) if types else (None,None),
                        "M":(count,None),"R":(transport[1],transport[0]) if transport else (None,None),
                        "AB":(eta_value,None)}
            for field,(value,entry) in candidates.items():
                if (field in row and value and not row[field] and not original.get(field)
                    and (record,field) not in self.versions
                    and (record,field) not in self.references):
                    update[field]=(value,entry,"точное поле источника")
                    counts[category+"_"+field]+=1
            if update:
                changes.append((record,index,archived,row,original,update))
        return changes,review,counts

    def apply(self,changes):
        cur=self.cur
        for record,index,archived,before,baseline,updates in changes:
            cur.execute("SELECT archived,values_json,baseline_json FROM records WHERE id=%s AND table_id=%s FOR UPDATE",
                        (record,self.table))
            persisted=cur.fetchone()
            if not persisted or persisted[0]!=archived:
                raise RuntimeError("The order moved during reconciliation. Retry to use its current state.")
            stored,stored_base=map(json.loads,persisted[1:])
            delta={}
            for field,(value,entry,reason) in updates.items():
                cur.execute("SELECT revision,value,status_id FROM cell_versions WHERE record_id=%s AND field_key=%s FOR UPDATE",
                            (record,field))
                if tuple(cur.fetchone() or ())!=tuple(self.versions.get((record,field),())) or (
                    stored.get(field)!=before.get(field) or stored_base.get(field)!=baseline.get(field)):
                    raise RuntimeError("A target field changed concurrently. Retry the run to retain the edit.")
                if field=="A":
                    entry=self.status_entry(value)
                    cur.execute("INSERT INTO cell_versions(record_id,field_key,value,revision,active,status_id) "
                                "VALUES(%s,'A',%s,0,FALSE,%s) ON DUPLICATE KEY UPDATE value=VALUES(value),status_id=VALUES(status_id)",
                                (record,value,entry))
                elif entry:
                    cur.execute("INSERT INTO record_references(record_id,field_key,entry_id) VALUES(%s,%s,%s)",
                                (record,field,entry))
                delta[field]=value
                cur.execute("INSERT INTO change_history(actor_name,table_id,record_id,row_num,field_key,column_label,before_value,"
                            "after_value,action,category,operation_id) VALUES(%s,%s,%s,%s,%s,%s,%s,%s,'import','cell',%s)",
                            ("Сверка Excel",self.table,record,index,field,TITLES[field],data_dump(before.get(field)),
                             data_dump(value),"international_excel_statuses"))
            cur.execute("UPDATE records SET values_json=%s,baseline_json=%s WHERE id=%s",
                        (data_dump(stored|delta),data_dump(stored_base|delta),record))

    def status_entry(self,name):
        key=normalize(name)
        entry=self.choices["A"].get(key)
        if entry:
            if not entry[2]:
                raise RuntimeError("The status was archived during the reconciliation.")
            return entry[0]
        self.cur.execute("INSERT INTO catalog_entries(catalog_id,name,normalized,color) VALUES(%s,%s,%s,%s)",
                         (self.catalogs["A"],name,key,COLORS[name]))
        entry=(self.cur.lastrowid,name,True)
        self.choices["A"][key]=entry
        return entry[0]


def write_report(destination,as_of,counts,review):
    lines=["# Статусы и дополнительные поля «Международки»","",f"Сверка на {as_of:%d.%m.%Y}.","",
           "Статус берётся из явного поля источника или из наиболее продвинутого фактического этапа, подтверждённого для всех позиций заявки. "
           "Плановые даты, давние этапы без даты события и несопоставленные учётные строки не доказывают, что перевозка закрыта.","",
           "| Что заполнено | Рабочие | Архивные |","| --- | ---: | ---: |"]
    names = [*sorted(set(EXPLICIT.values()) | set(PROGRESS.values())),*(field for field in TITLES if field!="A")]
    for name in names:
        active,archive=counts["active_"+name],counts["archive_"+name]
        if active or archive:
            lines.append(f"| {TITLES.get(name,name)} | {active} | {archive} |")
    lines += ["","## Заявки без нового статуса",""]
    reasons=Counter(reason for _,_,reason,_ in review)
    for reason,total in reasons.most_common():
        lines.append(f"- {reason.capitalize()} — {total}.")
    lines += ["","### Исходные адреса",""]
    for category,row,reason,positions in review:
        refs=", ".join(f"{pos[1]} строка {pos[2]}" for pos in positions)
        lines.append(f"- {'Архив' if category=='archive' else 'Витрина'}, строка {row} — {reason}. {refs}.")
    destination.write_text("\n".join(lines)+"\n",encoding="utf-8")


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--profile",required=True,type=Path)
    parser.add_argument("--as-of",required=True,type=date.fromisoformat)
    parser.add_argument("--report",required=True,type=Path)
    parser.add_argument("--backup",type=Path)
    parser.add_argument("--apply",action="store_true")
    args=parser.parse_args()
    if args.report.suffix.lower()!=".md" or (args.backup and args.report.resolve()==args.backup.resolve()):
        parser.error("Choose a separate Markdown report.")
    if args.apply and (args.backup is None or not args.backup.is_file() or not args.backup.stat().st_size):
        parser.error("A private QA backup is required.")
    with pymysql.connect(read_default_file=str(args.profile/"db-admin.cnf"),
                         host="127.0.0.1",port=DB_PORT,database=DB_NAME,charset="utf8mb4",
                         autocommit=False,connect_timeout=3) as db:
        with db.cursor() as cur:
            table,_=verify_target(cur,args.profile)
            if args.apply:
                cur.execute("SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE")
                if json.loads(cur.fetchone()[0])!="dltk-workspace-v1":
                    raise RuntimeError("Unexpected workspace marker.")
            register=Register(cur,table)
            changes,review,counts=register.proposals(args.as_of)
            if args.apply:
                register.apply(changes)
        db.commit()
    write_report(args.report,args.as_of,counts,review)
    print(data_dump(dict(counts) | {"orders_to_update":len(changes),"status_review":len(review)}))
    return 0


if __name__=="__main__":
    sys.exit(main())
