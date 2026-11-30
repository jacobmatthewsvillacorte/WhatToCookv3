import { Injectable } from '@angular/core';
import { buildPdf, PdfDocument } from '../shared/pdf/simple-pdf';

export interface ExportLine { title: string; detail?: string; checked?: boolean; }

@Injectable({ providedIn: 'root' })
export class ExportService {
  downloadText(filename: string, lines: ExportLine[]): void {
    this.download(filename, new Blob([lines.map(line => `${line.checked ? '[x]' : '[ ]'} ${line.title}${line.detail ? ` — ${line.detail}` : ''}`).join('\n')], { type: 'text/plain;charset=utf-8' }));
  }
  downloadImage(filename: string, title: string, lines: ExportLine[]): void {
    const height = Math.max(180, 104 + lines.length * 34);
    const rows = lines.map((line, i) => `<text x="36" y="${88 + i * 34}" font-size="17" fill="#1d1d1f">${this.escape(line.checked ? '☑ ' : '☐ ')}${this.escape(line.title)}${line.detail ? this.escape(` — ${line.detail}`) : ''}</text>`).join('');
    this.download(filename, new Blob([`<svg xmlns="http://www.w3.org/2000/svg" width="900" height="${height}"><rect width="100%" height="100%" fill="#ffffff"/><text x="36" y="50" font-family="Arial" font-size="28" font-weight="bold" fill="#1d1d1f">${this.escape(title)}</text>${rows}</svg>`], { type: 'image/svg+xml;charset=utf-8' }));
  }
  /** Saves a real .pdf file (made by shared/pdf/simple-pdf.ts, no library). */
  downloadPdf(filename: string, document: PdfDocument): void {
    const bytes = buildPdf(document);
    this.download(filename, new Blob([bytes.buffer as ArrayBuffer], { type: 'application/pdf' }));
  }
  /** The same PDF for a plain list of titles with an optional detail (used by Meal history). */
  downloadPdfLines(filename: string, title: string, lines: ExportLine[]): void {
    this.downloadPdf(filename, { title, footer: 'WhatToCook', sections: [{ lines: lines.map(line => ({ text: line.title, note: line.detail, checked: line.checked })) }] });
  }
  private download(filename: string, blob: Blob): void { const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = filename; link.click(); URL.revokeObjectURL(link.href); }
  private escape(value: string): string { return value.replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char] || char); }
}
