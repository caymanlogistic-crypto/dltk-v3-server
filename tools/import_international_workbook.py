"""Import the International workbook into its isolated local QA database."""

import argparse
from collections import Counter, defaultdict
from datetime import date, datetime, time, timedelta
from decimal import Decimal
from hashlib import sha256
from itertools import zip_longest
import json
from pathlib import Path
import re
import sys
import unicodedata
import warnings

import pymysql
from openpyxl import load_workbook
from openpyxl.utils import get_column_letter


DB_NAME = "dltk_v3_international_qa"
DB_PORT = 33914
PREVIEW_USERS = {
    "international-qa@example.invalid", "international-second-qa@example.invalid",
    "ordinary-qa@example.invalid",
}
CURRENT = {
    "П-ЖД": ("RAIL", "C B H K - A E F G L D J - - - - - V W S,T U"),
    "М-ЖД": ("S+R", "C B I L - A E G H M D K - - - - - Y - V,W X"),
    "П-море": ("SEA", "B A H I - - D F G J C - - - - - - S - P,Q R"),
    "AIR,LTL,LCL": ("", "C B G J - A E - - K D I E - - - - R - O,P Q"),
    "П-авто": ("Авто", "C B H J - A - - G K D I E - - - - S - P,Q R"),
    "авто РФ": ("Авто РФ", "B C D - H,AF A M L F K I - - S,AH V,AN BA AC - - BG -"),
    "АО ЦК (море+жд)": ("S+R", "C B I K - A E G H L D J - - - - - W - T,U V"),
}
ARCHIVE = {
    "2024  море+жд архив": ("S+R", "A B C - G,AE BC L K E J H - AF R,AG U,AM AZ AB - - BF -"),
    "Прямое море": ("", "A B C - G,H AM L K E J I - N Q Y AJ - AR - AP -"),
    "Сборки архив": ("Сборка", "A B C - G,AE BC L K E J H - AF R,AG U,AM AZ D,AB - - BF -"),
    "Прямое авто Китай Архив": ("Авто", "A B C - G,AE BC L K E J H - AF R,AG U,AM Z,AZ AB - - BF -"),
    "жд 2024 архив": ("RAIL", "A B C - G,H AM L K E J I - N Q Y AJ - AR - AP -"),
}
POSITION_FIELDS = ("order_number order_date client agent carrier manager equipment container_type quantity "
                   "route agent_number email vehicle origin destination status transport_document "
                   "invoice_documents customer_documents tasks tracking").split()
QUOTES = {"Запросы", "Настя запросы", "Валерия запросы"}
MILESTONES = {
    "П-ЖД": "M:pickup N:departed O:arrived P:customs_release Q:gate_out R:pou_reported U:tracking",
    "М-ЖД": "N:pickup O:cutoff P:sea_departed Q:sea_arrived S:rail_handover T:rail_departed U:rail_arrived X:tracking",
    "П-море": "K:pickup L:planned_departure M:sea_departed N:sea_arrived R:tracking",
    "AIR,LTL,LCL": "L:pickup M:planned_departure N:arrived Q:tracking",
    "П-авто": "L:pickup M:departed N:border_arrived O:arrived R:tracking",
    "авто РФ": "N:cargo_ready O:loaded P:cutoff T:sea_planned_departure U:sea_departed W:port_planned_arrival_reported "
               "X:sea_arrived Y:unloaded Z:customs_release AA:warehouse_closed AI:rail_planned_handover "
               "AJ:rail_handover AK:border_arrived AL:border_departed AO:rail_planned_arrival AP:unloaded_destination",
    "АО ЦК (море+жд)": "M:pickup N:sea_departed O:sea_arrived Q:rail_handover R:rail_departed S:rail_arrived V:tracking",
    "2024  море+жд архив": "M:cargo_ready N:loaded O:cutoff S:sea_planned_departure T:sea_departed V:port_planned_arrival_reported "
                         "W:sea_arrived X:unloaded Y:customs_release Z:warehouse_closed AH:rail_planned_handover "
                         "AI:rail_handover AJ:border_arrived AK:border_departed AN:rail_planned_arrival AO:rail_arrived",
    "Прямое море": "O:cargo_ready P:loaded R:origin_station_arrived S:rail_planned_departure T:rail_departed "
                   "U:customs_release V:border_arrived W:border_departed Z:rail_planned_arrival AA:rail_arrived",
    "Сборки архив": "M:cargo_ready N:loaded O:cutoff S:loading T:departed_source V:port_planned_arrival_reported W:sea_arrived "
                   "X:delivered Y:customs_release Z:warehouse_closed AH:rail_planned_handover AI:rail_handover "
                   "AJ:border_arrived AK:border_departed AN:rail_planned_arrival AO:rail_arrived",
    "Прямое авто Китай Архив": "M:cargo_ready N:loaded O:cutoff S:sea_planned_departure T:sea_departed "
                              "V:port_planned_arrival_reported W:sea_arrived X:unloaded Y:customs_release "
                              "AH:rail_planned_handover AI:rail_handover AJ:border_arrived AK:border_departed "
                              "AN:rail_planned_arrival AO:unloaded_destination",
    "жд 2024 архив": "O:cargo_ready P:loaded R:origin_station_arrived S:rail_planned_departure T:rail_departed "
                     "U:customs_release V:border_arrived W:border_departed Z:rail_planned_arrival AA:rail_arrived",
    "Запросы": "G:quote_created H:quote_accepted I:quote_issued",
    "Настя заявки": "G:pickup_plan_or_fact I:invoice_reported J:payment_reported K:completion_reported",
}
AMOUNTS = {
    "П-ЖД": "X:cost Y:sale Z:margin", "М-ЖД": "Z:cost AA:sale AB:margin",
    "П-море": "T:cost U:sale V:margin", "AIR,LTL,LCL": "U:cost V:sale W:margin",
    "П-авто": "T:cost U:sale V:margin", "АО ЦК (море+жд)": "X:cost Y:sale",
    "Запросы": "E:quote_rate L:quote_difference",
    "Настя заявки": "N:plan O:income P:expense Q:margin S:income_in_1c",
    "авто РФ": ("AR:consignee_expense AS:sender_expense AT:planned_cost AU:actual_cost "
                "AV:planned_sale AW:actual_sale AX:storage AY:security AZ:other_costs"),
}
SEA_AMOUNTS = ("AQ:consignee_expense AR:sender_expense AS:planned_cost AT:actual_cost "
               "AU:planned_sale AV:actual_sale AW:storage AX:security AY:other_costs")
