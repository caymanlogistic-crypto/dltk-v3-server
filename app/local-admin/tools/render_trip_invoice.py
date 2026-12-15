import json
import sys
from datetime import date
from decimal import Decimal
from html import escape

from num2words import num2words
from reportlab.lib import colors
from reportlab.lib.enums import TA_CENTER, TA_RIGHT
from reportlab.lib.pagesizes import A4
from reportlab.lib.styles import ParagraphStyle
from reportlab.lib.units import mm
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.platypus import (
    BaseDocTemplate, Frame, PageTemplate, Paragraph, Spacer, Table,
)


LEFT = 33
BANK_WIDTHS = [134, 144, 69, 182]
ITEM_WIDTHS = [16, 144, 35, 30, 65, 65, 48, 65, 61]
WIDTH = sum(ITEM_WIDTHS)
BORDER = 0.6
PAYMENT_TERMS = (
    "Оплачивая настоящий счет, клиент подтверждает факт надлежащего оказания услуг и отсутствие претензий "
    "по оказанным услугам."
)


def money(minor):
    return f"{Decimal(minor) / 100:,.2f}".replace(",", " ").replace(".", ",")


def paragraph(value, size=9, *, bold=False, align=0, leading=None):
    style = ParagraphStyle(
        "Invoice", fontName="InvoiceBold" if bold else "InvoiceRegular",
        fontSize=size, leading=leading or size * 1.15, alignment=align, splitLongWords=True,
    )
    return Paragraph(escape(str(value)).replace("\n", "<br/>"), style)


def table(rows, widths, extra=(), *, repeat=0, padding=0, split_in_row=0):
    result = Table(rows, colWidths=widths, hAlign="LEFT", repeatRows=repeat, splitInRow=split_in_row)
    result.setStyle([
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING", (0, 0), (-1, -1), 2),
        ("RIGHTPADDING", (0, 0), (-1, -1), 2),
        ("TOPPADDING", (0, 0), (-1, -1), padding),
        ("BOTTOMPADDING", (0, 0), (-1, -1), padding),
        *extra,
    ])
    return result


def bank_table(seller, bank):
    return table([
        [paragraph(f"ИНН {seller['inn']}"), paragraph(f"КПП {seller['kpp']}"),
         paragraph("Сч. №", align=TA_CENTER), paragraph(bank["account"])],
        [paragraph("Получатель\n" + (bank["recipient"] or seller["name"])), "", "", ""],
        [paragraph(f"Банк получателя\n{bank['bik']} {bank['name']}"), "",
         paragraph("БИК", align=TA_CENTER), paragraph(bank["bik"])],
        ["", "", paragraph("Сч. №", align=TA_CENTER), paragraph(bank["correspondent"])],
    ], BANK_WIDTHS, [
        ("SPAN", (0, 1), (1, 1)), ("SPAN", (0, 2), (1, 3)),
        ("SPAN", (2, 0), (2, 1)), ("SPAN", (3, 0), (3, 1)),
        ("BOX", (0, 0), (-1, -1), BORDER, colors.black),
        ("LINEAFTER", (0, 0), (0, 0), BORDER, colors.black),
        ("LINEAFTER", (1, 0), (1, -1), BORDER, colors.black),
        ("LINEAFTER", (2, 0), (2, -1), BORDER, colors.black),
        ("LINEBELOW", (0, 0), (1, 0), BORDER, colors.black),
        ("LINEBELOW", (0, 1), (-1, 1), BORDER, colors.black),
        ("LINEBELOW", (2, 2), (-1, 2), BORDER, colors.black),
    ], padding=0.8)


def party_details(party):
    values = [party["name"]]
    if party["inn"]:
        values.append(f"ИНН: {party['inn']}")
    if party["kpp"]:
        values.append(f"КПП: {party['kpp']}")
    if party["address"]:
        values.append(party["address"])
    return ", ".join(values)


