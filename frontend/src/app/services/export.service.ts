import { Injectable } from '@angular/core';
import { Capacitor } from '@capacitor/core';
import { Directory, Filesystem } from '@capacitor/filesystem';
import { buildPdf, PdfDocument } from '../shared/pdf/simple-pdf';

export interface ExportLine { title: string; detail?: string; checked?: boolean; }

@Injectable({ providedIn: 'root' })
export class ExportService {
  downloadText(filename: string, lines: ExportLine[]): Promise<void> {
    return this.download(filename, new Blob([lines.map(line => `${line.checked ? '[x]' : '[ ]'} ${line.title}${line.detail ? ` — ${line.detail}` : ''}`).join('\n')], { type: 'text/plain;charset=utf-8' }));
  }
  downloadImage(filename: string, title: string, lines: ExportLine[]): Promise<void> {
    const height = Math.max(180, 104 + lines.length * 34);
    const rows = lines.map((line, i) => `<text x="36" y="${88 + i * 34}" font-size="17" fill="#1d1d1f">${this.escape(line.checked ? '☑ ' : '☐ ')}${this.escape(line.title)}${line.detail ? this.escape(` — ${line.detail}`) : ''}</text>`).join('');
    return this.download(filename, new Blob([`<svg xmlns="http://www.w3.org/2000/svg" width="900" height="${height}"><rect width="100%" height="100%" fill="#ffffff"/><text x="36" y="50" font-family="Arial" font-size="28" font-weight="bold" fill="#1d1d1f">${this.escape(title)}</text>${rows}</svg>`], { type: 'image/svg+xml;charset=utf-8' }));
  }
  /** Saves a real .pdf file (made by shared/pdf/simple-pdf.ts, no library). */
  downloadPdf(filename: string, document: PdfDocument): Promise<void> {
    const bytes = buildPdf(document);
    return this.download(filename, new Blob([bytes.buffer as ArrayBuffer], { type: 'application/pdf' }));
  }
  /** The same PDF for a plain list of titles with an optional detail (used by Meal history). */
  downloadPdfLines(filename: string, title: string, lines: ExportLine[]): Promise<void> {
    return this.downloadPdf(filename, { title, footer: 'WhatToCook', sections: [{ lines: lines.map(line => ({ text: line.title, note: line.detail, checked: line.checked, plain: true })) }] });
  }
  /**
   * Browser: a normal download. Android app: the WebView ignores download links, so the file is written to the
   * phone's Documents folder instead. The promise fails if the file could not be saved (so nobody says "Saved" wrongly).
   */
  private async download(filename: string, blob: Blob): Promise<void> {
    if (Capacitor.isNativePlatform()) {
      await Filesystem.writeFile({ path: filename, data: await this.toBase64(blob), directory: Directory.Documents, recursive: true });
      return;
    }
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = filename;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);   // not at once: some browsers cancel the download
  }
  private toBase64(blob: Blob): Promise<string> {
    return new Promise((resolve, reject) => {
      const reader = new FileReader();
      reader.onload = () => resolve(String(reader.result).split(',')[1] ?? '');
      reader.onerror = () => reject(reader.error);
      reader.readAsDataURL(blob);
    });
  }
  private escape(value: string): string { return value.replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char] || char); }
}