RAIL_AMOUNTS = ("AC:consignee_expense AD:sender_expense AE:planned_cost AF:actual_cost "
                "AG:planned_sale AH:actual_sale AI:income AS:amount_cny")
for sheet in ("2024  море+жд архив", "Сборки архив", "Прямое авто Китай Архив"):
    AMOUNTS[sheet] = SEA_AMOUNTS
for sheet in ("Прямое море", "жд 2024 архив"):
    AMOUNTS[sheet] = RAIL_AMOUNTS

CONTAINER = re.compile(r"(?<![A-Z0-9])[A-Z]{3}U[0-9]{7}(?![0-9])", re.I)
EMAIL = re.compile(r"[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}", re.I)
TEXT_AMOUNT = re.compile(r"([-+]?(?:[0-9]+|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3})+)(?:[.,][0-9]{1,2})?)\s*(RUB|USD|EUR|CNY|₽|руб\.?|юан(?:ь|ей|я)?)?", re.I)
ISSUE_NAMES = {
    "number_is_date":"Номер заявки записан как дата Excel",
    "number_missing":"В источнике нет подтверждённого номера заявки или запроса",
    "archive_number_without_heading":"В архиве колонка предполагаемого номера без заголовка",
    "order_reused":"Номер совпадает с заявкой в другой группе или у другого клиента",
    "current_order_unlinked":"Исходная позиция пока не сопоставлена с активной заявкой",
    "client_missing":"В источнике не указан клиент",
    "currency_missing":"В числовой сумме валюта не указана",
    "currency_conflict":"В сумме и заголовке указаны разные валюты",
    "not_single_amount":"Сумма дана текстом, набором ставок, дробью либо датой",
    "nonstandard_date":"Дата или этап записаны в нестандартном виде",
    "source_error":"Excel хранит ошибку ячейки",
    "source_formula_without_result":"У формулы отсутствует сохранённое значение",
    "quote_not_unique":"Номер запроса повторяется или не сопоставляется однозначно",
    "account_not_linked":"Журнал учёта не сопоставляется с заявкой по номеру и клиенту",
    "value_too_long":"Поле длиннее структуры базы, оригинал сохранён",
}

POSITION_LOOKUP = {
    name:dict(zip(POSITION_FIELDS,pattern.split(),strict=True))
    for name,(_,pattern) in (CURRENT | ARCHIVE).items()
}


def normalize(value):
    return " ".join(unicodedata.normalize("NFC", value).split()).casefold()


def data_dump(value):
    return json.dumps(value, ensure_ascii=False, allow_nan=False)


def capture_cell(value, raw):
    contents = value.value
    formula = raw.value if raw.data_type == "f" else None
    if contents is None and formula is None:
        return None
    if isinstance(contents,str) and not contents.strip() and formula is None:
        return None
    if isinstance(contents, datetime):
        kind = "datetime" if contents.time() != time() else "date"
    elif isinstance(contents, date):
        kind = "date"
    elif isinstance(contents, (time, timedelta)):
        kind = "time" if isinstance(contents,time) else "duration"
    elif contents is None:
        kind = "blank"
    elif value.data_type == "e":
        kind = "error"
    elif isinstance(contents, bool):
        kind = "boolean"
    elif isinstance(contents, (int,float)):
        kind = "number"
    else:
        kind = "text"
    if isinstance(contents,(date,datetime,time)):
        contents=contents.isoformat()
    elif isinstance(contents,timedelta):
        contents=contents.total_seconds()
    captured = {"type":kind,"value":contents}
    if formula is not None:
        captured["formula"] = formula if isinstance(formula,str) else getattr(formula,"text","")
    number_format = getattr(value,"number_format",None)
    if number_format and number_format != "General":
        captured["format"] = number_format
    return captured


