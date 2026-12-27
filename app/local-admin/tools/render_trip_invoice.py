import json
import sys
from datetime import date
from decimal import Decimal
from math import floor

from num2words import num2words
from reportlab.lib.utils import simpleSplit
from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont
from reportlab.pdfgen.canvas import Canvas


PAGE_WIDTH, PAGE_HEIGHT = 595.32, 841.92
BODY_BOTTOM = 805
REGULAR, BOLD = "InvoiceRegular", "InvoiceBold"
TEXT_SIZE = 9.48
LINE_STEP = 10.92
ROW_PADDING = 1.68
TOTAL_HEIGHT = 12.84
ITEM_EDGES = (33.6, 48.48, 193.2, 228.12, 258, 322.8, 387.72, 432.6, 497.4, 562.2)
MONEY_COLUMNS = (4, 5, 7, 8)
HEADER_TEXT = (
    (35.64, "№", None),
    (71.04, "Наименование работ,", (108.96, "услуг")),
    (203.04, "Ед.", None),
    (233.4, "Кол.", None),
    (277.32, "Цена,", (281.88, "rub.")),
    (338.76, "Сумма,", (346.8, "rub.")),
    (394.32, "Ставка", (399.72, "НДС")),
    (453.24, "НДС,", (456.48, "rub.")),
    (515.64, "Всего,", (521.28, "rub.")),
)
PAYMENT_TERMS = (
    "Оплачивая настоящий счет, клиент подтверждает факт надлежащего оказания услуг и отсутствие претензий по",
    "оказанным услугам.",
)


def money(minor):
    return f"{Decimal(minor) / 100:,.2f}".replace(",", " ").replace(".", ",")


def fit_lines(value, width, font=REGULAR, size=TEXT_SIZE):
    lines = []
    for line in str(value).split("\n"):
        for wrapped in simpleSplit(line, font, size, width) or [""]:
            if pdfmetrics.stringWidth(wrapped, font, size) <= width:
                lines.append(wrapped)
                continue
            # A continuous code or reference can be wider than the service cell.
            part = ""
            for char in wrapped:
                if pdfmetrics.stringWidth(part + char, font, size) > width:
                    lines.append(part)
                    part = ""
                part += char
            lines.append(part)
    return lines


def label(canvas, x, y, value, font=REGULAR, size=TEXT_SIZE):
    canvas.setFont(font, size)
    canvas.drawString(x, PAGE_HEIGHT - y, str(value))


def rule(canvas, x1, y1, x2, y2):
    canvas.line(x1, PAGE_HEIGHT - y1, x2, PAGE_HEIGHT - y2)


def grid_row(canvas, top, bottom, edges):
    rule(canvas, edges[0], bottom, edges[-1], bottom)
    for edge in edges:
        rule(canvas, edge, top, edge, bottom)


def bank_block(canvas, seller, bank, offset):
    left, kpp, bank_code, account, right = 33.6, 168.24, 312.84, 382.68, 562.2
    top = 101.28 + offset
    recipient = fit_lines(bank["recipient"] or seller["name"], bank_code - left - 4)
    bank_name = fit_lines(f"{bank['bik']} {bank['name']}", bank_code - left - 4)
    recipient_extra = (len(recipient) - 1) * LINE_STEP
    bank_extra = (len(bank_name) - 1) * LINE_STEP
    bank_top = top + 36.12 + recipient_extra
    bottom = bank_top + 25.2 + bank_extra

    label(canvas, 35.16, top - 5.76, "Образец заполнения платежного поручения", size=8.52)
    rule(canvas, left, top, right, top)
    rule(canvas, left, top + 12.6, bank_code, top + 12.6)
    rule(canvas, left, bank_top, right, bank_top)
    rule(canvas, bank_code, bank_top + 12.6, account, bank_top + 12.6)
    rule(canvas, left, bottom, right, bottom)
    rule(canvas, kpp, top, kpp, top + 12.6)
    for edge in (left, bank_code, account, right):
        rule(canvas, edge, top, edge, bottom)

    label(canvas, 35.4, top + 9.24, f"ИНН {seller['inn']}")
    label(canvas, 170.04, top + 9.24, f"КПП {seller['kpp']}")
    label(canvas, 333.84, top + 9.24, "Сч. №")
    label(canvas, 384.48, top + 9.24, bank["account"])
    label(canvas, 35.4, top + 21.84, "Получатель")
    for index, line in enumerate(recipient):
        label(canvas, 35.4, top + 32.76 + index * LINE_STEP, line)
    label(canvas, 35.4, bank_top + 9.24, "Банк получателя")
    for index, line in enumerate(bank_name):
        label(canvas, 35.4, bank_top + 20.16 + index * LINE_STEP, line)
    label(canvas, 338.16, bank_top + 9.24, "БИК")
    label(canvas, 384.48, bank_top + 9.24, bank["bik"])
    label(canvas, 333.84, bank_top + 21.84, "Сч. №")
    label(canvas, 384.48, bank_top + 21.84, bank["correspondent"])
    return recipient_extra + bank_extra


