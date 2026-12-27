"""Six-column service invoice. Coordinates are points from the top left of A4."""
import re
from copy import copy
from datetime import date
from decimal import Decimal
from functools import lru_cache, partial
from struct import iter_unpack

from num2words import num2words
from reportlab.pdfbase.pdfmetrics import getFont, registerFont, stringWidth
from reportlab.pdfgen.canvas import Canvas

REG, BOLD = "ContractRegular", "ContractBold"


@lru_cache(maxsize=1)
def register_fonts():
    # 1C embeds integer glyph widths. Keep the standard invoice fonts untouched.
    for source, dest in (("InvoiceRegular", REG), ("InvoiceBold", BOLD)):
        font = copy(getFont(source))
        font.fontName = dest
        font.face = copy(font.face)
        font.face.name += b"-1C"
        font.face.charWidths = {k: round(v) for k, v in font.face.charWidths.items()}
        registerFont(font)


MONTHS = "января февраля марта апреля мая июня июля августа сентября октября ноября декабря".split()
EDGES = (34.23, 58.09, 303.62, 344.30, 375.86, 440.77, 515.91)


@lru_cache(maxsize=2)
def kern_pairs(font):
    # The source form uses Arial's TrueType kern table, in thousandths of an em.
    face = getFont(font).face
    if "kern" not in face.table:
        return {}
    raw = face.get_table("kern")
    if len(raw) < 18 or raw[8] != 0:
        return {}
    limit = 18 + 6 * int.from_bytes(raw[10:12], "big")
    return {(a, b): round(1000 * delta / face.unitsPerEm, 2)
            for a, b, delta in iter_unpack(">HHh", raw[18:limit])}


def wrap(text, width, font, size):
    # Spaces inside 1C service descriptions are significant, even before a wrap.
    result = []
    for paragraph in text.splitlines():
        current = ""
        for word in re.findall(r"\S+ *| +", paragraph):
            if current and stringWidth((current + word).rstrip(), font, size) > width:
                result.append(current)
                current = ""
            if stringWidth(word.rstrip(), font, size) > width:
                raise ValueError("Слишком длинное слово для формы счёта")
            current += word
        result.append(current)
    return result


def party_text(party):
    parts = [party["name"], "ИНН " + party["inn"], "КПП " + party["kpp"], party["address"]]
    if party.get("phone"):
        parts.append("тел.: " + party["phone"])
    return ", ".join(filter(None, parts))