def filled(cells, column):
    cell = cells.get(column)
    return cell is not None and cell["type"] not in ("blank","error") and cell["value"] is not None


def shown(cells, column):
    cell = cells.get(column)
    if not cell or cell["value"] is None:
        return ""
    value = cell["value"]
    if cell["type"] in ("date","datetime"):
        head, _, clock = value.partition("T")
        year, month, day = head.split("-")
        if cell.get("format","").lower() == "d/m":
            return f"{int(day)}/{int(month)}"
        result = f"{day}.{month}.{year}"
        return result + " " + clock if cell["type"] == "datetime" and clock else result
    if isinstance(value,float) and value.is_integer():
        return str(int(value))
    return str(value).strip()


def lookup(cells, columns):
    return " / ".join(dict.fromkeys(shown(cells,col) for col in columns.split(",") if shown(cells,col)))


def date_of(cell):
    if not cell or not cell["value"]:
        return None, None
    value = cell["value"]
    if cell["type"] in ("date","datetime"):
        return datetime.fromisoformat(value), cell["type"] == "date"
    if cell["type"] == "text":
        text = value.strip()
        for pattern, fmt, date_only in (
            (r"[0-9]{4}-[0-9]{2}-[0-9]{2}", "%Y-%m-%d",True),
            (r"[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{4}", "%d.%m.%Y",True),
            (r"[0-9]{1,2}\.[0-9]{1,2}\.[0-9]{4} [0-9]{1,2}:[0-9]{2}", "%d.%m.%Y %H:%M",False),
        ):
            if re.fullmatch(pattern,text):
                try:
                    return datetime.strptime(text,fmt), date_only
                except ValueError:
                    return None,None
    return None, None


def currency_of(text):
    lower = text.casefold()
    if "₽" in lower or re.search(r"\b(?:rub|руб(?:ль|ля|лей)?)\b",lower):
        return "RUB"
    if re.search(r"\b(?:cny|юан(?:ь|ей|я|ях))\b",lower):
        return "CNY"
    for code in ("USD","EUR"):
        if re.search(rf"\b{code.casefold()}\b",lower):
            return code
    return None


def money_of(cell, raw_text):
    if cell["type"] == "number":
        amount=Decimal(str(cell["value"]))
        return (amount,None) if amount.is_finite() and amount.adjusted()<18 else (None,None)
    if cell["type"] == "text":
        match = TEXT_AMOUNT.fullmatch(raw_text)
        if match:
            compact = re.sub(r"\s+","",match.group(1)).replace(",",".")
            if len(compact.lstrip("+-").partition(".")[0]) <= 18:
                return Decimal(compact),currency_of(match.group(2) or "")
    return None,None


def usable_number(cell, value):
    return bool(cell and cell["type"] in ("text","number") and re.search(r"[0-9]",value) and len(value)<=255)


def row_kind(title, cells):
    if title in CURRENT:
        layout=POSITION_LOOKUP[title]
        return "position" if filled(cells,layout["order_number"]) or filled(cells,layout["client"]) else "reference"
    if title in ARCHIVE:
        return "archive_position" if sum(filled(cells,col) for col in cells)>=2 else "reference"
    if title == "Клиенты":
        return "directory" if filled(cells,"A") else "reference"
    if title == "Настя заявки":
        return "account" if filled(cells,"C") else "template"
    if title in QUOTES:
        fields = "BCDEFGHIJKLMNOPQ" if title=="Запросы" else "BCDE"
        return "quote" if any(filled(cells,col) for col in fields) else "reserve"
    return "template"


def read_source(path):
    warnings.filterwarnings("ignore",message=r"Cell .* is marked as a date.*")
    data = load_workbook(path,read_only=True,data_only=True,keep_links=False)
    formulas = load_workbook(path,read_only=True,data_only=False,keep_links=False)
    try:
        sheets = []
        for sheet in data.worksheets:
            sheet.reset_dimensions()
            formula_sheet = formulas[sheet.title]
            formula_sheet.reset_dimensions()
            headers = {}
            rows = []
            paired = zip_longest(sheet.iter_rows(),formula_sheet.iter_rows(),fillvalue=())
            for index,(row,raw) in enumerate(paired,1):
                cells = {}
                for col,(value,source_value) in enumerate(zip_longest(row,raw),1):
                    if value is None or source_value is None:
                        continue
                    captured = capture_cell(value,source_value)
                    if captured:
                        cells[get_column_letter(col)] = captured
                if index==1:
                    headers={key:str(value["value"]) for key,value in cells.items() if value["value"] is not None}
                elif cells:
                    rows.append({"number":index,"kind":row_kind(sheet.title,cells),"cells":cells})
            sheet_kind = ("current" if sheet.title in CURRENT else "archive" if sheet.title in ARCHIVE else
                          "quotes" if sheet.title in QUOTES else "account" if sheet.title=="Настя заявки" else
                          "directory" if sheet.title=="Клиенты" else "template")
            sheets.append({"name":sheet.title,"visibility":sheet.sheet_state,"kind":sheet_kind,
                           "headings":headers,"rows":rows})
        return sheets
    finally:
        data.close()
        formulas.close()


