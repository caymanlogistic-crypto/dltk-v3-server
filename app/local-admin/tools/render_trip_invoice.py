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
    BaseDocTemplate, Frame, HRFlowable, KeepTogether, PageTemplate, Paragraph, Spacer, Table,
)


MONTHS = (
    "января", "февраля", "марта", "апреля", "мая", "июня",
    "июля", "августа", "сентября", "октября", "ноября", "декабря",
)
WIDTH = 482
LEFT = 34
HEADER_WIDTHS = [147.6, 131.4, 34.6, 181]
ITEM_WIDTHS = [24.1, 245.5, 40.7, 31.6, 64.9, 75.2]


def money(minor):
    return f"{Decimal(minor) / 100:,.2f}".replace(",", " ").replace(".", ",")


def paragraph(value, size=9.8, *, bold=False, align=0, leading=None, indent=0):
    style = ParagraphStyle(
        "Invoice", fontName="InvoiceBold" if bold else "InvoiceRegular",
        fontSize=size, leading=leading or size * 1.1, alignment=align,
        splitLongWords=True, leftIndent=indent,
    )
    return Paragraph(escape(str(value)).replace("\n", "<br/>"), style)


def table(rows, widths, extra=(), *, repeat=0, padding=0, min_heights=None, split_in_row=0):
    result = Table(rows, colWidths=widths, minRowHeights=min_heights, hAlign="LEFT", repeatRows=repeat,
                   splitInRow=split_in_row)
    result.setStyle([
        ("VALIGN", (0, 0), (-1, -1), "TOP"),
        ("LEFTPADDING", (0, 0), (-1, -1), 1.5),
        ("RIGHTPADDING", (0, 0), (-1, -1), 1.5),
        ("TOPPADDING", (0, 0), (-1, -1), padding),
        ("BOTTOMPADDING", (0, 0), (-1, -1), padding),
        *extra,
    ])
    return result


def bank_table(seller, bank):
    bottom = ("VALIGN", (0, 1), (0, 1), "BOTTOM")
    return table([
        [paragraph(bank["name"], 9), "", paragraph("БИК", 9), paragraph(bank["bik"], 9)],
        [paragraph("Банк получателя", 8), "", paragraph("Сч. №", 9), paragraph(bank["correspondent"], 9)],
        [paragraph(f"ИНН    {seller['inn']}", 9), paragraph(f"КПП    {seller['kpp']}", 9),
         paragraph("Сч. №", 9), paragraph(bank["account"], 9)],
        [paragraph(seller["name"], 9), "", "", ""],
        [paragraph("Получатель", 8), "", "", ""],
    ], HEADER_WIDTHS, [
        ("SPAN", (0, 0), (1, 0)), ("SPAN", (0, 1), (1, 1)),
        ("SPAN", (0, 3), (1, 3)), ("SPAN", (0, 4), (1, 4)),
        ("SPAN", (2, 2), (2, 4)), ("SPAN", (3, 2), (3, 4)),
        ("BOX", (0, 0), (-1, -1), 0.75, colors.black),
        ("LINEAFTER", (1, 0), (1, -1), 0.75, colors.black),
        ("LINEAFTER", (2, 0), (2, -1), 0.75, colors.black),
        ("LINEAFTER", (0, 2), (0, 2), 0.75, colors.black),
        ("LINEBELOW", (2, 0), (2, 0), 0.75, colors.black),
        ("LINEBELOW", (0, 1), (-1, 1), 0.75, colors.black),
        ("LINEBELOW", (0, 2), (1, 2), 0.75, colors.black),
        bottom,
    ], padding=1, min_heights=[13, 22, 13, 19, 13])


def party_details(party):
    values = [party["name"]]
    if party["inn"]:
        values.append(f"ИНН {party['inn']}")
    if party["kpp"]:
        values.append(f"КПП {party['kpp']}")
    values.extend(value for value in (party["address"], f"тел.: {party['phone']}" if party["phone"] else "") if value)
    return ", ".join(values)


def items_table(lines):
    header = ["№", "Товары (работы, услуги)", "Кол-во", "Ед.", "Цена", "Сумма"]
    rows = [[paragraph(label, bold=True, align=TA_CENTER) for label in header]]
    for index, line in enumerate(lines, start=1):
        quantity = line["quantity"].replace(".", ",")
        rows.append([
            paragraph(index, 8, align=TA_CENTER, leading=9.2), paragraph(line["text"], 8, leading=9.2),
            paragraph(quantity, 8, align=TA_RIGHT, leading=9.2), paragraph(line["unit"], 8, leading=9.2),
            paragraph(money(line["price"]), 8, align=TA_RIGHT, leading=9.2),
            paragraph(money(line["net"]), 8, align=TA_RIGHT, leading=9.2),
        ])
    return table(rows, ITEM_WIDTHS, [
        ("GRID", (0, 0), (-1, -1), 0.75, colors.black),
        ("BOX", (0, 0), (-1, -1), 1.5, colors.black),
    ], repeat=1, padding=0.8, split_in_row=1)


