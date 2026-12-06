"""Reconcile the International workbook against the Vitrine in the isolated QA profile."""

import argparse
from collections import Counter, defaultdict
from datetime import datetime
from hashlib import sha256
import json
from pathlib import Path
import re
import sys

import pymysql

from import_international_workbook import (
    AMOUNTS, DB_NAME, DB_PORT, MILESTONES, POSITION_LOOKUP, QUOTES,
    data_dump, filled, normalize, read_source, shown, verify_target,
)


PARTY_FIELDS = {"client":"E", "agent":"I", "carrier":"J"}
LOCATION_COLUMNS = {
    "авто РФ": dict(T=("S","AH"), V=("V","AN")),
    "2024  море+жд архив": dict(T=("R","AG"), V=("U","AM")),
    "Сборки архив": dict(T=("R","AG"), V=("U","AM")),
    "Прямое авто Китай Архив": dict(T=("R","AG"), V=("U","AM")),
    "Прямое море": dict(T=("Q",), V=("Y",)),
    "жд 2024 архив": dict(T=("Q",), V=("Y",)),
}
CELL_EVENTS = {
    "Y":{"pickup"},
    "Z":{"planned_departure","rail_planned_departure","sea_planned_departure"},
    "AA":{"departed","rail_departed","sea_departed"},
    "AC":{"arrived","rail_arrived","sea_arrived"},
    "AD":{"customs_release","rail_handover"},
    "AE":{"gate_out"},
}
CATALOG_LABELS = {
    "E":"Клиенты", "I":"Агенты", "J":"Перевозчики и линии", "T":"Локации",
}
COMMENT = re.compile(
    r"\b(?:отмен[а-яё]*|ожида[а-яё]*|не указан[а-яё]*|нет данных|в работе|в процессе|"
    r"информация|уточн[а-яё]*|проверить|тест|демо|смотри(?:те)?|без имени)\b", re.I
)
SEVERAL_VALUES = re.compile(r"[\r\n;]|\s[/+]\s")
LOCATION_CODE = re.compile(r"\s+\([A-Z]{2}[A-Z0-9]{3}\)$")
WRONG_CARRIER = "Морская линия: отмена"
NON_CONTAINER_TYPES = {"auto","авто","85м3","120m3","тралл"}
SOURCE_FIELDS = {
    "Запросы": dict(A="quote_number",B="client",C="transport_profile",D="acceptance",F="manager",
                    J="refusal_reason",K="comment",M="acceptance_elapsed",N="quote_elapsed",
                    O="logistician",P="logistician_score",Q="contact"),
    "Настя заявки": dict(B="quote_number",C="client",D="transport_profile",E="client_order_number",
                        F="order_1c",H="info",L="upd",M="vat_0",R="comment"),
    "Клиенты": dict(A="client",B="inn",C="contact",D="contact"),
    "авто РФ": dict(E="pieces",G="transport_reported",J="vessel_voyage",Q="sender",R="consignee",
                   AB="port_storage_days",AC="bill_of_lading",AD="telex_release",AE="seal_number",
                   AF="rail_carrier",AG="railcar_number",AM="export_declaration",AQ="transit_time",
                   BB="distance_to_station",BC="logistician",BD="manager",BE="container_owner",
                   BF="cargo_address_contact",BG="comment"),
    "П-авто": dict(E="truck_number",F="driver_details"),
    "AIR,LTL,LCL": dict(E="vehicle_number",F="transport_reported",S="cargo_plan",T="cargo_actual"),
}
ARCHIVE_SEA_FIELDS = dict(F="transport_reported",G="shipping_line",I="vessel_voyage",P="sender",
                          Q="consignee",AA="port_storage_days",AB="bill_of_lading",AC="telex_release",
                          AD="seal_number",AE="rail_carrier",AF="railcar_number",AP="transit_time",
                          BA="distance_to_station",BB="logistician",BD="container_owner",
                          BE="cargo_address_contact",BF="comment")
ARCHIVE_RAIL_FIELDS = dict(D="pieces",F="transport_reported",G="china_carrier",H="russia_carrier",
                           M="seal_number",N="railcar_number",
                           X="export_declaration",AB="transit_time",AK="distance_to_station",
                           AL="logistician",AN="container_owner",AO="cargo_address_contact",AP="comment",
                           AQ="closing_document_status",AR="invoice_number")