def verify_target(cur, profile):
    cur.execute("SELECT DATABASE(),@@port,@@datadir")
    schema,port,directory=cur.fetchone()
    if schema!=DB_NAME or port!=DB_PORT or Path(directory).resolve()!=(profile/"mysql").resolve():
        raise RuntimeError("Unexpected local MySQL profile")
    cur.execute("SELECT login,id FROM users WHERE active=1")
    users=dict(cur.fetchall())
    if not PREVIEW_USERS <= users.keys():
        raise RuntimeError("Unexpected active accounts on the preview")
    cur.execute("SELECT ur.user_id FROM user_roles ur JOIN roles r ON r.id=ur.role_id "
                "GROUP BY ur.user_id HAVING COUNT(*)=1 AND MAX(r.code)='directory_intl_senior_manager'")
    scoped_users={user_id for user_id, in cur.fetchall()}
    if any(user_id not in scoped_users for login,user_id in users.items() if login not in PREVIEW_USERS):
        raise RuntimeError("Unexpected active accounts on the preview")
    cur.execute("SELECT id,columns_json FROM table_definitions WHERE slug='international' AND is_demo=TRUE")
    table_id,schema_json=cur.fetchone()
    cur.execute("SELECT resource_type,resource_id FROM access_rules WHERE user_id=%s AND action='*' AND effect='deny'",
                (users["ordinary-qa@example.invalid"],))
    denials=set(cur.fetchall())
    if ("table",str(table_id)) not in denials:
        raise RuntimeError("The test register is not restricted")
    cur.execute("SELECT DISTINCT catalog_id FROM catalog_bindings WHERE table_id=%s",(table_id,))
    if not all(("catalog",str(catalog)) in denials for catalog, in cur.fetchall()):
        raise RuntimeError("A directory bound to the preview is not restricted")
    return table_id,[column["letter"] for column in json.loads(schema_json)]


