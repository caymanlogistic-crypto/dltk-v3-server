"""Read an authorized local shipment spreadsheet and optionally emit its cells as JSON Lines."""

import argparse
import csv
from contextlib import contextmanager, nullcontext
from datetime import date, datetime, time, timedelta
import json
from pathlib import Path
import sys
from xml.etree.ElementTree import ParseError
from zipfile import BadZipFile


def column_name(number):
    letters = ""
    while number:
        number, remainder = divmod(number - 1, 26)
        letters = chr(ord("A") + remainder) + letters
    return letters


@contextmanager
def open_sheets(source, sheet_name, encoding, delimiter):
    if source.suffix.lower() == ".csv":
        if sheet_name is not None:
            raise ValueError("CSV contains one sheet. Omit --sheet.")
        with source.open(encoding=encoding, newline="") as stream:
            if delimiter is None:
                sample = stream.read(16384)
                stream.seek(0)
                try:
                    delimiter = csv.Sniffer().sniff(sample, delimiters=",;\t").delimiter
                except csv.Error:
                    delimiter = ","
            yield [(source.stem, csv.reader(stream, delimiter=delimiter, strict=True))]
        return

    if source.suffix.lower() != ".xlsx":
        raise ValueError("Choose a local .xlsx or .csv file.")

    try:
        from openpyxl import load_workbook
    except ImportError as error:
        raise ValueError("To read .xlsx, install openpyxl in your Python environment.") from error

    workbook = load_workbook(source, read_only=True, data_only=True, keep_links=False)
    try:
        sheets = workbook.worksheets
        if sheet_name is not None:
            sheets = [sheet for sheet in sheets if sheet.title == sheet_name]
            if not sheets:
                raise ValueError("Sheet not found. Run without --sheet to list available sheets.")
        for sheet in sheets:
            sheet.reset_dimensions()
        yield [(sheet.title, sheet.iter_rows(values_only=True)) for sheet in sheets]
    finally:
        workbook.close()


@contextmanager
def open_output(destination):
    stream = destination.open("x", encoding="utf-8", newline="\n")
    try:
        with stream:
            yield stream
    except BaseException:
        destination.unlink(missing_ok=True)
        raise


def json_value(value):
    if isinstance(value, (datetime, date, time)):
        return value.isoformat()
    if isinstance(value, timedelta):
        return value.total_seconds()
    return value


def read_cells(sheets, output):
    summary = []
    for name, rows in sheets:
        row_count = 0
        cell_count = 0
        for row_number, row in enumerate(rows, start=1):
            filled = 0
            for column, value in enumerate(row, start=1):
                if value is None or value == "":
                    continue
                filled += 1
                if output is not None:
                    cell = {"sheet": name, "cell": f"{column_name(column)}{row_number}",
                            "value": json_value(value)}
                    output.write(json.dumps(cell, ensure_ascii=False) + "\n")
            row_count += int(filled > 0)
            cell_count += filled
        summary.append({"sheet": name, "nonempty_rows": row_count, "nonempty_cells": cell_count})
    return summary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("source", type=Path, help="Local .xlsx or .csv supplied by the file owner")
    parser.add_argument("--sheet", help="Read only this Excel sheet")
    parser.add_argument("--encoding", default="utf-8-sig", help="CSV encoding (default: utf-8-sig)")
    parser.add_argument("--delimiter", choices=(",", ";", "\t"), help="Override the CSV delimiter")
    parser.add_argument("--output", type=Path, help="New .jsonl file for cell values. Default: summary only")
    args = parser.parse_args()
    output_context = open_output(args.output) if args.output is not None else nullcontext()
    try:
        with open_sheets(args.source, args.sheet, args.encoding, args.delimiter) as sheets, output_context as output:
            result = read_cells(sheets, output)
    except (OSError, ValueError, LookupError, BadZipFile, ParseError, csv.Error) as error:
        parser.exit(2, f"{error}\n")
    print(json.dumps(result, indent=2, ensure_ascii=False))


if __name__ == "__main__":
    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(encoding="utf-8")
    main()