def catalog_key(name):
    return " ".join(name.split()).lower()


def clean_label(name):
    return (" ".join(name.split()) if 1 <= len(name) <= 160 and any(ch.isalpha() for ch in name)
            and not SEVERAL_VALUES.search(name) and not COMMENT.search(name)
            and not re.search(r"https?://|@|\+?\d[ ()-]{0,3}(?:\d[ ()-]{0,3}){8,}",name)
            and catalog_key(name) not in {"нет","nan","n/a","none","null","неизвестно","клиент","агент","перевозчик"}
            else "")


def audit_source(cur, path):
    digest = sha256(path.read_bytes()).hexdigest()
    cur.execute("SELECT id,sha256 FROM international_import_batches")
    (batch,stored), = cur.fetchall()
    if stored != digest:
        raise RuntimeError("The Excel SHA-256 differs from the imported source.")
    source = read_source(path)
    if sha256(path.read_bytes()).hexdigest() != digest:
        raise RuntimeError("The Excel file changed during verification.")
    cur.execute("SELECT name,sheet_kind,visibility,headings FROM international_import_sheets WHERE batch_id=%s", (batch,))
    sheets = {name:(kind,visibility,json.loads(headings)) for name,kind,visibility,headings in cur.fetchall()}
    if sheets != {sheet["name"]:(sheet["kind"],sheet["visibility"],sheet["headings"]) for sheet in source}:
        raise RuntimeError("The Excel sheet set, headers or visibility differ.")
    cur.execute("SELECT s.name,r.source_row,r.row_kind,r.cells FROM international_source_rows r "
                "JOIN international_import_sheets s ON s.id=r.sheet_id WHERE s.batch_id=%s", (batch,))
    rows = {(name,num):(kind,json.loads(cells)) for name,num,kind,cells in cur.fetchall()}
    excel = {(sheet["name"],row["number"]):(row["kind"],row["cells"]) for sheet in source for row in sheet["rows"]}
    if rows != excel:
        raise RuntimeError("Captured Excel values differ from the database.")
    return {"sheets":len(sheets),"rows":len(rows),"cells":sum(len(cells) for _,cells in rows.values())}


def semantics(title):
    fields = {col:field for field,cols in POSITION_LOOKUP.get(title,{}).items()
              for col in cols.split(",") if col!="-"}
    for mapping,prefix in ((MILESTONES,"date_"),(AMOUNTS,"amount_")):
        fields.update((col,kind if kind=="tracking" else prefix+kind)
                      for col,kind in (part.split(":") for part in mapping.get(title,"").split()))
    if title in QUOTES and title!="Запросы":
        fields.update(A="quote_number",B="client",C="transport_profile",D="feedback",E="comment")
    if title in ("2024  море+жд архив","Сборки архив","Прямое авто Китай Архив"):
        fields.update(ARCHIVE_SEA_FIELDS)
        fields["AL"] = "distance_to_station" if title=="2024  море+жд архив" else "export_declaration"
        fields["D"] = "pieces"
    if title in ("Прямое море","жд 2024 архив"):
        fields.update(ARCHIVE_RAIL_FIELDS)
    if title=="Сборки архив":
        fields.pop("A",None)
        fields["D"] = "waybill_number"
    if title in ("М-ЖД","П-море","АО ЦК (море+жд)"):
        fields["E" if title=="П-море" else "F"] = "ks_number_source"
    if title in ("М-ЖД","АО ЦК (море+жд)"):
        fields["R" if title=="М-ЖД" else "P"] = "st_dd_source"
    fields.update(SOURCE_FIELDS.get(title,{}))
    for col in LOCATION_COLUMNS.get(title,{}).get("T",()):
        fields[col] = "origin"
    for col in LOCATION_COLUMNS.get(title,{}).get("V",()):
        fields[col] = "destination"
    return fields


def value_tuple(row, field, cell):
    kind,value = cell["type"],cell["value"]
    return (row,field,kind,value if kind=="text" else None,value if kind=="number" else None,
            datetime.fromisoformat(value) if kind in {"date","datetime"} else None,
            value if kind=="time" else None,value if kind=="duration" else None,
            value if kind=="boolean" else None,value if kind=="error" else None,
            cell.get("formula"),cell.get("format"))