class Form:
    def __init__(self, output):
        self.pdf = Canvas(output, pagesize=(595.32, 841.92), invariant=True)


    def label(self, x, y, value, font=REG, size=9.84, align="left"):
        width = stringWidth(value, font, size)
        if align == "right":
            x -= width
        elif align == "center":
            x -= width / 2
        if x < 30 or x + width > 531:
            raise ValueError("Строка не помещается на странице счёта")
        self.pdf.setFont(font, size)
        x = round(x / .12) * .12
        pairs = kern_pairs(font)
        glyphs = getFont(font).face.charToGlyph
        start = 0
        for i in range(1, len(value)):
            adjust = pairs.get((glyphs.get(ord(value[i-1])), glyphs.get(ord(value[i]))))
            if adjust:
                part = value[start:i]
                self.pdf.drawString(x, 841.92 - y, part)
                x += stringWidth(part, font, size) + adjust * size / 1000
                start = i
        self.pdf.drawString(x, 841.92 - y, value[start:])

    def rule(self, x, y, end, bottom=None, width=.75):
        self.pdf.setStrokeColorRGB(.2, .2, .2)
        self.pdf.setLineWidth(width)
        self.pdf.line(x, 841.92 - y, end, 841.92 - (y if bottom is None else bottom))

    def bank(self, invoice):
        bank, seller = invoice["bank"], invoice["seller"]
        name = bank.get("printName", bank["name"])
        if stringWidth(name, REG, 9) > 275 or stringWidth(seller["name"], REG, 9) > 275:
            raise ValueError("Проверьте краткие названия банка и поставщика")
        for y in (50.17, 84.74, 130.33):
            self.rule(33.48, y, 528.99)
        for x in (33.85, 312.86, 347.54, 528.62):
            self.rule(x, 49.8, x, 130.71)
        self.rule(312.48, 63.14, 347.91)
        self.rule(33.48, 97.69, 313.23)
        self.rule(181.57, 84.36, 181.57, 98.07)
        self.label(35.52, 58.92, name, REG, 9)
        self.label(35.4, 81.84, "Банк получателя", REG, 8.04)
        self.label(314.76, 59.76, "БИК")
        self.label(349.2, 59.4, bank["bik"], REG, 9)
        self.label(314.76, 72.72, "Сч. №")
        self.label(349.2, 71.88, bank["correspondent"], REG, 9)
        self.label(35.76, 94.32, "ИНН")
        self.label(66.96, 93.96, seller["inn"], REG, 9)
        self.label(183.48, 94.32, "КПП")
        self.label(213.24, 93.96, seller["kpp"], REG, 9)
        self.label(314.76, 94.32, "Сч. №")
        self.label(349.2, 93.48, bank["account"], REG, 9)
        self.label(35.52, 106.44, seller["name"], REG, 9)
        self.label(35.4, 127.32, "Получатель", REG, 8.28)

    def heading(self, invoice, number):
        self.bank(invoice)
        day = date.fromisoformat(invoice["date"][:10])
        self.label(36.96, 156.60, f'Счет на оплату № {number} от {day:%d} {MONTHS[day.month-1]} {day.year} г.',
                   BOLD, 14.28)
        self.rule(33.48, 170.07, 515.16, width=1.5)
        y = 186.24
        for key, title, role in (("seller", "Поставщик", "(Исполнитель):"),
                                 ("buyer", "Покупатель", "(Заказчик):")):
            self.label(35.76, y, title)
            self.label(35.76, y + 11.28, role)
            lines = wrap(party_text(invoice[key]), 405, BOLD, 9.84)
            for i, line in enumerate(lines):
                self.label(108.6, y + .12 + i * 11.76, line, BOLD)
            y += 31.8 + (max(2, len(lines)) - 2) * 11.64
        self.label(35.76, y, "Основание:")
        self.label(108.6, y + .12, f'{invoice["contractNumber"]} от {invoice["contractDate"]}', BOLD)
        return y + 10.71

    def header(self, y):
        self.rule(33.48, y, 516.66, width=1.5)
        for x, name in zip((40.2, 120.72, 307.08, 351.96, 395.76, 461.76),
                           ("№", "Товары (работы, услуги)", "Кол-во", "Ед.", "Цена", "Сумма")):
            self.label(x, y + 9.33, name, BOLD)
        self.grid(y, y + 12.59)
        return y + 12.59

    def grid(self, y, bottom):
        for x in EDGES:
            width = 1.5 if x in (EDGES[0], EDGES[-1]) else .75
            self.rule(x, round(y - .375, 2), x, round(bottom + .375, 2), width)
        self.rule(33.48, round(bottom, 2), 516.66)

    def unit_price(self, line, qty, money):
        if self.unnumbered and line.get("sourceGross") == line["net"] + line["vat"]:
            from render_trip_upd import unit_minor
            total = line["net"] + (line["vat"] if self.inclusive else 0)
            rate = unit_minor(total, qty, line, True)
            if rate.as_tuple().exponent < 0:
                return f"{rate / 100:,f}".replace(",", " ").replace(".", ",")
        return money(line["price"])

    def item(self, i, y, line, money):
        lines = wrap(line["text"], 242, REG, 8.04)
        height = 10.8 + (len(lines) - 1) * 9.24
        if height > 650:
            raise ValueError("Слишком длинная строка счёта")
        if y + height > 724:
            self.rule(33.48, y, 516.66, width=1.5)
            self.pdf.showPage()
            y = self.header(35.91)
        put = partial(self.label, font=REG, size=8.04)
        baseline = y + 7.78
        # The form uses the nominal advances of its 1C print grid.
        index = str(i)
        put(45.72 - 2.28 * len(index) + .36 * index.count("11"), baseline, index)
        for j, text in enumerate(lines):
            put(59.64, baseline + 9.24 * j, text)
        qty = Decimal(str(line["quantity"]))
        values = (format(qty.normalize(), "f").replace(".", ","), line["unit"],
                  self.unit_price(line, qty, money), money(line["net"] + (line["vat"] if self.inclusive else 0)))
        for k, (x, value) in enumerate(zip((342.12, 345.84, 438.72, 513.48), values), 2):
            if stringWidth(value, REG, 8.04) > EDGES[k+1] - EDGES[k] - 3:
                raise ValueError("Значение не помещается в столбец счёта")
            put(x, baseline, value, align="left" if k == 3 else "right")
        self.grid(y, y + height)
        return y + height

    def totals(self, invoice, y, money):
        self.rule(33.48, y + .37, 516.66, width=1.5)
        if y + 86 > 724:
            self.pdf.showPage()
            y = 35.54
        vat = sum(invoice["taxes"].values())
        rate, = invoice["taxes"]
        tax = "В том числе НДС" if self.inclusive else "Сумма НДС"
        base = invoice["gross"] if self.inclusive else invoice["net"]
        for i, (name, value) in enumerate((("Итого:", base), (f"{tax} {rate}%:", vat),
                                           ("Всего к оплате:", invoice["gross"]))):
            x = 363.96 if i == 2 else 440.1 - stringWidth(name, BOLD, 9.84)
            self.label(x, y + 16.66 + i * 12.96, name, BOLD)
            printed = money(value)
            width = sum(5.52 if c.isdigit() else 2.76 for c in printed)
            self.label(512.88 - width, y + 16.66 + i * 12.96, printed, BOLD)
        self.label(35.76, y + 55.42,
                   f'Всего наименований {len(invoice["lines"])}, на сумму {money(invoice["gross"])} руб.')
        words = num2words(Decimal(invoice["gross"]) / 100, lang="ru", to="currency", currency="RUB", cents=False)
        lines = wrap(words.replace(", ", " ").capitalize(), 478, BOLD, 9.84)
        for i, line in enumerate(lines):
            self.label(35.88, y + 68.5 + 11.76 * i, line, BOLD)
        sig = y + 79.09 + 11.76 * (len(lines) - 1)
        if sig + 35 > 724:
            self.pdf.showPage()
            sig = 35.91
        self.rule(33.48, sig, 515.16, width=1.5)
        for x, label, left, end, name in ((35.88, "Руководитель", 117.48, 300, invoice["director"]),
                                          (318.12, "Бухгалтер", 380.76, 515.16, invoice["accountant"])):
            self.label(x, sig + 30.93, label, BOLD)
            self.rule(left, sig + 34.18, end)
            self.label(end - (1.92 if x < 200 else 1.68), sig + 31.29, name, REG, 8.04, "right")


def render_contract(invoice, output, number, money):
    register_fonts()
    form = Form(output)
    form.unnumbered = invoice.get("unnumbered") is True
    form.inclusive = invoice["includesVat"]
    form.pdf.setTitle(f'Счет на оплату № {number} от {invoice["date"]}')
    y = form.header(form.heading(invoice, number))
    for i, row in enumerate(invoice["lines"], 1):
        y = form.item(i, y, row, money)
    form.totals(invoice, y, money)
    form.pdf.save()
