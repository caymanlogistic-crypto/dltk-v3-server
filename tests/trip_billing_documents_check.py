"""Synthetic fixtures only. Run with python -B tests/trip_billing_documents_check.py."""
import json
import subprocess
import sys
import unittest
from base64 import b64decode
from copy import deepcopy
from datetime import datetime
from io import BytesIO
from pathlib import Path
from unittest.mock import patch
from xml.etree import ElementTree as ET

from reportlab.pdfbase import pdfmetrics
from reportlab.pdfbase.ttfonts import TTFont

TOOLS = Path(__file__).resolve().parents[1] / "app" / "local-admin" / "tools"
sys.path.insert(0, str(TOOLS))
from render_trip_invoice import BOLD, REGULAR, render
from render_contract_invoice import Form
from trip_billing_export import document_pair, from_onec
from render_trip_upd import seller_xml
from trip_diadoc_pair import pair_draft, unnumbered_attachments


def fixture():
    item = dict(Ref_Key="record", LineNumber=1, Содержание='Оказание услуг & "разгрузка"', Количество=3,
                Цена=122, Сумма=366, СуммаНДС=66, Номенклатура="svc", СтавкаНДС="НДС22")
    product = dict(Ref_Key="svc", Code="БП-00000001", Услуга=True, ЕдиницаИзмерения_Key="piece")
    refs = dict(Организация_Key="org", Контрагент_Key="customer", ДоговорКонтрагента_Key="contract",
                ВалютаДокумента_Key="rub")
    record = dict(refs, Ref_Key="record", Posted=True, DeletionMark=False, Number="00БП-001234",
                  Date="2026-03-01T10:00:00", СуммаВключаетНДС=True, СуммаДокумента=366, Товары=[item])
    party = dict(name="Учебная организация", inn="0000000000", kpp="000000000", address="Учебная ул.",
                 phone="123")
    bank = dict(name="Банк", bik="0"*9, account="0"*20, correspondent="0"*20)
    profile = dict(refs=refs, currency="643", units={"piece": "шт"}, contractNumber="TEST/1",
                   contractDate="02.01.2026", bank=bank, director="Иванов И. И.", accountant="Петрова А. А.",
                   seller=party, buyer=dict(party, name="Покупатель", inn="0000000001", phone=""))
    exchange = dict(seller=[party["inn"], party["kpp"]], buyer=[profile["buyer"]["inn"], party["kpp"]],
                    recipient="2BEbuyer", sender="2BMseller", buyerBank=bank, email="a@example.invalid",
                    position="Директор", signatory=["Иванов", "Иван", "Иванович"], okpo="00000000")
    return record, profile, {"svc": product}, exchange