def items_table(invoice, footer):
    header = [
        "№", "Наименование работ,\nуслуг", "Ед.", "Кол.", "Цена,\nруб.", "Сумма,\nруб.",
        "Ставка\nНДС", "НДС,\nруб.", "Всего,\nруб.",
    ]
    rows = [[paragraph(label, align=TA_CENTER) for label in header]]
    for index, line in enumerate(invoice["lines"], start=1):
        rate = "Без НДС" if line["vatRate"] == "none" else f"{line['vatRate']}%"
        rows.append([
            paragraph(index, align=TA_CENTER), paragraph(line["text"]),
            paragraph(line["unit"], align=TA_CENTER),
            paragraph(line["quantity"].replace(".", ","), align=TA_CENTER),
            paragraph(money(line["price"]), align=TA_RIGHT),
            paragraph(money(line["net"]), align=TA_RIGHT),
            paragraph(rate, align=TA_CENTER),
            paragraph(money(line["vat"]), align=TA_RIGHT),
            paragraph(money(line["net"] + line["vat"]), align=TA_RIGHT),
        ])
    rows.append([
        paragraph("ИТОГО:"), "", "", "", "",
        paragraph(money(invoice["net"]), align=TA_RIGHT), paragraph("Х", align=TA_CENTER),
        paragraph(money(sum(invoice["taxes"].values())), align=TA_RIGHT),
        paragraph(money(invoice["gross"]), align=TA_RIGHT),
    ])
    rows.append([footer] + [""] * (len(ITEM_WIDTHS) - 1))
    return table(rows, ITEM_WIDTHS, [
        ("GRID", (0, 0), (-1, -2), BORDER, colors.black),
        ("SPAN", (0, -2), (4, -2)),
        ("SPAN", (0, -1), (-1, -1)),
        ("LEFTPADDING", (0, -1), (-1, -1), 0),
        ("RIGHTPADDING", (0, -1), (-1, -1), 0),
        ("NOSPLIT", (0, -3), (-1, -1)),
    ], repeat=1, padding=0.65, split_in_row=1)


def signatures(director, accountant):
    blocks = []
    for label, signer in (("Директор", director), ("Главный бухгалтер", accountant)):
        blocks.extend([
            Spacer(1, 9),
            paragraph(label, bold=True),
            Spacer(1, 10),
            table([["", "", paragraph(signer)]], [88, 30, WIDTH - 118], [
                ("LINEBELOW", (0, 0), (0, 0), 0.45, colors.black),
            ]),
        ])
    return blocks


def training_footer(canvas, _document):
    canvas.saveState()
    canvas.setFont("InvoiceBold", 9)
    canvas.drawString(LEFT, 9 * mm, "Учебный документ. Оплате не подлежит.")
    canvas.restoreState()


def render(invoice, output):
    issue = date.fromisoformat(invoice["date"][:10])
    training = invoice.get("training", False)
    label = "Учебный счёт" if training else "Счет"
    title = f"{label} №{invoice['number']} от {issue:%d.%m.%Y}"
    frame = Frame(LEFT, 35, WIDTH, A4[1] - 75,
                  topPadding=0, rightPadding=0, bottomPadding=0, leftPadding=0)
    template = PageTemplate(frames=[frame], **({"onPage": training_footer} if training else {}))
    document = BaseDocTemplate(output, pagesize=A4, title=title, invariant=True, pageTemplates=[template])

    seller = invoice["seller"]
    contacts = ", ".join(value for value in (seller["address"], f"тел.: {seller['phone']}" if seller["phone"] else "") if value)
    header = [paragraph("\n".join(filter(None, (seller["name"], contacts))), 10.5, bold=True), Spacer(1, 10)]
    if not training:
        header.extend([
            paragraph("Образец заполнения платежного поручения", 8.5), Spacer(1, 2),
            bank_table(seller, invoice["bank"]), Spacer(1, 15),
        ])
    header.extend([paragraph(title, 11.5, bold=True, align=TA_CENTER), Spacer(1, 20),
                   paragraph("Покупатель: " + party_details(invoice["buyer"]))])
    if not training:
        header.append(paragraph(PAYMENT_TERMS))

    words = num2words(Decimal(invoice["gross"]) / 100, lang="ru", to="currency", currency="RUB", cents=False)
    footer = [
        Spacer(1, 10),
        paragraph(f"Всего наименований {len(invoice['lines'])}, на сумму {money(invoice['gross'])} руб."),
        paragraph(words.replace(", ", " ").capitalize(), bold=True),
    ]
    if not training:
        footer.extend(signatures(invoice["director"], invoice["accountant"]))
    document.build([*header, Spacer(1, 5), items_table(invoice, footer)])


if __name__ == "__main__":
    pdfmetrics.registerFont(TTFont("InvoiceRegular", sys.argv[1]))
    pdfmetrics.registerFont(TTFont("InvoiceBold", sys.argv[2]))
    render(json.load(sys.stdin.buffer), sys.stdout.buffer)