def invoice_heading(canvas, invoice, title, training):
    seller, buyer = invoice["seller"], invoice["buyer"]
    seller_name = fit_lines(seller["name"], 526, BOLD, 10.44)
    contacts = ", ".join(filter(None, (seller["address"], f"тел.: {seller['phone']}" if seller["phone"] else "")))
    seller_lines = seller_name + (fit_lines(contacts, 526, BOLD, 10.44) if contacts else [])
    for index, line in enumerate(seller_lines):
        label(canvas, 35.88, 48.96 + index * 12.36, line, BOLD, 10.44)
    shift = (len(seller_lines) - 3) * 12.36
    if not training:
        shift += bank_block(canvas, seller, invoice["bank"], shift)
    else:
        shift -= 75

    canvas.setFont(BOLD, 11.4)
    canvas.drawCentredString(PAGE_WIDTH / 2, PAGE_HEIGHT - 189.24 - shift, title)
    buyer_fields = [buyer["name"]]
    if buyer["inn"]:
        buyer_fields.append(f"ИНН: {buyer['inn']}")
    if buyer["address"]:
        buyer_fields.append(buyer["address"])
    buyer_lines = fit_lines("Покупатель: " + ", ".join(buyer_fields), 525)
    for index, line in enumerate(buyer_lines):
        label(canvas, 35.4, 223.2 + shift + index * LINE_STEP, line)
    shift += (len(buyer_lines) - 2) * LINE_STEP
    if not training:
        for index, line in enumerate(PAYMENT_TERMS):
            label(canvas, 35.4, 246.72 + shift + index * LINE_STEP, line)
    else:
        shift -= 23.52
    return 265.8 + shift


def table_header(canvas, top):
    rule(canvas, ITEM_EDGES[0], top, ITEM_EDGES[-1], top)
    for x, value, second in HEADER_TEXT:
        label(canvas, x, top + 9.24, value)
        if second:
            label(canvas, second[0], top + 22.08, second[1])
    bottom = top + 25.68
    grid_row(canvas, top, bottom, ITEM_EDGES)
    return bottom


def cell(canvas, column, y, value, *, right=False):
    left, end = ITEM_EDGES[column:column + 2]
    canvas.setFont(REGULAR, TEXT_SIZE)
    if right:
        canvas.drawRightString(end - 2.45, PAGE_HEIGHT - y, str(value))
    else:
        canvas.drawCentredString((left + end) / 2, PAGE_HEIGHT - y, str(value))


def item_cells(number, item):
    rate = "Без НДС" if item["vatRate"] == "none" else f"{item['vatRate']}%"
    values = (number, item["text"], item["unit"], item["quantity"].replace(".", ","),
              money(item["price"]), money(item["net"]), rate, money(item["vat"]),
              money(item["net"] + item["vat"]))
    return [
        fit_lines(value, ITEM_EDGES[column + 1] - ITEM_EDGES[column] - (4.9 if column in MONEY_COLUMNS else 3.6))
        for column, value in enumerate(values)
    ]


def item_part(canvas, top, cells, start, count):
    for column, lines in enumerate(cells):
        for index, value in enumerate(lines[start:start + count]):
            baseline = top + 9.24 + index * LINE_STEP
            if column == 1:
                label(canvas, 50.28, baseline, value)
            else:
                cell(canvas, column, baseline, value, right=column in MONEY_COLUMNS)
    bottom = top + ROW_PADDING + count * LINE_STEP
    grid_row(canvas, top, bottom, ITEM_EDGES)
    return bottom