class WorkbookImport:
    def __init__(self, cur, table_id, fields):
        self.cur=cur
        self.table_id=table_id
        self.fields=fields
        self.stats=Counter()
        self.issues=defaultdict(list)
        self.parties={}
        self.quotes=defaultdict(list)
        self.archive_groups=defaultdict(list)
        self.accounts=[]
        self.locations={}
        self.current_orders={}
        cur.execute("SELECT id,JSON_UNQUOTE(JSON_EXTRACT(baseline_json,'$.B')) FROM records "
                    "WHERE table_id=%s AND archived=0",(table_id,))
        for record_id,value in cur.fetchall():
            if isinstance(value,str) and normalize(value):
                key=normalize(value)
                if key in self.current_orders:
                    raise RuntimeError("Repeated active order number in the QA register")
                self.current_orders[key]=record_id
        cur.execute("SELECT c.kind,e.id,e.name FROM catalog_bindings b "
                    "JOIN catalogs c ON c.id=b.catalog_id JOIN catalog_entries e ON e.catalog_id=c.id "
                    "WHERE b.table_id=%s AND e.active=1",(table_id,))
        self.catalog_links={(kind,normalize(name)):entry for kind,entry,name in cur.fetchall()}
        self.party_catalogs={"client":"international-clients","agent":"international-agents","carrier":"international-carriers"}

    def issue(self, row, field, reason):
        self.cur.execute("INSERT IGNORE INTO international_import_issues(source_row_id,source_field,issue_kind) "
                         "VALUES(%s,%s,%s)",(row,field,reason))
        if self.cur.rowcount:
            name,num=self.locations[row]
            self.issues[reason].append((name,num,field))

    def bounded(self, text, limit, row, field):
        if len(text)>limit:
            self.issue(row,field,"value_too_long")
            return None
        return text or None

    def party(self, role, text, row, field):
        key=normalize(text)
        if not key or key in {"-","—","нет","№"} or not self.bounded(text,255,row,field):
            return None
        cache_key=(role,key)
        if cache_key not in self.parties:
            self.cur.execute("SELECT id FROM international_parties WHERE party_role=%s AND normalized=%s",
                             (role,key.encode("utf-8")))
            found=self.cur.fetchone()
            if found:
                self.parties[cache_key]=found[0]
            else:
                existing=self.catalog_links.get((self.party_catalogs.get(role),key))
                self.cur.execute("INSERT INTO international_parties(party_role,name,normalized,catalog_entry_id) "
                                 "VALUES(%s,%s,%s,%s)",(role,text,key.encode("utf-8"),existing))
                self.parties[cache_key]=self.cur.lastrowid
        return self.parties[cache_key]

    def fact(self, party, row, cells, field, kind):
        text=shown(cells,field)
        if not party or not text:
            return
        addresses=sorted(set(v.casefold() for v in EMAIL.findall(text))) if kind=="contact" else []
        self.cur.execute("INSERT INTO international_party_facts(party_id,source_row_id,source_field,fact_kind,value,emails) "
                         "VALUES(%s,%s,%s,%s,%s,%s)",(party,row,field,kind,text,data_dump(addresses) if addresses else None))

    def timeline(self, title, row, cells):
        for item in MILESTONES.get(title,"").split():
            col,kind=item.split(":")
            if not filled(cells,col):
                continue
            moment,only_date=date_of(cells[col])
            self.cur.execute("INSERT INTO international_milestones(source_row_id,source_field,event_kind,event_at,date_only,raw_value) "
                             "VALUES(%s,%s,%s,%s,%s,%s)",(row,col,kind,moment,only_date,shown(cells,col)))
            if moment is None and kind not in {"tracking","payment_reported","completion_reported","invoice_reported"}:
                self.issue(row,col,"nonstandard_date")

    def financial(self, title, row, cells, headings):
        for item in AMOUNTS.get(title,"").split():
            col,kind=item.split(":")
            if not filled(cells,col):
                continue
            raw=shown(cells,col)
            amount,unit=money_of(cells[col],raw)
            heading_unit=currency_of(headings.get(col,""))
            if amount is None:
                self.issue(row,col,"not_single_amount")
            elif unit and heading_unit and unit!=heading_unit:
                self.issue(row,col,"currency_conflict")
                amount,unit,heading_unit=None,None,None
            elif not (unit or heading_unit):
                self.issue(row,col,"currency_missing")
            self.cur.execute("INSERT INTO international_amounts(source_row_id,source_field,amount_kind,amount,currency,raw_value) "
                             "VALUES(%s,%s,%s,%s,%s,%s)",(row,col,kind,amount,unit or heading_unit,raw))

    def position(self, title, row, cells, archived):
        columns=POSITION_LOOKUP[title]
        text={f:lookup(cells,cols) for f,cols in columns.items()}
        number_col=columns["order_number"]
        number=text["order_number"]
        identified=usable_number(cells.get(number_col),number)
        if title=="Сборки архив":
            self.issue(row,number_col,"archive_number_without_heading")
            identified=False
            text["unlabeled_reference"]=text.pop("order_number")
        elif not identified:
            number_kind=cells.get(number_col,{}).get("type")
            self.issue(row,number_col,"number_is_date" if number_kind in ("date","datetime") else "number_missing")
        client=self.party("client",text["client"],row,columns["client"])
        if not client:
            self.issue(row,columns["client"],"client_missing")
        agent=self.party("agent",text["agent"],row,columns["agent"])
        carrier_ids=[self.party("carrier",shown(cells,col),row,col)
                     for col in columns["carrier"].split(",") if filled(cells,col)]
        if title in {"2024  море+жд архив","Сборки архив","Прямое авто Китай Архив","авто РФ"}:
            locs=("Q","R") if title=="авто РФ" else ("P","Q")
            for role,col in zip(("sender","consignee"),locs):
                self.party(role,shown(cells,col),row,col)
                if filled(cells,col):
                    text[role]=shown(cells,col)
        self.fact(client,row,cells,columns["email"],"contact")
        order_date,_=date_of(cells.get(columns["order_date"]))
        if order_date is None and text["order_date"]:
            self.issue(row,columns["order_date"],"nonstandard_date")
        transport=(CURRENT | ARCHIVE)[title][0]
        if title=="AIR,LTL,LCL":
            candidate=shown(cells,"F").upper()
            transport=candidate if candidate in {"AIR","LTL","LCL"} else ""
            text.update(cargo_plan=shown(cells,"S"),cargo_actual=shown(cells,"T"))
        if title in {"М-ЖД","П-море","АО ЦК (море+жд)"}:
            text["ks_number_source"]=shown(cells,"E" if title=="П-море" else "F")
        additional = {
            "П-авто":{"driver_details":"F"},
            "авто РФ":{"transport_reported":"G","vessel_voyage":"J","railcar_number":"AG","logistician":"BC",
                       "cargo_notes":"BF","export_declaration":"AM","seal_number":"AE","telex_release":"AD"},
            "Прямое море":{"transport_reported":"F","seal_number":"M","logistician":"AL","cargo_notes":"AO",
                          "export_declaration":"X","closing_document_status":"AQ"},
            "жд 2024 архив":{"transport_reported":"F","seal_number":"M","logistician":"AL","cargo_notes":"AO",
                             "export_declaration":"X","closing_document_status":"AQ"},
        }
        if title in {"2024  море+жд архив","Сборки архив","Прямое авто Китай Архив"}:
            additional[title]={"transport_reported":"F","vessel_voyage":"I","seal_number":"AD","telex_release":"AC",
                               "logistician":"BB","cargo_notes":"BE"}
        text.update({field:shown(cells,col) for field,col in additional.get(title,{}).items()})
        container_ids=list(dict.fromkeys(CONTAINER.findall(text["equipment"].upper())))
        details={f:v for f,v in text.items() if v}
        if container_ids:
            details["container_numbers"]=container_ids
        if carrier_ids:
            details["carrier_ids"]=[i for i in carrier_ids if i]
        record=self.current_orders.get(normalize(number)) if identified and not archived else None
        self.cur.execute("INSERT INTO international_positions(source_row_id,record_id,client_id,agent_id,carrier_id,is_archive,"
                         "source_order_number,order_date,transport_kind,container_number,container_type,route,details) "
                         "VALUES(%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                         (row,record,client,agent,next((pid for pid in carrier_ids if pid),None),archived,
                          self.bounded(number,255,row,number_col) if title!="Сборки архив" else None,
                          order_date.date() if order_date else None,
                          self.bounded(transport,100,row,"F"),container_ids[0] if len(container_ids)==1 else None,
                          self.bounded(text["container_type"],100,row,columns["container_type"]),text["route"] or None,data_dump(details)))
        if archived and identified:
            self.archive_groups[normalize(number)].append((row,number_col,client,title,text,transport,container_ids))
        elif record:
            self.stats["current_positions_linked"]+=1
        elif not archived and identified:
            self.issue(row,number_col,"current_order_unlinked")

    def quote(self, title, row, cells):
        client=self.party("client",shown(cells,"B"),row,"B")
        field_map=({"acceptance":"D","refusal_reason":"J","comment":"K","acceptance_elapsed":"M",
                    "quote_elapsed":"N","logistician_score":"P","contact":"Q"} if title=="Запросы" else
                   {"feedback":"D","comment":"E"})
        details={name:cells[col] for name,col in field_map.items() if filled(cells,col)}
        number=shown(cells,"A")
        self.cur.execute("INSERT INTO international_quotes(source_row_id,client_id,quote_number,transport_profile,"
                         "responsible_manager,responsible_logistician,details) VALUES(%s,%s,%s,%s,%s,%s,%s)",
                         (row,client,self.bounded(number,255,row,"A"),self.bounded(shown(cells,"C"),160,row,"C"),
                          self.bounded(shown(cells,"F") if title=="Запросы" else "",160,row,"F"),
                          self.bounded(shown(cells,"O") if title=="Запросы" else "",160,row,"O"),data_dump(details)))
        if usable_number(cells.get("A"),number):
            self.quotes[normalize(number)].append((row,client))
        else:
            self.issue(row,"A","number_missing")

    def add_sheet(self, batch, sheet):
        title=sheet["name"]
        headings=sheet["headings"]
        self.cur.execute("INSERT INTO international_import_sheets(batch_id,name,sheet_kind,visibility,headings) VALUES(%s,%s,%s,%s,%s)",
                         (batch,title,sheet["kind"],sheet["visibility"],data_dump(headings)))
        sheet_id=self.cur.lastrowid
        self.stats["sheets"]+=1
        for row in sheet["rows"]:
            cells=row["cells"]
            kind=row["kind"]
            self.cur.execute("INSERT INTO international_source_rows(sheet_id,source_row,row_kind,cells) VALUES(%s,%s,%s,%s)",
                             (sheet_id,row["number"],kind,data_dump(cells)))
            row_id=self.cur.lastrowid
            self.locations[row_id]=(title,row["number"])
            self.stats["source_rows"]+=1
            self.stats["source_"+kind]+=1
            if kind in {"reserve","template","reference"}:
                continue
            for col, value in cells.items():
                if value["type"]=="error":
                    self.issue(row_id,col,"source_error")
                if value["type"]=="blank" and "formula" in value:
                    self.issue(row_id,col,"source_formula_without_result")
            self.timeline(title,row_id,cells)
            self.financial(title,row_id,cells,headings)
            if kind=="directory":
                cid=self.party("client",shown(cells,"A"),row_id,"A")
                self.fact(cid,row_id,cells,"B","inn")
                self.fact(cid,row_id,cells,"C","contact")
                self.fact(cid,row_id,cells,"D","contact")
            elif kind in {"position","archive_position"}:
                self.position(title,row_id,cells,kind=="archive_position")
            elif kind=="quote":
                self.quote(title,row_id,cells)
            elif kind=="account":
                self.accounts.append((row_id,cells,self.party("client",shown(cells,"C"),row_id,"C")))

    def link_archive(self):
        cur=self.cur
        cur.execute("SELECT COALESCE(MAX(row_num),1) FROM records WHERE table_id=%s",(self.table_id,))
        next_row=cur.fetchone()[0]
        for order_key,positions in self.archive_groups.items():
            clients={p[2] for p in positions if p[2]}
            titles={p[3] for p in positions}
            if order_key in self.current_orders or len(clients)>1 or len(titles)>1:
                for pos in positions:
                    self.issue(pos[0],pos[1],"order_reused")
                continue
            next_row+=1

            def unified(field, delimiter=" / "):
                return delimiter.join(dict.fromkeys(p[4][field] for p in positions if p[4][field]))

            equipment=list(dict.fromkeys(value for p in positions for value in p[6]))
            values=dict.fromkeys(self.fields,"")
            values.update({"A":unified("status"),"B":positions[0][4]["order_number"],"C":unified("order_date"),
                           "D":unified("manager"),"E":unified("client"),"F":unified("email"),
                           "G":unified("agent_number"),"I":unified("agent"),"J":unified("carrier"),
                           "K":"\n".join(equipment),"L":unified("container_type"),
                           "M":str(len(equipment)) if equipment else "","R":positions[0][5],
                           "T":unified("origin"),"V":unified("destination"),"X":unified("route","\n")})
            payload=data_dump(values)
            cur.execute("INSERT INTO records(table_id,row_num,values_json,baseline_json,archived) VALUES(%s,%s,%s,%s,TRUE)",
                        (self.table_id,next_row,payload,payload))
            record=cur.lastrowid
            cur.executemany("UPDATE international_positions SET record_id=%s WHERE source_row_id=%s",
                            [(record,p[0]) for p in positions])
            self.stats["archive_orders"]+=1
            self.stats["archive_positions_linked"]+=len(positions)

    def link_accounts(self):
        cur=self.cur
        for row,cells,client in self.accounts:
            reference,number=shown(cells,"B"),shown(cells,"E")
            candidates=[]
            if client and usable_number(cells.get("B"),reference):
                candidates=[rid for rid,cid in self.quotes.get(normalize(reference),[]) if client==cid]
            quote=candidates[0] if len(candidates)==1 else None
            if reference and not quote:
                self.issue(row,"B","quote_not_unique")
            record=None
            if usable_number(cells.get("E"),number):
                possible=self.current_orders.get(normalize(number))
                if possible:
                    cur.execute("SELECT 1 FROM international_positions WHERE record_id=%s AND client_id=%s LIMIT 1",(possible,client))
                    if cur.fetchone():
                        record=possible
            if not record:
                self.issue(row,"E","account_not_linked")
            fields={"order_1c":"F","pickup_plan_or_fact":"G","info":"H","invoice":"I","paid":"J",
                    "completed":"K","upd":"L","vat_0":"M","comment":"R"}
            details={name:cells[col] for name,col in fields.items() if filled(cells,col)}
            cur.execute("INSERT INTO international_account_entries(source_row_id,record_id,quote_source_row_id,client_id,"
                        "quote_number,client_order_number,transport_kind,details) VALUES(%s,%s,%s,%s,%s,%s,%s,%s)",
                        (row,record,quote,client,self.bounded(reference,255,row,"B"),
                         self.bounded(number,255,row,"E"),self.bounded(shown(cells,"D"),100,row,"D"),data_dump(details)))
            self.stats["account_quote_links"]+=int(quote is not None)
            self.stats["account_order_links"]+=int(record is not None)

    def receipt(self, operation):
        for table in ("international_parties","international_party_facts","international_positions",
                      "international_quotes","international_account_entries","international_milestones",
                      "international_amounts","international_import_issues"):
            self.cur.execute(f"SELECT COUNT(*) FROM {table}")
            self.stats[table]=self.cur.fetchone()[0]
        self.stats["active_orders"]=len(self.current_orders)
        self.stats["pending_current_positions"]=self.stats["source_position"]-self.stats["current_positions_linked"]
        self.stats["pending_archive_positions"]=self.stats["source_archive_position"]-self.stats["archive_positions_linked"]
        self.cur.execute("SELECT COUNT(*) FROM international_amounts WHERE amount IS NOT NULL")
        self.stats["numeric_amounts"]=self.cur.fetchone()[0]
        self.cur.execute("SELECT COUNT(*) FROM international_milestones WHERE event_at IS NOT NULL")
        self.stats["typed_milestones"]=self.cur.fetchone()[0]
        stats=dict(self.stats)
        self.cur.execute("INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id) "
                         "VALUES(%s,%s,%s,%s,'import','row',%s)",
                         ("Импорт Excel",self.table_id,"Международка",data_dump(stats),operation))
        return stats,self.issues


