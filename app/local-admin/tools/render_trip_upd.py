"""Local unsigned service title (5.03). Numbered documents and unnumbered drafts are distinct."""
import re
from datetime import datetime
from decimal import Decimal, ROUND_HALF_UP
from uuid import UUID, uuid4
from xml.etree import ElementTree as ET


UNNUMBERED_LABEL = "б/н"
TITLE = "Универсальный передаточный документ"
FACT = ("Документ об отгрузке товаров (выполнении работ), передаче имущественных прав "
        "(документ об оказании услуг)")


def amount(minor):
    return f"{Decimal(minor)/100:.2f}"


def validate_vat(net, tax, rate):
    if net < 0 or tax < 0 or not 1 <= rate < 100:
        raise ValueError("Проверьте суммы услуги и ставку НДС")
    # 1C may start with the gross rate even with net pricing. Keep the recorded kopecks.
    divisor = 100 + rate
    if tax != (net * rate + 50) // 100 and ((net + tax) * 100 + divisor // 2) // divisor != net:
        raise ValueError("НДС не совпадает с суммой услуги")


def organization(parent, tag, party, bank, **attrs):
    node = ET.SubElement(parent, tag, **attrs)
    ET.SubElement(ET.SubElement(node, "ИдСв"), "СвЮЛУч", НаимОрг=party["name"],
                  ИННЮЛ=party["inn"], КПП=party["kpp"])
    ET.SubElement(ET.SubElement(node, "Адрес"), "АдрИнф", КодСтр="643",
                  НаимСтран="РОССИЯ", АдрТекст=party["address"])
    requisites = ET.SubElement(node, "БанкРекв", НомерСчета=bank["account"])
    ET.SubElement(requisites, "СвБанк", НаимБанк=bank["name"], БИК=bank["bik"],
                  КорСчет=bank["correspondent"])
    return node


def seller_xml(invoice, exchange, *, created=None, file_uuid=None):
    """Numbered export, independent of the draft path below."""
    number = str(invoice.get("number") or "").strip()
    if not number or invoice.get("unnumbered") or invoice.get("training"):
        raise ValueError("Для УПД нужен номер счёта")
    return _seller_title(invoice, exchange, number, created=created, file_uuid=file_uuid)


def unit_minor(amount, quantity, line, draft):
    """Use the shortest rate whose product rounds to the stored service amount."""
    rate = Decimal(amount) / quantity
    for scale in range(10):  # ЦенаТов: up to eleven decimal places in RUB
        rounded = rate.quantize(Decimal(1).scaleb(-scale), rounding=ROUND_HALF_UP)
        if (rounded * quantity).to_integral_value(rounding=ROUND_HALF_UP) == amount:
            return rounded
        if not draft or line.get("sourceGross") != line["net"] + line["vat"]:
            break
    raise ValueError("Цена без НДС и количество расходятся с суммой для УПД")


def unnumbered_title(invoice, exchange, *, created=None, file_uuid=None):
    """Only for an unsigned draft. Both number fields have minLength=1 in format 5.03."""
    if invoice.get("unnumbered") is not True or invoice.get("number") != "" or invoice.get("training"):
        raise ValueError("Для черновика без номера нужен счёт без номера 1С")
    return _seller_title(invoice, exchange, UNNUMBERED_LABEL, created=created, file_uuid=file_uuid)