def invoice_footer(canvas, invoice, top, training, totals, words):
    y = top + 9.24
    label(canvas, 35.4, y, "ИТОГО:")
    cell(canvas, 6, y, "X")
    for column, lines in totals.items():
        for index, value in enumerate(lines):
            cell(canvas, column, y + index * LINE_STEP, value, right=True)
    bottom = top + TOTAL_HEIGHT + (max(map(len, totals.values())) - 1) * LINE_STEP
    grid_row(canvas, top, bottom, (ITEM_EDGES[0], *ITEM_EDGES[5:]))
    label(canvas, 35.4, bottom + 19.2,
          f"Всего наименований {len(invoice['lines'])}, на сумму {money(invoice['gross'])} руб.")
    for index, line in enumerate(words):
        label(canvas, 35.64, bottom + 31.92 + index * LINE_STEP, line, BOLD)
    bottom += (len(words) - 1) * LINE_STEP
    if not training:
        label(canvas, 34.92, bottom + 54.48, "Директор", BOLD)
        label(canvas, 156.48, bottom + 80.16, invoice["director"])
        rule(canvas, 33.24, bottom + 81.96, 123, bottom + 81.96)
        label(canvas, 35.64, bottom + 103.92, "Главный бухгалтер", BOLD)
        label(canvas, 155.76, bottom + 127.92, invoice["accountant"])
        rule(canvas, 33.24, bottom + 130.44, 123, bottom + 130.44)
        label(canvas, 240.6, bottom + 144, "М.П.")

def page_setup(canvas, training):
    canvas.setLineWidth(0.71)
    if training:
        label(canvas, ITEM_EDGES[0], 816, "Учебный документ. Оплате не подлежит.", BOLD)


def line_capacity(top, reserve=0):
    return floor((BODY_BOTTOM - top - reserve - ROW_PADDING) / LINE_STEP)


def render(invoice, output):
    issue = date.fromisoformat(invoice["date"][:10])
    training = invoice.get("training", False)
    number = invoice["number"]
    if invoice.get("unnumbered") is True and not training and number == "":
        number = " " * 12
    elif not str(number or "").strip():
        raise ValueError("Missing invoice number")
    if invoice.get("layout") == "contract-6" and not training:
        from render_contract_invoice import render_contract
        return render_contract(invoice, output, number, money)
    title = f"{'Учебный счёт' if training else 'Счет'} №{number} от {issue:%d.%m.%Y}"
    canvas = Canvas(output, pagesize=(PAGE_WIDTH, PAGE_HEIGHT), invariant=True)
    canvas.setTitle(title)
    page_setup(canvas, training)
    y = table_header(canvas, invoice_heading(canvas, invoice, title, training))
    continuation_top = 40
    continuation_body = continuation_top + 25.68
    amounts = {5: invoice["net"], 7: sum(invoice["taxes"].values()), 8: invoice["gross"]}
    totals = {
        column: fit_lines(money(amount), ITEM_EDGES[column + 1] - ITEM_EDGES[column] - 4.9)
        for column, amount in amounts.items()
    }
    words = num2words(Decimal(invoice["gross"]) / 100, lang="ru", to="currency", currency="RUB", cents=False)
    words = fit_lines(words.replace(", ", " ").capitalize(), 526, BOLD)
    footer_space = TOTAL_HEIGHT + (37 if training else 148)
    footer_space += (max(map(len, totals.values())) + len(words) - 2) * LINE_STEP

    for number, item in enumerate(invoice["lines"], start=1):
        cells = item_cells(number, item)
        total_lines = max(map(len, cells))
        is_last = number == len(invoice["lines"])
        reserve = footer_space if is_last else 0
        start = 0
        while start < total_lines:
            remaining = total_lines - start
            capacity = line_capacity(y)
            if remaining <= line_capacity(y, reserve):
                take = remaining
            elif (capacity <= 0 or remaining <= line_capacity(continuation_body, reserve)
                  or (is_last and remaining == 1)):
                canvas.showPage()
                page_setup(canvas, training)
                y = table_header(canvas, continuation_top)
                continue
            else:
                # The last item always keeps a part with the totals and signatures.
                take = min(capacity, remaining - int(is_last))
            y = item_part(canvas, y, cells, start, take)
            start += take

    invoice_footer(canvas, invoice, y, training, totals, words)
    canvas.save()


if __name__ == "__main__":
    pdfmetrics.registerFont(TTFont(REGULAR, sys.argv[1]))
    pdfmetrics.registerFont(TTFont(BOLD, sys.argv[2]))
    invoice = json.load(sys.stdin.buffer)
    if sys.argv[3:] == ["--draft-pair"]:
        from io import BytesIO
        from trip_diadoc_pair import pair_attachments, unnumbered_attachments

        exchange = invoice.pop("exchange")
        if invoice.get("unnumbered") is True:
            output = BytesIO()
            render(invoice, output)
            documents = unnumbered_attachments(invoice, exchange, output.getvalue())
        else:
            documents = pair_attachments(invoice, exchange)
        sys.stdout.buffer.write(json.dumps(documents, ensure_ascii=False).encode("utf-8"))
    else:
        render(invoice, sys.stdout.buffer)