def write_report(destination, stats, issues):
    lines=["# Сверка переноса «Международки»","",
           "Источник — «Перевозки из Китая.xlsx». Реальные значения остаются в приватной тестовой базе.","",
           f"- Прочитано вкладок — {stats['sheets']}. Сохранено исходных строк — {stats['source_rows']}.",
           f"- Активные заявки — {stats['active_orders']}. Привязано строк — {stats['current_positions_linked']}.",
           f"- Архивные заявки — {stats['archive_orders']}. Привязано строк — {stats['archive_positions_linked']}.",
           f"- Рабочие позиции на сверке — {stats['pending_current_positions']}. Архивные — {stats['pending_archive_positions']}.",
           f"- Заполненные запросы — {stats['international_quotes']}. Строки с резервными номерами — {stats['source_reserve']}.",
           f"- Строки учёта — {stats['international_account_entries']}. Связей с запросами — {stats['account_quote_links']}. "
           f"Связей с заявками — {stats['account_order_links']}.",
           f"- Контрагенты по ролям — {stats['international_parties']}. Привязки контактов и реквизитов — {stats['international_party_facts']}.",
           f"- Этапы с датой — {stats['typed_milestones']}. Числовые суммы — {stats['numeric_amounts']}.","",
           "Пять скрытых вкладок обработаны отдельно. У «Прямого моря» заголовки относятся к ЖД, "
           "поэтому тип перевозки сохранён из исходной строки без вывода по названию вкладки.",
           "В столбцах планового прибытия с заголовком про порт отправления сохранена исходная формулировка.",
           "",
           "## Что требует сверки",""]
    for reason, occurrences in sorted(issues.items(),key=lambda item:(-len(item[1]),item[0])):
        by_sheet=Counter(sheet for sheet,_,_ in occurrences)
        lines.append(f"- **{ISSUE_NAMES[reason]}** — {len(occurrences)}. " +
                     " · ".join(f"{sheet} ({count})" for sheet,count in by_sheet.items())+".")
    lines += ["","## Адреса для сверки","",
              "Адреса указывают на ячейки исходного файла.",""]
    for reason, occurrences in sorted(issues.items(),key=lambda item:(-len(item[1]),item[0])):
        lines.extend([f"### {ISSUE_NAMES[reason]}",""])
        by_sheet=defaultdict(list)
        for sheet,row,field in occurrences:
            by_sheet[sheet].append(f"{field}{row}")
        for sheet,refs in by_sheet.items():
            for offset in range(0,len(refs),36):
                lines.append(f"- {sheet} — " + ", ".join(refs[offset:offset+36])+".")
        lines.append("")
    destination.write_text("\n".join(lines)+"\n",encoding="utf-8")