def project_source(cur, expected_cells, apply):
    cur.execute("SELECT id,name,headings FROM international_import_sheets ORDER BY id")
    sheets = cur.fetchall()
    cur.execute("SELECT id,sheet_id,cells FROM international_source_rows ORDER BY id")
    rows = defaultdict(list)
    for row,sheet,cells in cur.fetchall():
        rows[sheet].append((row,json.loads(cells)))
    planned = []
    for sheet,name,headings in sheets:
        headings = json.loads(headings)
        columns = dict.fromkeys([*headings,*(col for _,cells in rows[sheet] for col in cells)])
        rules = semantics(name)
        planned.append((sheet,headings,columns,rules))
    total_fields = sum(len(columns) for _,_,columns,_ in planned)
    semantic_fields = sum(sum(col in rules for col in columns) for _,_,columns,rules in planned)
    result = {"fields":total_fields,"semantic_fields":semantic_fields,"typed_values":expected_cells}
    if not apply:
        return result,{}
    cur.execute("SELECT COUNT(*) FROM international_workbook_fields")
    n_fields = cur.fetchone()[0]
    cur.execute("SELECT COUNT(*) FROM international_workbook_values")
    n_cells = cur.fetchone()[0]
    if n_fields or n_cells:
        if (n_fields,n_cells)!=(total_fields,expected_cells):
            raise RuntimeError("The typed Excel tables contain a partial projection.")
        cur.execute("SELECT id,sheet_id,source_column,heading,semantic_key FROM international_workbook_fields")
        previous = {(sheet,col):(field,heading,semantic) for field,sheet,col,heading,semantic in cur.fetchall()}
        changes = []
        for sheet,headings,columns,rules in planned:
            for col in columns:
                field,heading,semantic = previous[sheet,col]
                if heading!=headings.get(col):
                    raise RuntimeError("Typed column heading differs from the original Excel.")
                if semantic!=rules.get(col):
                    changes.append((rules.get(col),field))
        if changes:
            cur.executemany("UPDATE international_workbook_fields SET semantic_key=%s WHERE id=%s",changes)
        return result,{"semantic_fields_updated":len(changes)} if changes else {}
    for sheet,headings,columns,rules in planned:
        cur.executemany("INSERT INTO international_workbook_fields(sheet_id,source_column,heading,semantic_key) VALUES(%s,%s,%s,%s)",
                        [(sheet,col,headings.get(col),rules.get(col)) for col in columns])
        cur.execute("SELECT source_column,id FROM international_workbook_fields WHERE sheet_id=%s", (sheet,))
        by_column = dict(cur.fetchall())
        payload = [value_tuple(row,by_column[col],cell) for row,cells in rows[sheet] for col,cell in cells.items()]
        if payload:
            cur.executemany("INSERT INTO international_workbook_values(source_row_id,field_id,value_type,text_value,numeric_value,"
                            "temporal_value,clock_value,duration_seconds,bool_value,error_code,formula,number_format) "
                            "VALUES(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)", payload)
    cur.execute("SELECT COUNT(*) FROM international_workbook_values")
    if cur.fetchone()[0]!=expected_cells:
        raise RuntimeError("Typed column values do not cover the source Excel.")
    return result,{"typed_values_added":expected_cells}


def location_names(title, cells):
    for field in ("T","V"):
        for col in LOCATION_COLUMNS.get(title,{}).get(field,()):
            if filled(cells,col) and cells[col]["type"] == "text":
                name = clean_label(shown(cells,col))
                if name:
                    yield field, col, name


def unique_value(values):
    by_name = {}
    for value in values:
        if value:
            by_name.setdefault(normalize(value),value)
    return next(iter(by_name.values())) if len(by_name) == 1 else ""


