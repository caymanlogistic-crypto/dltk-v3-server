"""Build the unsigned Diadoc draft body locally. No credentials or HTTP transport."""
from base64 import b64encode
from datetime import date
from decimal import Decimal
from uuid import uuid4
import re

from trip_billing_export import document_pair
from render_trip_upd import UNNUMBERED_LABEL, unnumbered_title


def select_box(org, party, participant, box):
    # An INN may have multiple EDI operators. Never select the first matching organization.
    if (org["IsTest"] is not False or org["IsActive"] is not True
            or org["Inn"] != party["inn"] or not org["FnsParticipantId"]
            or org["FnsParticipantId"].casefold() != participant.casefold()
            or not box or sum(b["BoxId"] == box for b in org["Boxes"]) != 1):
        raise ValueError("Сверьте организацию, идентификатор ЭДО и ящик Диадока")
    return box


def attachment(kind, function, version, workflow, content):
    return {"TypeNamedId": kind, "Function": function, "Version": version, "WorkflowId": workflow,
            "CustomDocumentId": str(uuid4()), "SignedContent": {"Content": b64encode(content).decode("ascii")}}


def default_recipient(invoice, sender_id, onec_defaults, counterparties):
    """Match the current 1C routing snapshot against active Diadoc counterparties.

    The caller supplies only trusted settings for outgoing invoices and seller titles.
    No delivery history, form input or INN-only fallback is used.
    """
    refs = invoice.get("onecRefs") or {}
    required = ("Организация_Key", "Контрагент_Key", "ДоговорКонтрагента_Key")
    if not all(refs.get(field) for field in required):
        raise ValueError("Сверьте организацию, контрагента и договор в 1С")
    choices = [item for item in onec_defaults or ()
               if item.get("active") is True and item.get("default") is True
               and all(item.get(field) == refs[field] for field in required)
               and (item.get("sender") or "").casefold() == sender_id.casefold()]
    if len(choices) != 1:
        raise ValueError("В 1С нужен один действующий ящик ЭДО по умолчанию для договора")
    route = choices[0]
    participant = route.get("recipient")
    if not isinstance(participant, str) or not re.fullmatch(r"[a-zA-Z0-9-]{4,100}", participant):
        raise ValueError("Проверьте идентификатор получателя в настройке 1С")
    buyer = invoice["buyer"]
    if route.get("inn") != buyer["inn"] or not buyer["kpp"] or route.get("kpp") != buyer["kpp"]:
        raise ValueError("Сверьте ИНН и КПП покупателя в 1С")
    candidates = []
    for entry in counterparties or []:
        org = entry.get("Organization") or {}
        if (entry.get("CurrentStatus") != "IsMyCounteragent"
                or org.get("IsActive") is not True or org.get("IsTest") is not False
                or org.get("Inn") != buyer["inn"]
                or (org.get("FnsParticipantId") or "").casefold() != participant.casefold()):
            continue
        for box in org.get("Boxes") or []:
            if box.get("BoxId") and ("boxId" not in route or box["BoxId"] == route["boxId"]):
                candidates.append(box["BoxId"])
    if len(candidates) != 1:
        raise ValueError("Для адресата из 1С нужен один подтверждённый ящик Диадока")
    # The operator's registered KPP can differ from the KPP on the signed contract.
    # Only the trusted, scoped 1C route chooses the box. Never rewrite buyer details.
    return candidates[0], participant


def pair_draft(invoice, exchange, sender_org, counterparties, sender_box, *, onec_defaults=()):
    """Build a strict draft only for a numbered invoice with verified exchange routing."""
    invoice_number(invoice)
    sender = select_box(sender_org, invoice["seller"], exchange["sender"], sender_box)
    recipient, participant = default_recipient(invoice, exchange["sender"], onec_defaults, counterparties)
    if sender == recipient or sender_org["Inn"] == invoice["buyer"]["inn"]:
        raise ValueError("Сверьте ящики отправителя и покупателя")
    if sender_org.get("Kpp") != invoice["seller"]["kpp"]:
        raise ValueError("Сверьте КПП отправителя")
    attachments = pair_attachments(invoice, dict(exchange, recipient=participant))
    return {"IsDraft": True, "StrictDraftValidation": True, "FromBoxId": sender, "ToBoxId": recipient,
            "DocumentAttachments": attachments}


def invoice_number(invoice):
    number = str(invoice.get("number") or "").strip()
    if (number != invoice.get("number") or not re.fullmatch(r"[0-9A-Za-zА-Яа-яЁё._-]{1,60}", number)
            or not any(c.isalnum() for c in number)):
        raise ValueError("Для связанного черновика требуется номер счёта")
    return number


def pair_attachments(invoice, exchange):
    """Build the two linked files without specifying a delivery route."""
    number = invoice_number(invoice)
    pdf, _, xml = document_pair(invoice, exchange)
    return _linked_files(invoice, number, pdf, xml)


def unnumbered_attachments(invoice, exchange, pdf):
    """Local only. The PDF has no serial, and the XML contains no allocated number."""
    _, xml = unnumbered_title(invoice, exchange)
    return _linked_files(invoice, None, pdf, xml)


def _linked_files(invoice, number, pdf, xml):
    if not pdf.startswith(b"%PDF-") or len(pdf) > 8000000:
        raise ValueError("Проверьте размер и формат счёта")
    day = date.fromisoformat(invoice["date"]).strftime("%d.%m.%Y")
    upd = attachment("UniversalTransferDocument", "СЧФДОП", "utd970_05_03_01", 18, xml)
    bill = attachment("ProformaInvoice", "default", "v1", 6, pdf)
    bill["InitialDocumentIds"] = [{"MessageId": "", "EntityId": upd["CustomDocumentId"]}]
    # The formal title carries its own metadata. The PDF needs explicit document fields.
    fields = {
        "FileName": f"Счет №{number} от {day}.pdf", "DocumentNumber": number, "DocumentDate": day,
        "TotalSum": str(Decimal(invoice["gross"]) / 100),
        "TotalVat": str(Decimal(sum(invoice["taxes"].values())) / 100), "CurrencyCode": "643",
        "Grounds": f"Договор №{invoice['contractNumber']} от {invoice['contractDate']}",
    }
    if number is None:
        fields["DocumentNumber"] = UNNUMBERED_LABEL
        fields["FileName"] = "Счёт.pdf"
    bill["Metadata"] = [{"Key": key, "Value": value} for key, value in fields.items()]
    return [upd, bill]
