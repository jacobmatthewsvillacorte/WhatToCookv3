/**
 * A tiny PDF maker for checklists (shopping lists). No library: a PDF file is really a text file with a strict layout.
 *
 *   %PDF-1.4            <- 1. a first line that says "I am a PDF"
 *   1 0 obj ... endobj  <- 2. numbered "objects": the catalog, the fonts, and for each page a page + its drawing commands
 *   xref                <- 3. a table saying at which byte each object starts (so a reader can jump straight to page 3)
 *   trailer ... %%EOF   <- 4. where to start reading, and the end marker
 *
 * Each page's "drawing commands" are short instructions such as "write this text at x, y" and "draw a square here".
 * We use the two fonts every PDF reader already has (Helvetica and Helvetica-Bold), so nothing has to be embedded.
 * Text is limited to Latin letters (Filipino and Spanish accents work); other symbols become "?".
 */

export interface PdfLine {
  /** True for a plain list (no checkbox), for example Meal history. */
  plain?: boolean;
  /** The main text, for example "2 kg pork". */
  text: string;
  /** Smaller grey text under it, for example "Low: need 300 g more". */
  note?: string;
  /** A ticked box instead of an empty one. */
  checked?: boolean;
}

export interface PdfSection { heading?: string; lines: PdfLine[]; }

export interface PdfDocument {
  title: string;
  subtitle?: string;
  sections: PdfSection[];
  /** Shown in the page footer, before "Page 1 of 2". */
  footer?: string;
  /** The date written into the file's info. Passed in so tests are repeatable. */
  created?: Date;
}

// ---- page layout, in PDF "points" (1/72 inch). The origin (0, 0) is the BOTTOM-left corner of the page. ----
const PAGE_WIDTH = 595;            // A4
const PAGE_HEIGHT = 842;
const MARGIN = 50;
const TOP = PAGE_HEIGHT - MARGIN;  // where writing starts (the top margin)
const BOTTOM = 70;                 // stop writing here and start a new page (room for the footer)
const BOX = 11;                    // the checkbox is an 11 x 11 square
const TEXT_X = MARGIN + BOX + 10;  // text starts to the right of the box
const TEXT_WIDTH = PAGE_WIDTH - MARGIN - TEXT_X;
const CHAR_WIDTH = 0.55;           // a safe guess: an average Helvetica letter is a bit under 0.55 x the font size wide

/** Turns a piece of text into the single-byte form PDF wants (each character becomes one byte), and escapes ( ) and \. */
export function pdfText(value: string): string {
  const special: Record<number, number> = { 0x2018: 0x91, 0x2019: 0x92, 0x201c: 0x93, 0x201d: 0x94, 0x2013: 0x96, 0x2014: 0x97, 0x2022: 0x95, 0x2026: 0x85, 0x20ac: 0x80 };
  let out = '';
  for (const char of value.replace(/\s+/g, ' ')) {
    const code = char.codePointAt(0)!;
    const byte = (code >= 0x20 && code <= 0x7e) || (code >= 0xa0 && code <= 0xff) ? code : special[code] ?? 0x3f; // 0x3f is "?"
    const symbol = String.fromCharCode(byte);
    out += symbol === '(' || symbol === ')' || symbol === '\\' ? '\\' + symbol : symbol;
  }
  return out;
}

/** Breaks text into lines that fit the width, at spaces where possible. */
export function wrapText(text: string, size: number, width: number): string[] {
  const maxChars = Math.max(8, Math.floor(width / (size * CHAR_WIDTH)));
  const words = text.replace(/\s+/g, ' ').trim().split(' ');
  const lines: string[] = [];
  let current = '';
  for (let word of words) {
    while (word.length > maxChars) {               // a single very long word: cut it
      if (current) { lines.push(current); current = ''; }
      lines.push(word.slice(0, maxChars));
      word = word.slice(maxChars);
    }
    if (!current) current = word;
    else if ((current + ' ' + word).length <= maxChars) current += ' ' + word;
    else { lines.push(current); current = word; }
  }
  if (current) lines.push(current);
  return lines.length ? lines : [''];
}

/** One thing to draw (the title, a heading, or one checklist line) with the height it needs. */
interface Item { kind: 'title' | 'subtitle' | 'heading' | 'line'; rows: string[]; note: string[]; checked: boolean; plain?: boolean; height: number; }

/** Keeps the first `max` rows and ends the last one with "..." when something was cut. */
function clip(rows: string[], max: number): string[] {
  return rows.length <= max ? rows : [...rows.slice(0, max - 1), rows[max - 1].replace(/.{0,3}$/, '') + '...'];
}

/** Step 1: decide which things go on which page (nothing is drawn yet). */
function paginate(doc: PdfDocument): Item[][] {
  const items: Item[] = [];
  const titleRows = wrapText(doc.title, 20, PAGE_WIDTH - 2 * MARGIN);
  items.push({ kind: 'title', rows: titleRows, note: [], checked: false, height: titleRows.length * 26 + 12 });
  if (doc.subtitle) {
    const rows = wrapText(doc.subtitle, 10, PAGE_WIDTH - 2 * MARGIN);
    items.push({ kind: 'subtitle', rows, note: [], checked: false, height: rows.length * 14 + 14 });
  }
  for (const section of doc.sections) {
    if (section.heading) items.push({ kind: 'heading', rows: [section.heading], note: [], checked: false, height: 32 });
    for (const line of section.lines) {
      // A single entry can never be taller than a page: very long text is cut with "...".
      const rows = clip(wrapText(line.text, 12, TEXT_WIDTH), 20);
      const note = line.note ? clip(wrapText(line.note, 10, TEXT_WIDTH), 20) : [];
      items.push({ kind: 'line', rows, note, checked: !!line.checked, plain: line.plain, height: rows.length * 16 + note.length * 13 + 10 });
    }
  }
  const pages: Item[][] = [[]];
  let used = 0;
  for (let index = 0; index < items.length; index++) {
    const item = items[index];
    // A heading must have at least its first line below it on the same page ("keep with next").
    const needed = item.height + (item.kind === 'heading' && items[index + 1] ? items[index + 1].height : 0);
    if (used + needed > TOP - BOTTOM && pages[pages.length - 1].length) { pages.push([]); used = 0; }
    pages[pages.length - 1].push(item);
    used += item.height;
  }
  return pages;
}