def previous_receipt(cur, batch, operation):
    cur.execute("SELECT after_value FROM change_history WHERE operation_id=%s",(operation,))
    stats=json.loads(cur.fetchone()[0])
    issues=defaultdict(list)
    cur.execute("SELECT i.issue_kind,s.name,r.source_row,i.source_field FROM international_import_issues i "
                "JOIN international_source_rows r ON r.id=i.source_row_id "
                "JOIN international_import_sheets s ON s.id=r.sheet_id WHERE s.batch_id=%s ORDER BY r.id,i.source_field",(batch,))
    for kind,sheet,row,field in cur.fetchall():
        issues[kind].append((sheet,row,field))
    return stats,issues


def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("workbook",type=Path)
    parser.add_argument("--profile",required=True,type=Path,help="Private local International QA profile")
    parser.add_argument("--backup",required=True,type=Path,help="Existing backup of this isolated database")
    parser.add_argument("--report",required=True,type=Path,help="Private .md file for the audit report")
    args=parser.parse_args()
    if not args.backup.is_file() or not args.backup.stat().st_size:
        parser.error("A backup of the isolated QA database is required.")
    if args.report.suffix.lower()!=".md" or args.report.resolve()==args.workbook.resolve():
        parser.error("Choose a separate Markdown file for the report.")
    source=args.workbook.resolve()
    digest=sha256(source.read_bytes()).hexdigest()
    operation="international_workbook_"+digest[:20]
    sheets=read_source(source)
    if sha256(source.read_bytes()).hexdigest()!=digest:
        raise RuntimeError("Excel file changed while it was read")
    actual_names={p["name"] for p in sheets}
    if set(CURRENT) | set(ARCHIVE) | QUOTES | {"ЛК","Клиенты","Настя заявки"} != actual_names:
        raise RuntimeError("Workbook layout does not match the reviewed Excel export")
    migration=(Path(__file__).resolve().parents[1]/"deploy"/"international_workbook.sql").read_text(encoding="utf-8")
    repeated=False
    with pymysql.connect(read_default_file=str(args.profile/"db-admin.cnf"),
                         host="127.0.0.1",port=DB_PORT,database=DB_NAME,charset="utf8mb4",
                         autocommit=False,connect_timeout=3) as db:
        with db.cursor() as cur:
            table_id, fields=verify_target(cur,args.profile)
            for statement in migration.split(";"):
                if statement.strip():
                    cur.execute(statement)
            cur.execute("SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE")
            if json.loads(cur.fetchone()[0])!="dltk-workspace-v1":
                raise RuntimeError("Unexpected workspace marker")
            cur.execute("SELECT id,sha256 FROM international_import_batches ORDER BY id LIMIT 1")
            previous=cur.fetchone()
            if previous:
                if previous[1]!=digest:
                    raise RuntimeError("Another workbook is already recorded; reconcile it before importing an update.")
                stats,issues=previous_receipt(cur,previous[0],operation)
                repeated=True
            else:
                cur.execute("INSERT INTO international_import_batches(file_name,sha256) VALUES(%s,%s)",(source.name,digest))
                batch=cur.lastrowid
                loader=WorkbookImport(cur,table_id,fields)
                for sheet in sheets:
                    loader.add_sheet(batch,sheet)
                loader.link_archive()
                loader.link_accounts()
                stats,issues=loader.receipt(operation)
        db.commit()
    write_report(args.report,stats,issues)
    if repeated:
        print("The workbook is already recorded; no data was reloaded.")
    print(data_dump(stats))
    print(data_dump({code:len(items) for code,items in issues.items()}))
    return 0


if __name__=="__main__":
    sys.exit(main())
