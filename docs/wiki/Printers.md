# Printers

Press Print in Whity, in a browser or on a phone, and the paper comes out on a printer in the shop or the office (WHIT-2155). A small program, Whity Runner, does the printing on the computer the printer is connected to. How it is built is in whity-desktop, ADR 0011.

Related: [AUDIT_TRAIL](AUDIT_TRAIL.md)

## Set it up

Settings › Printers. It needs `printers:manage`, which roles that hold `settings:write` (Owner and Admin) get.

1. Turn on **Print from Whity**. It is off in every workspace until someone does.
2. **Add a computer.** Whity shows a line to run on that computer, and a code to type there. The code works once, for 10 minutes.
3. The computer appears on the page with a six-digit number. Check that the computer shows the same number, then let it print. A computer nobody lets in is forgotten after an hour.
4. **Set up each printer:** its name, what it prints, and the roles that may use it. A printer is off until it has a name and a role.
5. **Print a test page.**

## Print a document

**Print** on a document lists the printers you may use and how many copies you want. It stays open to say how it went. **Use another printer…** opens your browser's own print window, and that is what Print does straight away for someone with no printer here.

- An office printer prints any document. A receipt printer prints 80 mm receipts and refuses anything wider.
- The computer gets pictures of the pages, never the PDF: a PDF can come from outside, and nothing on a shop's computer should have to open it.
- It prints the PDF as it is stored. Nothing is made again.

## Print labels

A label printer needs to know its labels: width and height in millimetres, what is between two of them (a gap, a black mark, or nothing), how fine it prints, how dark and how fast. An admin sets that where the printer is set up. **Print a test label** then prints one with a line in English and one in Arabic, a barcode and a QR code.

The test label has numbered lines on each side: 0 is at the edge, 1 is a millimetre in, and so on. If the print isn't in the middle, type the lowest number whose line you can see on each side, and Whity fills in how far to move it. You can also type the move yourself; it applies to every label. A label can be wider than the printer prints: an 80 mm label under a 76 mm printer keeps 2 mm white on each side. There the lines can't show a roll that sits a little off, because nothing is cut: measure the white on both sides and move by half the difference. Labels under 30 × 18 mm have no room for the lines.

A program prints labels with `POST /api/v1/printing/labels`. It describes them and never sends a printer's own commands:

```json
{
  "printer_id": 4, "copies": 2, "key": "a new one for each print",
  "label": {
    "width": 50, "height": 30,
    "labels": [[
      { "type": "text", "x": 2, "y": 2, "width": 46, "height": 6, "value": "Bread", "align": "start" },
      { "type": "barcode", "code": "ean13", "value": "4006381333931", "x": 2, "y": 10, "width": 30, "height": 14 },
      { "type": "qr", "value": "https://example.com", "x": 34, "y": 10, "width": 14 }
    ]]
  }
}
```

- Lengths are in millimetres from the top left. A part that goes over the edge is refused.
- Parts: `text` (one line, made smaller to fit), `barcode` (`code128` or `ean13`), `qr`, `picture` (a PNG in base64), `fill` (a black bar) and `box`.
- `start` is the left for English and the right for Arabic.
- Leave about 2 mm of white around a QR code. A barcode keeps its own white inside its place, and one that is too long for its place is refused.
- The size must be the one the printer is set up for. Nothing is scaled.
- A part that stands where the printer can't print is refused too, so nothing is cut off quietly. `GET /api/v1/printing/printers` gives `print_width_mm` and the move.
- The most copies counts every label that comes out: 20 different labels, 3 of each, are 60.

## Who may print

A person prints on a printer when all of these are true, and Whity checks them again when the computer asks for the job:

- printing is on in the workspace;
- the person's role holds `printers:print`;
- the printer is on, and one of the person's roles is chosen for it.

A document also needs `documents:read`, and must be one the person can open.

## What happens to a print

| It says | It means |
| --- | --- |
| Waiting for the computer | The computer has not taken it yet. A print nobody takes in time is not printed later. |
| Sending to the printer | The computer took it. |
| Sent to the printer | The printer took it. Most printers don't say whether paper came out, so Whity doesn't either. |
| Not printed | It never reached the printer. The page says why. |
| May have printed | The computer stopped while it was sending. Look at the printer. Whity never sends it again by itself, because it could come out twice. |

A document is deleted from Whity as soon as its print ends. Removing a computer, turning a printer off or turning printing off works at once: what waits is cancelled, what the computer already took becomes "May have printed", and their documents are deleted.

Every print, and every change to a computer or a printer, is in the audit log with who did it. A printed document is there by its number, never by its title or content.

## For a program that prints

`GET /api/v1/printing/printers` lists the printers the signed-in person may use, and `POST /api/v1/documents/{id}/print` prints a finished document on one. The same `key` with the same document or label, printer and copies answers with the print it already made; with anything else it is refused (`key_reused`). The paths under `/api/v1/runner/` are for Whity Runner only: each computer has a credential of its own, which only it holds and which works nowhere else.

## For a plugin that prints

A plugin prints receipts and labels with `$ctx->printing()` (SDK 1.291, "Print a receipt or a label" in [Plugin-Development](Plugin-Development.md)). It says what a print is for and what is on it, never which computer. For each printer an admin chooses the plugins that may use it, under **Plugins that may use it**; none may at first. The list shows the plugins that are on here and said that they print.

It prints with the rights of the person who pressed Print, and all the checks above hold for that person too. In its own work, such as a job at night, a plugin prints as its own role, which must hold `printers:print` and be chosen for the printer. The same print never comes out twice when two people press at the same moment. When a plugin is removed for good, so are its printers.

## Limits

| What | How many |
| --- | --- |
| Computers in a workspace | 50 |
| Prints waiting for one printer | 50 |
| One document | 50 pages, 10 MB of pictures |
| Labels in one print | 100 different ones, 40 parts each, 1 MB of pictures |
| Copies in one go | 5 documents, 10 receipts, 100 labels; receipts and labels can be raised to 1,000 |
| Wrong codes in 10 minutes | 10 from one address, 20 for one workspace |