/** Step 2: write the drawing commands for one page. Each item is drawn down from its own top edge. */
function drawPage(items: Item[], number: number, total: number, footer?: string): string {
  const out: string[] = [];
  const text = (font: 'F1' | 'F2', size: number, x: number, baseline: number, value: string, grey = 0) => {
    // BT ... ET = "begin text / end text";  Tf = pick font and size;  g = text colour (0 black, 1 white);  Td = move;  Tj = show
    out.push(`BT /${font} ${size} Tf ${grey} g ${x} ${baseline} Td (${pdfText(value)}) Tj ET`);
  };
  let top = TOP;
  for (const item of items) {
    if (item.kind === 'title') {
      item.rows.forEach((row, r) => text('F2', 20, MARGIN, top - 20 - r * 26, row));
      const ruleY = top - item.rows.length * 26 - 4;
      out.push(`0.8 G 0.6 w ${MARGIN} ${ruleY} m ${PAGE_WIDTH - MARGIN} ${ruleY} l S`);    // a thin grey line under the title (m = move, l = line, S = draw it)
    } else if (item.kind === 'subtitle') {
      item.rows.forEach((row, r) => text('F1', 10, MARGIN, top - 12 - r * 14, row, 0.4));
    } else if (item.kind === 'heading') {
      text('F2', 13, MARGIN, top - 22, item.rows[0]);
    } else {
      const firstBaseline = top - 14;
      const boxBottom = firstBaseline - 2;
      if (!item.plain) out.push(`0 G 0.8 w ${MARGIN} ${boxBottom} ${BOX} ${BOX} re S`);     // re = rectangle: the empty checkbox
      if (item.checked && !item.plain) out.push(`1.2 w ${MARGIN + 2.5} ${boxBottom + 5} m ${MARGIN + 4.8} ${boxBottom + 2.5} l ${MARGIN + 8.8} ${boxBottom + 8.5} l S`); // the tick
      item.rows.forEach((row, r) => text('F1', 12, TEXT_X, firstBaseline - r * 16, row, item.checked ? 0.45 : 0));
      const noteTop = firstBaseline - (item.rows.length - 1) * 16 - 14;
      item.note.forEach((row, r) => text('F1', 10, TEXT_X, noteTop - r * 13, row, 0.4));
    }
    top -= item.height;
  }
  // footer: small grey text at the bottom of every page
  text('F1', 9, MARGIN, 40, `${footer ? footer + '  |  ' : ''}Page ${number} of ${total}`, 0.45);
  return out.join('\n');
}

/** Builds the whole file and returns its bytes. */
export function buildPdf(doc: PdfDocument): Uint8Array {
  const pages = paginate(doc);
  const objects: string[] = [];                                   // objects[0] is "object 1", objects[1] is "object 2", ...
  const font = (name: string) => `<< /Type /Font /Subtype /Type1 /BaseFont /${name} /Encoding /WinAnsiEncoding >>`;
  const created = doc.created ?? new Date();
  const two = (n: number) => String(n).padStart(2, '0');
  const stamp = `D:${created.getFullYear()}${two(created.getMonth() + 1)}${two(created.getDate())}${two(created.getHours())}${two(created.getMinutes())}${two(created.getSeconds())}`;

  objects.push('<< /Type /Catalog /Pages 2 0 R >>');                                                   // 1: the catalog (where a reader starts)
  const kids = pages.map((_, i) => `${6 + i * 2} 0 R`).join(' ');
  objects.push(`<< /Type /Pages /Kids [${kids}] /Count ${pages.length} >>`);                           // 2: the list of pages
  objects.push(font('Helvetica'));                                                                     // 3: normal font
  objects.push(font('Helvetica-Bold'));                                                                // 4: bold font
  objects.push(`<< /Title (${pdfText(doc.title)}) /Creator (WhatToCook) /Producer (WhatToCook) /CreationDate (${stamp}) >>`); // 5: info
  pages.forEach((items, i) => {                                                                        // then, for each page: a page + its drawing
    const content = drawPage(items, i + 1, pages.length, doc.footer);
    objects.push(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${PAGE_WIDTH} ${PAGE_HEIGHT}] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ${7 + i * 2} 0 R >>`);
    objects.push(`<< /Length ${content.length} >>\nstream\n${content}\nendstream`);
  });

  // Put everything in one long string, remembering which byte each object starts at.
  let file = '%PDF-1.4\n%âãÏÓ\n';                                                   // the odd bytes on line 2 tell tools "this is a binary file"
  const offsets: number[] = [];
  objects.forEach((body, index) => {
    offsets.push(file.length);
    file += `${index + 1} 0 obj\n${body}\nendobj\n`;
  });
  const xrefAt = file.length;
  file += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
  for (const offset of offsets) file += `${String(offset).padStart(10, '0')} 00000 n \n`;
  file += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R /Info 5 0 R >>\nstartxref\n${xrefAt}\n%%EOF\n`;

  const bytes = new Uint8Array(file.length);                                                           // every character is exactly one byte
  for (let i = 0; i < file.length; i++) bytes[i] = file.charCodeAt(i) & 0xff;
  return bytes;
}
