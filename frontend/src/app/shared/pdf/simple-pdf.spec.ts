import { buildPdf, pdfText, wrapText } from './simple-pdf';

/** Reads the bytes back as text, one character per byte (exactly how the file was written). */
const asText = (bytes: Uint8Array) => Array.from(bytes, byte => String.fromCharCode(byte)).join('');
const allMatches = (pattern: RegExp, text: string): RegExpExecArray[] => {
  const found: RegExpExecArray[] = [];
  const regex = new RegExp(pattern.source, 'g');
  for (let match = regex.exec(text); match; match = regex.exec(text)) found.push(match);
  return found;
};
const sample = (lines = 3, extra: Partial<Parameters<typeof buildPdf>[0]> = {}) => buildPdf({
  title: 'Shopping list',
  subtitle: 'Made today',
  sections: [{ heading: 'To buy', lines: Array.from({ length: lines }, (_, i) => ({ text: `${i + 1} kg rice ${i}`, note: i % 2 ? 'Low: need 1 kg more' : undefined, checked: i === 1 })) }],
  footer: 'WhatToCook',
  created: new Date(2026, 11, 1, 10, 30, 0),
  ...extra,
});

describe('buildPdf', () => {
  it('is a PDF: the right first line, the end marker, and the info we gave it', () => {
    const file = asText(sample());

    expect(file.startsWith('%PDF-1.4\n')).toBeTrue();
    expect(file.replace(/\s+$/, '').endsWith('%%EOF')).toBeTrue();
    expect(file).toContain('/Title (Shopping list)');
    expect(file).toContain('/CreationDate (D:20261201103000)');
    expect(file).toContain('/BaseFont /Helvetica ');
    expect(file).toContain('/BaseFont /Helvetica-Bold ');
  });

  it('has a correct cross-reference table: every object starts at the byte the table says', () => {
    const file = asText(sample(60));                                  // several pages
    const startxref = Number(/startxref\n(\d+)\n%%EOF/.exec(file)![1]);
    expect(file.slice(startxref, startxref + 4)).toBe('xref');

    const entries = allMatches(/(\d{10}) (\d{5}) ([nf]) \n/, file.slice(startxref));
    expect(entries.length).toBeGreaterThan(8);
    expect(entries[0][3]).toBe('f');                                  // object 0 is the "free" placeholder
    entries.slice(1).forEach((entry, index) => {
      expect(file.slice(Number(entry[1]), Number(entry[1]) + `${index + 1} 0 obj`.length)).toBe(`${index + 1} 0 obj`);
    });
    expect(/\/Size (\d+)/.exec(file)![1]).toBe(String(entries.length));
  });

  it('writes the right length for every page drawing (a wrong length makes readers complain)', () => {
    const file = asText(sample(60));
    const streams = allMatches(/<< \/Length (\d+) >>\nstream\n([\s\S]*?)\nendstream/, file);

    expect(streams.length).toBeGreaterThan(1);
    for (const stream of streams) expect(stream[2].length).toBe(Number(stream[1]));
  });

  it('starts a new page when one is full and numbers them', () => {
    const file = asText(sample(60));
    const pages = (file.match(/\/Type \/Page /g) || []).length;

    expect(pages).toBeGreaterThanOrEqual(2);
    expect(file).toContain(`/Count ${pages}`);
    expect(file).toContain(`Page 1 of ${pages}`);
    expect(file).toContain(`Page ${pages} of ${pages}`);
    expect(asText(sample(3))).toContain('Page 1 of 1');
  });

  it('draws one box per line, with a tick only on the checked ones', () => {
    const file = asText(sample(4));

    expect((file.match(/ re S/g) || []).length).toBe(4);              // 4 checkboxes
    expect((file.match(/1\.2 w /g) || []).length).toBe(1);            // one tick (line 2 is checked)
  });

  it('keeps every piece of text inside the page', () => {
    const file = asText(sample(60, { title: 'A very long title '.repeat(8) }));

    for (const match of allMatches(/ (\d+(?:\.\d+)?) (\d+(?:\.\d+)?) Td /, file)) {
      expect(Number(match[1])).toBeGreaterThanOrEqual(50);
      expect(Number(match[2])).toBeGreaterThanOrEqual(40);
      expect(Number(match[2])).toBeLessThan(842);
    }
  });

  it('shows no more than the page width in a row, even for one huge word', () => {
    const rows = wrapText('x'.repeat(300), 12, 475);

    expect(rows.length).toBeGreaterThan(1);
    for (const row of rows) expect(row.length * 12 * 0.55).toBeLessThanOrEqual(475);
    expect(rows.join('')).toBe('x'.repeat(300));                      // nothing lost
  });

  it('wraps ordinary text at spaces', () => {
    const rows = wrapText('alpha beta gamma delta epsilon zeta eta theta', 12, 200);
    expect(rows.every(row => !row.startsWith(' ') && !row.endsWith(' '))).toBeTrue();
    expect(rows.join(' ')).toBe('alpha beta gamma delta epsilon zeta eta theta');
  });
});

describe('pdfText', () => {
  it('escapes the characters that mean something inside a PDF string', () => {
    expect(pdfText('fish (patis) \\ sauce')).toBe('fish \\(patis\\) \\\\ sauce');
  });

  it('keeps Filipino and Spanish letters as single bytes', () => {
    expect(pdfText('Do\u00f1a caf\u00e9').charCodeAt(2)).toBe(0xf1);       // n with a tilde
    expect(pdfText('caf\u00e9').charCodeAt(3)).toBe(0xe9);
  });

  it('maps curly quotes, dashes and bullets to their PDF bytes, and other symbols to a question mark', () => {
    expect(pdfText('\u201cq\u201d').charCodeAt(0)).toBe(0x93);
    expect(pdfText('\u2019').charCodeAt(0)).toBe(0x92);
    expect(pdfText('a\u2013b').charCodeAt(1)).toBe(0x96);
    expect(pdfText('\u2022').charCodeAt(0)).toBe(0x95);
    expect(pdfText('\u{1F35A} rice')).toBe('? rice');
    expect(pdfText('\u7C73')).toBe('?');
  });

  it('turns line breaks and runs of spaces into single spaces (a line break would break the drawing command)', () => {
    expect(pdfText('a\n\n  b\tc')).toBe('a b c');
  });
});

describe('buildPdf page fitting', () => {
  const ys = (file: string) => allMatches(/ (-?\d+(?:\.\d+)?) (-?\d+(?:\.\d+)?) Td /, file).map(match => Number(match[2]));

  it('cuts a huge note so nothing is drawn below the page', () => {
    const file = asText(buildPdf({ title: 'History', sections: [{ lines: [{ text: 'Adobo', note: 'word '.repeat(2000) }] }] }));

    expect(Math.min(...ys(file))).toBeGreaterThanOrEqual(40);
    expect(file).toContain('...');
  });

  it('never leaves a heading alone at the bottom of a page', () => {
    for (let count = 40; count < 60; count++) {
      const file = asText(buildPdf({ title: 'T', sections: [{ lines: Array.from({ length: count }, () => ({ text: 'a' })) }, { heading: 'Already bought', lines: [{ text: 'b' }] }] }));
      const streams = allMatches(/<< \/Length (\d+) >>\nstream\n([\s\S]*?)\nendstream/, file).map(match => match[2]);
      const heading = streams.findIndex(stream => stream.includes('(Already bought)'));
      expect(streams[heading]).toContain('(b)');                      // its first line is on the same page
      expect(Math.min(...ys(streams[heading]))).toBeGreaterThanOrEqual(40);
    }
  });
});
