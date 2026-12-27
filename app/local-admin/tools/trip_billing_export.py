"""Offline export from a posted 1C customer invoice and the LK reference snapshot.

No connector, signing or draft creation. The caller supplies verified bank, address,
unit, contract and exchange settings. Monetary output is always in integer kopecks.
"""
import re
from decimal import Decimal
from datetime import date
from io import BytesIO

from render_trip_invoice import render
from render_trip_upd import seller_xml, validate_vat


def minor(value):
    scaled = Decimal(str(value)) * 100
    if not scaled.is_finite() or scaled < 0 or scaled != scaled.to_integral_value():
        raise ValueError("Ожидается сумма с точностью до копейки")
    return int(scaled)


def from_onec(document, profile, products):
    if document["Posted"] is not True or document["DeletionMark"] is not False:
        raise ValueError("Требуется проведённый счёт")
    for field in ("Организация_Key", "Контрагент_Key", "ДоговорКонтрагента_Key", "ВалютаДокумента_Key"):
        if not document[field] or document[field] != profile["refs"][field]:
            raise ValueError("Реквизиты документа и профиля расходятся")
    number = re.sub(r"^00БП-0*([1-9][0-9]*)$", r"\1", document["Number"])
    if not number.strip() or profile["currency"] != "643" or not document["Ref_Key"]:
        raise ValueError("Нужен номер рублёвого счёта")
    issued = date.fromisoformat(document["Date"][:10])
    includes = document["СуммаВключаетНДС"]
    if not isinstance(includes, bool):
        raise ValueError("Укажите режим НДС")
    rows = []
    taxes = {}
    total = 0
    for index, item in enumerate(document["Товары"], 1):
        product = products[item["Номенклатура"]]
        rate = re.fullmatch(r"НДС([1-9][0-9]?)", item["СтавкаНДС"])
        if (not rate or int(item["LineNumber"]) != index or not item["Содержание"].strip()
                or item["Ref_Key"] != document["Ref_Key"] or product["Услуга"] is not True
                or product["Ref_Key"] != item["Номенклатура"] or not product["Code"]
                or item.get("СуммаСкидки") or item.get("ПроцентСкидки")):
            raise ValueError("Проверьте строку счёта и услугу 1С")
        vat_rate = int(rate[1])
        quantity = Decimal(str(item["Количество"]))
        price, amount, tax = map(minor, (item["Цена"], item["Сумма"], item["СуммаНДС"]))
        net = amount - tax if includes else amount
        if (not quantity.is_finite() or quantity <= 0 or net < 0
                or int(price * quantity + Decimal(".5")) != amount):
            raise ValueError("Количество и цена расходятся с суммой")
        validate_vat(net, tax, vat_rate)
        unit = profile["units"][product["ЕдиницаИзмерения_Key"]]
        if unit != 'шт' or product.get("DeletionMark") or product.get("IsFolder"):
            raise ValueError("Проверьте вид услуги и единицу измерения")
        rows.append(dict(text=item["Содержание"], code=product["Code"], quantity=str(quantity),
                         unit=unit, price=price, net=net, vatRate=vat_rate, vat=tax))
        total += net
        taxes[str(vat_rate)] = taxes.get(str(vat_rate), 0) + tax
    gross = minor(document["СуммаДокумента"])
    if not rows or len(taxes) != 1 or total + sum(taxes.values()) != gross:
        raise ValueError("Сверьте ставку, итог и строки счёта")
    fields = ("bank", "seller", "buyer", "contractNumber", "contractDate", "director", "accountant")
    return dict({key: profile[key] for key in fields}, layout="contract-6", date=issued.isoformat(),
                onecRefs={k: document[k] for k in ("Организация_Key", "Контрагент_Key", "ДоговорКонтрагента_Key")},
                number=number, includesVat=includes, lines=rows, net=total, taxes=taxes, gross=gross)


def document_pair(invoice, exchange, **export_metadata):
    """Produce both files locally from one snapshot. The second file is a seller title only."""
    name, body = seller_xml(invoice, exchange, **export_metadata)
    output = BytesIO()
    render(invoice, output)
    return output.getvalue(), name, body