class Reconciliation:
    def __init__(self, cur, table, apply):
        self.cur, self.table, self.apply = cur, table, apply
        self.counts = Counter()
        self.recheck = defaultdict(set)
        cur.execute("SELECT b.field_key,b.catalog_id,c.scope,c.kind FROM catalog_bindings b "
                    "JOIN catalogs c ON c.id=b.catalog_id WHERE b.table_id=%s", (table,))
        self.catalogs = {field:catalog for field,catalog,scope,kind in cur.fetchall() if scope=="local"}
        if not set(CATALOG_LABELS) <= self.catalogs.keys() or self.catalogs["T"] != self.catalogs.get("V"):
            raise RuntimeError("Unexpected catalog bindings for International.")
        self.catalog_entries = defaultdict(dict)
        cur.execute("SELECT DISTINCT e.catalog_id,e.normalized,e.id,e.name,e.active FROM catalog_entries e "
                    "JOIN catalog_bindings b ON b.catalog_id=e.catalog_id WHERE b.table_id=%s ORDER BY e.id", (table,))
        for catalog,key,entry,name,active in cur.fetchall():
            self.catalog_entries[catalog][key] = (entry,name,active)
        self.before = {field:sum(bool(item[2]) for item in self.catalog_entries[self.catalogs[field]].values())
                       for field in CATALOG_LABELS}
        self.party_entries = {}

    def location_entry(self,name):
        entries = self.catalog_entries[self.catalogs["T"]]
        direct = entries.get(catalog_key(name))
        if direct:
            return direct if direct[2] else None
        matching = [entry for entry in entries.values()
                    if entry[2] and catalog_key(LOCATION_CODE.sub("",entry[1]))==catalog_key(name)]
        return matching[0] if len(matching)==1 else None

    def add_label(self, field, name):
        catalog = self.catalogs[field]
        key = catalog_key(name)
        existing = self.catalog_entries[catalog].get(key)
        if existing:
            return existing if existing[2] else None
        # Match the SQL unique index as well as the PHP catalog key. An accent-insensitive
        # collision is not proof that the two source names refer to the same party.
        cur = self.cur
        cur.execute("SELECT id FROM catalog_entries WHERE catalog_id=%s AND normalized=%s", (catalog,key))
        if cur.fetchone():
            return None
        if self.apply:
            cur.execute("INSERT INTO catalog_entries(catalog_id,name,normalized) VALUES(%s,%s,%s)",
                        (catalog,name,key))
        result = (cur.lastrowid if self.apply else -1, name, True)
        self.catalog_entries[catalog][key] = result
        self.counts["catalog_"+field] += 1
        return result

    def load_positions(self):
        cur = self.cur
        cur.execute("SELECT p.source_row_id,p.record_id,p.is_archive,p.client_id,p.agent_id,p.carrier_id,p.details,"
                    "s.name,r.source_row,r.cells FROM international_positions p "
                    "JOIN international_source_rows r ON r.id=p.source_row_id "
                    "JOIN international_import_sheets s ON s.id=r.sheet_id ORDER BY p.source_row_id")
        for source,record,archive,client,agent,carrier,details,title,line,cells in cur.fetchall():
            yield source,record,archive,client,agent,carrier,json.loads(details),title,line,json.loads(cells)

    def sync_catalogs(self, positions):
        cur = self.cur
        evidence = defaultdict(set)
        for source,record,archive,client,agent,carrier,details,title,line,cells in positions:
            for party in (client,agent,carrier,*details.get("carrier_ids",[])):
                if party:
                    evidence[party].add((title,line))
            for field,col,name in location_names(title,cells):
                if not self.location_entry(name) and not self.add_label("T",name):
                    self.recheck["Локация совпадает с архивным значением или вариантом написания"].add((title,line,col))
        cur.execute("SELECT p.id,s.name,r.source_row FROM international_parties p JOIN international_party_facts f ON f.party_id=p.id "
                    "JOIN international_source_rows r ON r.id=f.source_row_id JOIN international_import_sheets s ON s.id=r.sheet_id "
                    "WHERE s.sheet_kind='directory'")
        for party,title,line in cur.fetchall():
            evidence[party].add((title,line))
        cur.execute("SELECT a.client_id,s.name,r.source_row FROM international_account_entries a "
                    "JOIN international_source_rows r ON r.id=a.source_row_id "
                    "JOIN international_import_sheets s ON s.id=r.sheet_id WHERE a.client_id IS NOT NULL")
        for party,title,line in cur.fetchall():
            evidence[party].add((title,line))
        cur.execute("SELECT p.id,s.name,r.source_row FROM international_quotes q "
                    "JOIN international_parties p ON p.id=q.client_id JOIN international_source_rows r ON r.id=q.source_row_id "
                    "JOIN international_import_sheets s ON s.id=r.sheet_id")
        repeated_quotes = defaultdict(set)
        for party,title,line in cur.fetchall():
            repeated_quotes[party].add((title,line))
        for party,sources in repeated_quotes.items():
            if len(sources) >= 2:
                evidence[party].update(sources)

        cur.execute("SELECT id,party_role,name,catalog_entry_id FROM international_parties ORDER BY id")
        for party,role,original,linked in cur.fetchall():
            field = PARTY_FIELDS.get(role)
            if not field:
                continue
            name = clean_label(original)
            existing = self.catalog_entries[self.catalogs[field]].get(catalog_key(original))
            if name and existing and existing[2]:
                entry = existing
            elif name and (evidence.get(party) or role=="client" and re.match(r"^(?:ООО|ИП|АО|ПАО|ЗАО|LLC|LTD)\s+\S",name,re.I)):
                entry = self.add_label(field,name)
            else:
                entry = None
            if not entry:
                self.counts["pending_"+field] += 1
                category = "Название из одного запроса без подтверждения" if party not in evidence else "Название контрагента требует проверки"
                for title,line in evidence.get(party) or repeated_quotes.get(party,()):
                    self.recheck[category].add((title,line,""))
                continue
            self.party_entries[party] = entry
            if linked is None:
                self.counts["party_links"] += 1
                if self.apply:
                    cur.execute("UPDATE international_parties SET catalog_entry_id=%s WHERE id=%s AND catalog_entry_id IS NULL",
                                (entry[0],party))

    def sync_rows(self, positions):
        cur = self.cur
        groups = defaultdict(list)
        for pos in positions:
            if pos[1]:
                groups[pos[1]].append(pos)
        cur.execute("SELECT p.record_id,m.event_kind,m.event_at,m.date_only,s.name,r.source_row,m.source_field "
                    "FROM international_milestones m JOIN international_positions p ON p.source_row_id=m.source_row_id "
                    "JOIN international_source_rows r ON r.id=p.source_row_id "
                    "JOIN international_import_sheets s ON s.id=r.sheet_id "
                    "WHERE p.record_id IS NOT NULL")
        milestones = defaultdict(list)
        for record,*row in cur.fetchall():
            milestones[record].append(row)
        cur.execute("SELECT id,archived,values_json,baseline_json FROM records WHERE table_id=%s ORDER BY id", (self.table,))
        records = cur.fetchall()
        cur.execute("SELECT v.record_id,v.field_key FROM cell_versions v "
                    "JOIN records r ON r.id=v.record_id WHERE r.table_id=%s AND v.revision>0", (self.table,))
        edited = set(cur.fetchall())
        cur.execute("SELECT ref.record_id,ref.field_key FROM record_references ref "
                    "JOIN records r ON r.id=ref.record_id WHERE r.table_id=%s", (self.table,))
        references = set(cur.fetchall())
        for record,archive,current,baseline in records:
            if record not in groups:
                continue
            positions = groups[record]
            row,original = json.loads(current),json.loads(baseline)
            proposed = self.row_values(positions,milestones[record])
            additions = {field:value for field,value in proposed.items()
                         if field in row and not row[field] and not original.get(field) and (record,field) not in edited}
            corrections = self.source_corrections(record,row,original,positions,edited,bool(archive))
            new_refs = self.row_references(record,row | additions | corrections,edited,references)
            if additions:
                self.counts["archive_rows" if archive else "active_rows"] += 1
                self.counts.update("field_"+field for field in additions)
            self.counts["cell_references"] += len(new_refs)
            self.counts.update("corrected_"+field for field in corrections)
            if self.apply and (additions or new_refs or corrections):
                self.write_row(record,row,original,additions | corrections,new_refs,corrections)

    def source_corrections(self, record, row, original, positions, edited, archive):
        report_fields = {}
        if row.get("J")==WRONG_CARRIER and any(pos[7]=="авто РФ" and
                catalog_key(shown(pos[9],"H")) in {"отмена",catalog_key(WRONG_CARRIER)} for pos in positions):
            report_fields["J"] = ("В поле перевозчика был комментарий об отмене","H")
        if archive and catalog_key(row.get("L") or "") in NON_CONTAINER_TYPES and any(
                catalog_key(pos[6].get("container_type") or "")==catalog_key(row["L"]) for pos in positions):
            report_fields["L"] = ("В поле типа контейнера был вид автомобиля или его объём","")
        if all(pos[7]=="авто РФ" for pos in positions):
            for field,source,title in (
                ("Y","N","В поле Pickup была дата готовности груза"),
                ("AB","W","В поле ETA была неоднозначная дата прибытия в порт отправления"),
                ("AN","AC","В поле накладной был номер коносамента"),
            ):
                if row.get(field) and row[field]==unique_value(shown(pos[9],source) for pos in positions):
                    report_fields[field] = (title,source)
        corrections = {}
        for field,(reason,col) in report_fields.items():
            if (record,field) not in edited and row[field]==original.get(field):
                corrections[field] = ""
                self.recheck[reason].update((pos[7],pos[8],col) for pos in positions)
        return corrections

    def archive_misclassified_carrier(self):
        catalog = self.catalogs["J"]
        entry = self.catalog_entries[catalog].get(catalog_key(WRONG_CARRIER))
        if not entry or not entry[2]:
            return
        self.cur.execute("SELECT COUNT(*) FROM record_references WHERE entry_id=%s", (entry[0],))
        remaining = self.cur.fetchone()[0]
        if not self.apply:
            remaining -= self.counts["corrected_J"]
        if remaining:
            return
        if self.apply:
            self.cur.execute("UPDATE catalog_entries SET active=0,revision=revision+1 WHERE id=%s AND active=1",
                             (entry[0],))
        self.counts["deactivated_J"]+=1

    def row_values(self, positions, milestones):
        result = {}
        for field,index in (("E",3),("I",4),("J",5)):
            parties = {pos[index] for pos in positions if pos[index]}
            if field == "J":
                parties.update(party for pos in positions for party in pos[6].get("carrier_ids",[]) if party)
            if len(parties)==1:
                entry = self.party_entries.get(next(iter(parties)))
                if entry:
                    result[field] = entry[1]
        for event_field,events in CELL_EVENTS.items():
            candidates = [(kind,moment,date_only,title,line,col) for kind,moment,date_only,title,line,col in milestones
                          if kind in events]
            kinds = {kind for kind,*_ in candidates}
            texts = {moment.strftime("%d.%m.%Y" if date_only else "%d.%m.%Y %H:%M")
                     for _,moment,date_only,*_ in candidates if moment is not None}
            if len(kinds)==len(texts)==1 and all(moment is not None for _,moment,*_ in candidates):
                result[event_field] = next(iter(texts))
            elif candidates:
                self.recheck["У заявки разные этапы или неоднозначные даты для одной графы"].update(
                    (title,line,col) for *_,title,line,col in candidates)
        vessel = unique_value(pos[6].get("vessel_voyage") for pos in positions)
        if vessel:
            result["AP"] = vessel
        for output in ("T","V"):
            name = unique_value(name for pos in positions for field,_,name in location_names(pos[7],pos[9]) if field==output)
            entry = self.location_entry(name) if name else None
            if entry:
                result[output] = entry[1]
        return result

    def row_references(self, record, row, edited, references):
        found = []
        for field in ("E","I","J","L","O","P","Q","R","T","U","V"):
            if (record,field) in edited or (record,field) in references:
                continue
            entry = self.catalog_entries[self.catalogs[field]].get(catalog_key(row.get(field) or ""))
            if entry and entry[2]:
                found.append((record,field,entry[0]))
        return found

    def write_row(self, record, row, baseline, additions, refs, corrections):
        cur = self.cur
        # A compared snapshot prevents a concurrent save from being replaced by the import.
        cur.execute("SELECT values_json,baseline_json FROM records WHERE id=%s FOR UPDATE", (record,))
        stored,original = map(json.loads,cur.fetchone())
        if row!=stored or baseline!=original:
            raise RuntimeError("The Vitrine row changed during reconciliation. Retry to retain the edit.")
        cur.execute("SELECT field_key FROM cell_versions WHERE record_id=%s AND revision>0", (record,))
        if {field for field, in cur.fetchall()} & (additions.keys() | {field for _,field,_ in refs}):
            raise RuntimeError("A Vitrine field was edited during reconciliation. Retry to retain the edit.")
        if additions:
            cur.execute("UPDATE records SET values_json=%s,baseline_json=%s WHERE id=%s",
                        (data_dump(row | additions),data_dump(baseline | additions),record))
        if corrections:
            cur.executemany("DELETE FROM record_references WHERE record_id=%s AND field_key=%s",
                            [(record,field) for field in corrections])
        if refs:
            cur.executemany("INSERT INTO record_references(record_id,field_key,entry_id) VALUES(%s,%s,%s)", refs)

    def audit(self, source):
        if not any(value and not key.startswith("pending_") for key,value in self.counts.items()):
            return
        self.cur.execute("INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id) "
                         "VALUES(%s,%s,%s,%s,'import','row',%s)",
                         ("Сверка Excel",self.table,"Международка",data_dump(source | dict(self.counts)),
                          "international_vitrine_reconciliation"))