def summary(invoice, director, accountant):
    training = invoice.get("training", False)
    amounts = [("Итого:", invoice["net"])]
    for rate, total in invoice["taxes"].items():
        amounts.append(("Без НДС:" if rate == "none" else f"Сумма НДС {rate}%:", total))
    amounts.append(("Сумма учебного счёта:" if training else "Всего к оплате:", invoice["gross"]))
    totals = [[paragraph(label, bold=True, align=TA_RIGHT), paragraph(money(total), bold=True, align=TA_RIGHT)]
              for label, total in amounts]
    words = num2words(Decimal(invoice["gross"]) / 100, lang="ru", to="currency", currency="RUB", cents=False)
    names = len(invoice["lines"])
    blocks = [
        Spacer(1, 5.5),
        table(totals, [407, 75], padding=1.1),
        paragraph(f"Всего наименований {names}, на сумму {money(invoice['gross'])} руб.", indent=1.5),
        Spacer(1, 2),
        paragraph(words.replace(", ", " ").capitalize(), bold=True, indent=1.5),
        Spacer(1, 7),
        HRFlowable(width=WIDTH, thickness=1.5, color=colors.black, hAlign="LEFT"),
    ]
    if not training:
        blocks.extend([Spacer(1, 20), table([[
            paragraph("Руководитель", bold=True), paragraph(director, 8.5, align=TA_RIGHT), "",
            paragraph("Бухгалтер", bold=True), paragraph(accountant, 8.5, align=TA_RIGHT),
        ]], [83.5, 182.3, 16.8, 63.3, 136.1], [
            ("LINEBELOW", (1, 0), (1, 0), 0.75, colors.black),
            ("LINEBELOW", (4, 0), (4, 0), 0.75, colors.black),
        ])])
    return KeepTogether(blocks)


def training_footer(canvas, _document):
    canvas.saveState()
    canvas.setFont("InvoiceBold", 9)
    canvas.drawString(LEFT, 9 * mm, "Учебный документ. Оплате не подлежит.")
    canvas.restoreState()


def render(invoice, output):
    issue = date.fromisoformat(invoice["date"][:10])
    training = invoice.get("training", False)
    label = "Учебный счёт" if training else "Счет на оплату"
    title = f"{label} № {invoice['number']} от {issue.day:02d} {MONTHS[issue.month - 1]} {issue.year} г."
    frame = Frame(LEFT, 42, sum(HEADER_WIDTHS), A4[1] - 64,
                  topPadding=0, rightPadding=0, bottomPadding=0, leftPadding=0)
    template = PageTemplate(frames=[frame], **({"onPage": training_footer} if training else {}))
    document = BaseDocTemplate(output, pagesize=A4, title=title, invariant=True, pageTemplates=[template])
    details = [
        [paragraph("Поставщик\n(Исполнитель):", 9.5), paragraph(party_details(invoice["seller"]), bold=True)],
        [paragraph("Покупатель\n(Заказчик):", 9.5), paragraph(party_details(invoice["buyer"]), bold=True)],
        [paragraph("Основание:", 9.5), paragraph(invoice["contract"], bold=True)],
    ]
    header = [Spacer(1, 28)]
    if not training:
        header.extend([bank_table(invoice["seller"], invoice["bank"]), Spacer(1, 10.5)])
    document.build([
        *header, paragraph(title, 14.3, bold=True, indent=3), Spacer(1, 11),
        HRFlowable(width=WIDTH, thickness=1.5, color=colors.black, hAlign="LEFT"),
        Spacer(1, 2), table(details, [74, 408], padding=4),
        Spacer(1, 5), items_table(invoice["lines"]),
        summary(invoice, invoice["director"], invoice["accountant"]),
    ])


if __name__ == "__main__":
    pdfmetrics.registerFont(TTFont("InvoiceRegular", sys.argv[1]))
    pdfmetrics.registerFont(TTFont("InvoiceBold", sys.argv[2]))
    render(json.load(sys.stdin.buffer), sys.stdout.buffer)