def _seller_title(invoice, exchange, number, *, created, file_uuid):
    if invoice.get('layout') != "contract-6" or not invoice["contractNumber"].strip():
        raise ValueError("Для УПД нужен договор")
    for role in ("seller", "buyer"):
        party = invoice[role]
        if (exchange[role] != [party["inn"], party["kpp"]] or not party["name"].strip()
                or not party["address"].strip()):
            raise ValueError("Сверьте реквизиты участника обмена")
    issue = datetime.fromisoformat(invoice["date"]).strftime("%d.%m.%Y")
    stamp = created or datetime.now()
    recipient, sender = exchange["recipient"], exchange["sender"]
    if any(not re.fullmatch(r"[a-zA-Z0-9-]{4,100}", x) for x in (recipient, sender)) or recipient == sender:
        raise ValueError("Проверьте участников обмена")
    unique = UUID(str(file_uuid)) if file_uuid is not None else uuid4()
    file_id = f"ON_NSCHFDOPPR_{recipient}_{sender}_{stamp:%Y%m%d}_{unique}_0_0_0_0_0_00"
    root = ET.Element("Файл", ИдФайл=file_id, ВерсФорм="5.03", ВерсПрог="Diadoc 1.0")
    seller = invoice["seller"]
    author = f'{seller["name"]}, ИНН/КПП {seller["inn"]}/{seller["kpp"]}'
    doc = ET.SubElement(root, "Документ", КНД="1115131", Функция="СЧФДОП", ПоФактХЖ=FACT,
                        НаимДокОпр=TITLE, ДатаИнфПр=stamp.strftime("%d.%m.%Y"),
                        ВремИнфПр=stamp.strftime("%H.%M.%S"), НаимЭконСубСост=author)
    header = ET.SubElement(doc, "СвСчФакт", НомерДок=number, ДатаДок=issue)
    supplier = organization(header, "СвПрод", seller, invoice["bank"], ОКПО=exchange["okpo"])
    contact = ET.SubElement(supplier, "Контакт")
    ET.SubElement(contact, "Тлф").text = seller["phone"]
    ET.SubElement(contact, "ЭлПочта").text = exchange["email"]
    ET.SubElement(header, "ДокПодтвОтгрНом", РеквНаимДок=TITLE, РеквНомерДок=number, РеквДатаДок=issue)
    organization(header, "СвПокуп", invoice["buyer"], exchange["buyerBank"])
    ET.SubElement(header, "ДенИзм", КодОКВ="643", НаимОКВ="Российский рубль")
    table = ET.SubElement(doc, "ТаблСчФакт")
    net = vat = 0
    count = Decimal(0)
    for i, line in enumerate(invoice["lines"], 1):
        qty = Decimal(str(line["quantity"]))
        if (not qty.is_finite() or qty <= 0 or qty != qty.quantize(Decimal("0.01"))
                or line["unit"] != "шт" or not line["code"] or not line["text"].strip()
                or line['net'] < 0 or line['vat'] < 0 or str(line['vatRate']) not in invoice["taxes"]):
            raise ValueError("Проверьте код, количество и единицу услуги")
        validate_vat(line["net"], line["vat"], int(line["vatRate"]))
        draft = invoice.get("unnumbered") is True
        price = unit_minor(line["net"], qty, line, draft)
        printed = line["net"] + (line["vat"] if invoice["includesVat"] else 0)
        if draft and line.get("sourceGross") == line["net"] + line["vat"]:
            expected = (printed / qty).to_integral_value(rounding=ROUND_HALF_UP)
            matches = expected == line["price"]
        else:
            matches = (line["price"] * qty).to_integral_value(rounding=ROUND_HALF_UP) == printed
        if not matches:
            raise ValueError("Цена и количество расходятся с печатной суммой счёта")
        net += line["net"]
        vat += line["vat"]
        count += qty
        row = ET.SubElement(table, "СведТов", НомСтр=str(i), НаимТов=line["text"],
                            ОКЕИ_Тов="796", НаимЕдИзм=line["unit"], КолТов=f"{qty:.2f}",
                            ЦенаТов=format(price / 100, "f") if price.as_tuple().exponent < 0 else amount(price), СтТовБезНДС=amount(line["net"]),
                            НалСт=f'{line["vatRate"]}%', СтТовУчНал=amount(line["net"] + line["vat"]))
        ET.SubElement(row, "ДопСведТов", ПрТовРаб="3", КодТов=line["code"])
        ET.SubElement(ET.SubElement(row, "Акциз"), "БезАкциз").text = "без акциза"
        ET.SubElement(ET.SubElement(row, "СумНал"), "СумНал").text = amount(line["vat"])
    if (not count or net != invoice["net"] or net + vat != invoice["gross"]
            or len(invoice["taxes"]) != 1 or vat != sum(invoice["taxes"].values())):
        raise ValueError("Итоги счёта расходятся")
    total = ET.SubElement(table, "ВсегоОпл", СтТовБезНДСВсего=amount(net),
                          СтТовУчНалВсего=amount(net + vat), КолНеттоВс=format(count.normalize(), 'f'))
    ET.SubElement(ET.SubElement(total, "СумНалВсего"), "СумНал").text = amount(vat)
    operation = ET.SubElement(ET.SubElement(doc, "СвПродПер"), "СвПер",
                              СодОпер="Товары переданы, работы сданы, услуги оказаны", ДатаПер=issue)
    ET.SubElement(operation, "ОснПер", РеквНаимДок="Договор",
                  РеквНомерДок=invoice["contractNumber"], РеквДатаДок=invoice["contractDate"])
    signer = ET.SubElement(doc, "Подписант", СпосПодтПолном="1", Должн=exchange["position"])
    last, first, middle = exchange["signatory"]
    ET.SubElement(signer, "ФИО", Фамилия=last, Имя=first, Отчество=middle)
    if any(ord(c) < 32 and c not in "\r\n\t" for node in root.iter()
           for value in [*node.attrib.values(), node.text or ""] for c in value):
        raise ValueError("В документе недопустимые символы")
    ET.indent(root)
    body = ET.tostring(root, encoding="unicode").replace("\r\n", "\n").replace("\n", "\r\n")
    return file_id + ".xml", ('<?xml version="1.0" encoding="windows-1251"?>\r\n' + body).encode("cp1251")