def write_report(destination, source, reconciliation, apply):
    data = reconciliation.counts
    phase = "После загрузки" if apply else "После предлагаемой загрузки"
    lines = ["# Повторная сверка Excel и Витрины","",
             f"Снято из исходной книги {source['cells']} ячеек в {source['rows']} строках с {source['sheets']} вкладок. "
             "Исходные значения, формулы, стили чисел и типы ячеек совпадают с сохранённой копией в БД.","",
             f"Сохранено {source['fields']} исходных колонок по листам, "
             f"для {source['semantic_fields']} определено предметное поле. "
             f"Типизированных значений в таблице полей — {source['typed_values']}.","",
             "| Справочник | Было | "+phase+" |","| --- | ---: | ---: |"]
    for field,label in CATALOG_LABELS.items():
        before = reconciliation.before[field]
        lines.append(f"| {label} | {before} | {before+data['catalog_'+field]-data['deactivated_'+field]} |")
    lines.extend(["", f"Дополнены поля {data['active_rows']} активных и {data['archive_rows']} архивных заявок. "
                  f"Добавлены {data['cell_references']} привязки ячеек к справочникам. "
                  f"Исправлены {sum(count for key,count in data.items() if key.startswith('corrected_'))} ошибочных ячеек.",
                  "", "В запросах и учёте сохранены все исходные строки. Для них требуется отдельный экран, "
                  "чтобы просматривать их в приложении. Графы со спорным смыслом, составные маршруты, "
                  "неподтверждённые названия и суммы остаются доступны в исходных данных.", "",
                  "## Что ещё сверить",""])
    for title,refs in sorted(reconciliation.recheck.items()):
        lines += [f"### {title} ({len(refs)})",""]
        rows = defaultdict(list)
        for sheet,line,cell in sorted(refs):
            rows[sheet].append(f"{cell}{line}")
        for sheet,items in rows.items():
            lines.extend(f"- {sheet} — " + ", ".join(items[offset:offset+36]) for offset in range(0,len(items),36))
        lines.append("")
    destination.write_text("\n".join(lines)+"\n",encoding="utf-8")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("workbook",type=Path)
    parser.add_argument("--profile",required=True,type=Path)
    parser.add_argument("--report",required=True,type=Path)
    parser.add_argument("--backup",type=Path)
    parser.add_argument("--apply",action="store_true")
    args = parser.parse_args()
    if args.report.suffix.lower()!=".md":
        parser.error("Choose a separate Markdown report.")
    if args.apply and (args.backup is None or not args.backup.is_file() or not args.backup.stat().st_size):
        parser.error("A fresh private QA backup is required to apply.")
    with pymysql.connect(read_default_file=str(args.profile/"db-admin.cnf"),
                         host="127.0.0.1",port=DB_PORT,database=DB_NAME,charset="utf8mb4",
                         autocommit=False,connect_timeout=3) as db:
        with db.cursor() as cur:
            table, _ = verify_target(cur,args.profile)
            if args.apply:
                migration = Path(__file__).resolve().parents[1]/"deploy"/"international_workbook_fields.sql"
                for statement in migration.read_text(encoding="utf-8").split(";"):
                    if statement.strip():
                        cur.execute(statement)
                cur.execute("SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE")
                if json.loads(cur.fetchone()[0])!="dltk-workspace-v1":
                    raise RuntimeError("Unexpected workspace marker.")
            source = audit_source(cur,args.workbook)
            typed,projection_changes = project_source(cur,source["cells"],args.apply)
            source.update(typed)
            sync = Reconciliation(cur,table,args.apply)
            sync.counts.update(projection_changes)
            positions = list(sync.load_positions())
            sync.sync_catalogs(positions)
            sync.sync_rows(positions)
            sync.archive_misclassified_carrier()
            if args.apply:
                sync.audit(source)
        db.commit()
    write_report(args.report,source,sync,args.apply)
    print(data_dump({"source":source,"catalogs_before":sync.before,"changes":dict(sync.counts)}))
    return 0


if __name__=="__main__":
    sys.exit(main())