class ContractExport(unittest.TestCase):
    def setUp(self):
        self.raw, self.profile, self.items, self.exchange = fixture()
        self.bill = from_onec(self.raw, self.profile, self.items)

    def test_title(self):
        stamp = datetime(2026, 3, 5, 14, 33, 2)
        name, body = seller_xml(self.bill, self.exchange, created=stamp)
        self.assertIn(b'encoding="windows-1251"', body)
        xml = ET.fromstring(body)
        self.assertEqual(name, xml.attrib["ИдФайл"] + ".xml")
        self.assertEqual(xml.get("ВерсФорм"), "5.03")
        self.assertEqual(xml.find("Документ").get("ДатаИнфПр"), "05.03.2026")
        self.assertEqual(xml.find(".//СвСчФакт").get("НомерДок"), "1234")
        self.assertEqual(xml.find(".//СвСчФакт").get("ДатаДок"), "01.03.2026")
        row = xml.find(".//СведТов")
        self.assertEqual(row.get("НаимТов"), self.raw["Товары"][0]["Содержание"])
        self.assertEqual([row.get(k) for k in ("ОКЕИ_Тов", "КолТов", "ЦенаТов", "СтТовУчНал")],
                         ["796", "3.00", "100.00", "366.00"])
        self.assertEqual(xml.findtext(".//СумНалВсего/СумНал"), "66.00")
        self.assertNotEqual(name, seller_xml(self.bill, self.exchange, created=stamp)[0])

    def test_net_vat_rounding(self):
        self.raw.update(СуммаВключаетНДС=False, СуммаДокумента=26705)
        self.raw["Товары"][0].update(Количество=1, Цена=21889.34, Сумма=21889.34, СуммаНДС=4815.66)
        result = from_onec(self.raw, self.profile, self.items)
        xml = ET.fromstring(seller_xml(result, self.exchange)[1])
        self.assertEqual(xml.findtext(".//СумНалВсего/СумНал"), "4815.66")
        self.assertEqual(xml.find(".//ВсегоОпл").get("СтТовУчНалВсего"), "26705.00")

    def test_indivisible_net_blocks_pair(self):
        self.raw.update(СуммаДокумента=366.06)
        self.raw["Товары"][0].update(Цена=122.02, Сумма=366.06, СуммаНДС=66.01)
        bill = from_onec(self.raw, self.profile, self.items)
        with self.assertRaisesRegex(ValueError, "Цена без НДС"):
            document_pair(bill, self.exchange)
        with self.assertRaisesRegex(ValueError, "Цена и количество"):
            bad = deepcopy(self.bill)
            bad["lines"][0]["price"] += 1
            seller_xml(bad, self.exchange)

    def test_unnumbered_source_preserves_net_when_unit_price_needs_extra_digit(self):
        from render_trip_upd import unnumbered_title
        draft = dict(deepcopy(self.bill), unnumbered=True, number="", includesVat=False,
                     net=565574, gross=690000, taxes={"22": 124426})
        draft["lines"][0].update(net=565574, vat=124426, price=188525, quantity="3", sourceGross=690000)
        xml = ET.fromstring(unnumbered_title(draft, self.exchange)[1])
        row = xml.find(".//СведТов")
        self.assertEqual((row.get("ЦенаТов"), row.get("СтТовБезНДС"), row.get("СтТовУчНал")),
                         ("1885.247", "5655.74", "6900.00"))
        for document in (draft, dict(draft, unnumbered=False, number="1234")):
            drawn = []
            original_label = Form.label

            def label(form, x, y, value, *args, **kwargs):
                drawn.append(value)
                return original_label(form, x, y, value, *args, **kwargs)

            with BytesIO() as output, patch.object(Form, "label", label):
                render(document, output)
                self.assertTrue(output.getvalue().startswith(b"%PDF-"))
            self.assertIn("1 885,247", drawn)
        numbered_xml = ET.fromstring(seller_xml(dict(draft, unnumbered=False, number="1234"), self.exchange)[1])
        self.assertEqual(numbered_xml.find(".//СведТов").get("ЦенаТов"), "1885.247")
        draft["lines"][0]["sourceGross"] += 1
        with self.assertRaises(ValueError):
            unnumbered_title(draft, self.exchange)

    def test_wrong_tax_prevents_both_files(self):
        self.raw["Товары"][0]["СуммаНДС"] = 0
        with self.assertRaisesRegex(ValueError, "НДС"):
            from_onec(self.raw, self.profile, self.items)

    def test_reject(self):
        for fields in (dict(Posted=False), dict(DeletionMark=True), dict(Контрагент_Key="other"),
                       dict(СуммаДокумента=367), dict(Товары=[]), dict(ДоговорКонтрагента_Key="")):
            with self.assertRaises(ValueError):
                from_onec(dict(self.raw, **fields), self.profile, self.items)
        for fields in (dict(number=""), dict(unnumbered=True), dict(training=True), dict(net=0)):
            with self.assertRaises(ValueError):
                seller_xml(dict(self.bill, **fields), self.exchange)
        with self.assertRaises(ValueError):
            seller_xml(self.bill, dict(self.exchange, buyer=["other", "party"]))
        invalid = deepcopy(self.bill)
        invalid["lines"][0]["unit"] = "час"
        with self.assertRaises(ValueError):
            seller_xml(invalid, self.exchange)

    def test_linked_draft(self):
        regular, bold = sys.argv[1:3]
        pdfmetrics.registerFont(TTFont(REGULAR, regular))
        pdfmetrics.registerFont(TTFont(BOLD, bold))

        def organization(side, box):
            inn, kpp = self.exchange[side]
            return dict(Inn=inn, Kpp=kpp, IsTest=False, IsActive=True, Boxes=[{"BoxId": box}],
                        FnsParticipantId=self.exchange["sender" if side == "seller" else "recipient"])

        seller, buyer = organization("seller", "ours"), organization("buyer", "theirs")
        route = dict(self.profile["refs"], active=True, default=True, sender=self.exchange["sender"],
                     recipient=self.exchange["recipient"], inn=buyer["Inn"], kpp=buyer["Kpp"])
        current = dict(CurrentStatus="IsMyCounteragent", Organization=buyer)
        inputs = [self.bill, self.exchange, seller, [current], "ours"]
        draft = pair_draft(*inputs, onec_defaults=[route])
        self.assertIs(draft["IsDraft"], True)
        self.assertIs(draft["StrictDraftValidation"], True)
        upd, bill = draft["DocumentAttachments"]
        self.assertNotEqual(upd["CustomDocumentId"], bill["CustomDocumentId"])
        self.assertEqual(bill["InitialDocumentIds"], [{"MessageId": "", "EntityId": upd["CustomDocumentId"]}])
        self.assertNotIn("Metadata", upd)
        self.assertEqual(set(upd["SignedContent"]), {"Content"})
        self.assertEqual(set(bill["SignedContent"]), {"Content"})
        self.assertTrue(b64decode(bill["SignedContent"]["Content"]).startswith(b"%PDF-"))
        root = ET.fromstring(b64decode(upd["SignedContent"]["Content"]))
        fields = {m["Key"]: m["Value"] for m in bill["Metadata"]}
        self.assertEqual(fields["DocumentNumber"], root.find(".//СвСчФакт").get("НомерДок"))
        self.assertEqual(fields["DocumentDate"], root.find(".//СвСчФакт").get("ДатаДок"))
        self.assertEqual(fields["TotalSum"], "366")
        self.assertEqual(fields["TotalVat"], "66")
        self.assertEqual(draft["ToBoxId"], "theirs")
        other = dict(current, Organization=dict(buyer, FnsParticipantId="2BEother", Boxes=[{"BoxId": "old"}]))
        roaming = dict(current, Organization=dict(buyer, Kpp="111111111"))
        old = dict(self.exchange, recipient="2BEother")
        other_scope = dict(route, ДоговорКонтрагента_Key="another", recipient="2BEother")
        for orgs in ([other, roaming], [roaming, other]):
            routed = pair_draft(self.bill, old, seller, orgs, "ours", onec_defaults=[other_scope, route])
            self.assertEqual(routed["ToBoxId"], "theirs")
            xml = ET.fromstring(b64decode(routed["DocumentAttachments"][0]["SignedContent"]["Content"]))
            self.assertIn("_2BEbuyer_2BMseller_", xml.get("ИдФайл"))
            self.assertEqual(xml.find(".//СвПокуп/ИдСв/СвЮЛУч").get("КПП"), buyer["Kpp"])
            self.assertEqual(old["recipient"], "2BEother")
        for field in (dict(Inn="another"), dict(IsActive=False), dict(IsTest=True),
                      dict(FnsParticipantId="another"), dict(Boxes=[]), dict(Boxes=[{"BoxId": "a"}, {"BoxId": "b"}])):
            with self.assertRaises(ValueError):
                org = dict(current, Organization=dict(buyer, **field))
                pair_draft(*inputs[:3], [org], "ours", onec_defaults=[route])
        for choices in ([], [route, route], [other_scope], [dict(route, active=False)], [dict(route, default=False)],
                        [dict(route, kpp="another")], [dict(route, sender="other")], [dict(route, boxId="old")],
                        [dict(route, Организация_Key="wrong")], [dict(route, Контрагент_Key="wrong")]):
            with self.assertRaises(ValueError):
                pair_draft(*inputs, onec_defaults=choices)
        for candidates in ([], [current, current], [dict(current, CurrentStatus="Inviting")]):
            with self.assertRaises(ValueError):
                pair_draft(*inputs[:3], candidates, "ours", onec_defaults=[route])
        with self.assertRaises(ValueError):
            pair_draft(*inputs)
        for number in ("", " ", "123/abc", "1\n2", "123 "):
            with self.assertRaises(ValueError):
                pair_draft(dict(self.bill, number=number), *inputs[1:], onec_defaults=[route])

    def test_print(self):
        regular, bold = sys.argv[1:3]
        pdfmetrics.registerFont(TTFont(REGULAR, regular))
        pdfmetrics.registerFont(TTFont(BOLD, bold))
        pdf, _, xml = document_pair(self.bill, self.exchange)
        self.assertTrue(pdf.startswith(b"%PDF-") and pdf.rstrip().endswith(b"%%EOF"))
        self.assertEqual(len(ET.fromstring(xml).findall(".//СведТов")), 1)
        draft = dict(self.bill, unnumbered=True, number="")
        proc = subprocess.run([sys.executable, "-B", str(TOOLS / "render_trip_invoice.py"), regular, bold],
                              input=json.dumps(draft).encode(), capture_output=True, check=True)
        self.assertTrue(proc.stdout.startswith(b"%PDF-"))
        self.assertNotIn(b"<?xml", proc.stdout)

        upd, bill = unnumbered_attachments(draft, self.exchange, proc.stdout)
        self.assertEqual(b64decode(bill["SignedContent"]["Content"]), proc.stdout)
        fields = {m["Key"]: m["Value"] for m in bill["Metadata"]}
        self.assertEqual(fields["DocumentNumber"], "б/н")
        self.assertEqual(fields["FileName"], "Счёт.pdf")
        self.assertEqual(fields["Grounds"], "Договор №TEST/1 от 02.01.2026")
        title = ET.fromstring(b64decode(upd["SignedContent"]["Content"]))
        self.assertEqual(title.find(".//СвСчФакт").get("НомерДок"), fields["DocumentNumber"])
        self.assertEqual(title.find(".//ОснПер").attrib, dict(
            РеквНаимДок="Договор", РеквНомерДок="TEST/1", РеквДатаДок="02.01.2026"))


if __name__ == "__main__":
    if len(sys.argv) != 3:
        raise SystemExit("Pass paths to Arial Regular and Bold")
    unittest.main(argv=sys.argv[:1])
