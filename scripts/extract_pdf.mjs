import fs from 'fs';
import path from 'path';
import { pathToFileURL } from 'url';
import { getDocument } from 'pdfjs-dist/legacy/build/pdf.mjs';

function groupItemsIntoRows(items) {
  const sorted = [...items].sort((a, b) => {
    if (Math.abs(b.y - a.y) > 2.5) {
      return b.y - a.y;
    }
    return a.x - b.x;
  });

  const rows = [];
  for (const item of sorted) {
    let targetRow = null;
    for (let i = rows.length - 1; i >= 0; i--) {
      if (Math.abs(rows[i].y - item.y) <= 2.5) {
        targetRow = rows[i];
        break;
      }
    }
    if (!targetRow) {
      rows.push({ y: item.y, items: [item] });
    } else {
      targetRow.items.push(item);
    }
  }

  rows.sort((a, b) => b.y - a.y);
  return rows;
}

function buildLinesFromItems(items) {
  if (!items || items.length === 0) {
    return [];
  }

  const rows = groupItemsIntoRows(items);
  const lines = [];

  for (const row of rows) {
    row.items.sort((a, b) => a.x - b.x);
    let line = '';
    let prevEnd = null;
    for (const it of row.items) {
      const text = it.str.replace(/\s+/g, ' ').trim();
      if (text === '') continue;
      if (prevEnd === null) {
        line = text;
      } else {
        const gap = it.x - prevEnd;
        if (gap > 6) {
          line += '  ' + text;
        } else if (gap > 1.5) {
          line += ' ' + text;
        } else {
          // Very tight kerning or split word; insert space only if neither side is punctuation/number join
          const lastChar = line.slice(-1);
          const firstChar = text.charAt(0);
          if (/[A-Za-zÀ-ÿ0-9]/.test(lastChar) && /[A-Za-zÀ-ÿ0-9]/.test(firstChar) && gap > 0.5) {
            line += ' ' + text;
          } else {
            line += (gap > 0.2 ? ' ' : '') + text;
          }
        }
      }
      prevEnd = it.x + it.width;
    }
    const cleaned = line.trim();
    if (cleaned !== '') {
      lines.push(cleaned);
    }
  }

  return lines;
}

function buildRowSegments(rowItems) {
  const sorted = [...rowItems].sort((a, b) => a.x - b.x);
  const segments = [];
  for (const it of sorted) {
    const endX = it.x + it.width;
    const prev = segments[segments.length - 1];
    if (!prev || (it.x - prev.endX) > 12) {
      segments.push({ x: it.x, endX, items: [it] });
    } else {
      prev.endX = Math.max(prev.endX, endX);
      prev.items.push(it);
    }
  }
  return segments;
}

function findBestSplitX(allSegments, pageWidth) {
  const minX = Math.floor(pageWidth * 0.42);
  const maxX = Math.ceil(pageWidth * 0.58);
  const center = pageWidth * 0.50;

  let bestX = Math.round(center);
  let bestCrossing = Infinity;
  let bestClearance = -1;
  let bestCenterDist = Infinity;

  for (let x = minX; x <= maxX; x++) {
    let crossing = 0;
    let leftClearance = x;
    let rightClearance = pageWidth - x;

    for (const seg of allSegments) {
      if (seg.x < x - 2 && seg.endX > x + 2) {
        crossing++;
      } else if (seg.endX <= x + 2) {
        leftClearance = Math.min(leftClearance, Math.max(0, x - seg.endX));
      } else if (seg.x >= x - 2) {
        rightClearance = Math.min(rightClearance, Math.max(0, seg.x - x));
      }
    }

    const clearance = Math.min(leftClearance, rightClearance);
    const centerDist = Math.abs(x - center);

    if (
      crossing < bestCrossing ||
      (crossing === bestCrossing && clearance > bestClearance) ||
      (crossing === bestCrossing && clearance === bestClearance && centerDist < bestCenterDist)
    ) {
      bestX = x;
      bestCrossing = crossing;
      bestClearance = clearance;
      bestCenterDist = centerDist;
    }
  }

  return bestX;
}

function shouldSplitTwoColumns(leftLines, rightLines) {
  if (leftLines.length < 1 || rightLines.length < 1) {
    return false;
  }

  const hasMoney = (l) => /(?:\d{1,3}(?:\.\d{3})*|\d+),\d{2}/.test(l);
  const hasWord = (l) => /[A-Za-zÀ-ÿ]{3,}/.test(l);
  const hasDate = (l) => /\b\d{2}\/\d{2}\b/.test(l);
  const hasSection = (l) => /\b(?:despesas|parcelamentos|pagamento\s+e\s+demais|resumo\s+da\s+fatura|valor\s+total|saldo\s+anterior|saldo\s+desta\s+fatura|compra\s+data\s+descri[cç][aã]o|obriga[cç][oõ]es\s+futuras)\b/i.test(l);

  const leftRich = leftLines.filter((l) => hasWord(l) && hasMoney(l)).length;
  const rightRich = rightLines.filter((l) => hasWord(l) && hasMoney(l)).length;

  if (leftRich >= 2 && rightRich >= 2) {
    return true;
  }

  if (
    leftRich >= 1 &&
    rightRich >= 1 &&
    (
      leftLines.some(hasSection) ||
      rightLines.some(hasSection) ||
      (leftLines.some((l) => hasDate(l) && hasMoney(l)) && rightLines.some((l) => hasDate(l) && hasMoney(l)))
    )
  ) {
    return true;
  }

  return false;
}

function extractPageLines(items, pageWidth) {
  if (!items || items.length === 0) {
    return [];
  }

  const rows = groupItemsIntoRows(items);
  const rowEntries = [];
  const allSegments = [];

  for (const row of rows) {
    const segments = buildRowSegments(row.items);
    rowEntries.push({ row, segments });
    for (const seg of segments) {
      allSegments.push(seg);
    }
  }

  const splitX = findBestSplitX(allSegments, pageWidth);
  const pageLines = [];
  let bandItems = [];

  const flushBand = () => {
    if (bandItems.length === 0) return;
    const leftItems = [];
    const rightItems = [];
    for (const it of bandItems) {
      if (it.x + it.width / 2 < splitX) {
        leftItems.push(it);
      } else {
        rightItems.push(it);
      }
    }
    const leftLines = buildLinesFromItems(leftItems);
    const rightLines = buildLinesFromItems(rightItems);

    if (shouldSplitTwoColumns(leftLines, rightLines)) {
      pageLines.push(...leftLines, ...rightLines);
    } else {
      pageLines.push(...buildLinesFromItems(bandItems));
    }
    bandItems = [];
  };

  for (const entry of rowEntries) {
    const isFullWidth = entry.segments.some((seg) => seg.x < splitX - 2 && seg.endX > splitX + 2);
    if (isFullWidth) {
      flushBand();
      pageLines.push(...buildLinesFromItems(entry.row.items));
    } else {
      bandItems.push(...entry.row.items);
    }
  }
  flushBand();

  return pageLines;
}

function outputJson(obj) {
  process.stdout.write(JSON.stringify(obj));
}

async function main() {
  const pdfPath = process.argv[2];
  const password = process.env.PDF_PASSWORD ?? process.argv[3] ?? '';

  if (!pdfPath || !fs.existsSync(pdfPath)) {
    outputJson({
      ok: false,
      error_code: 'FILE_NOT_FOUND',
      message: 'Arquivo PDF não encontrado.'
    });
    process.exit(0);
  }

  // Silence any stray pdf.js warnings so stdout stays strictly valid JSON
  const origWarn = console.warn;
  const origLog = console.log;
  console.warn = () => {};
  console.log = () => {};

  try {
    const data = new Uint8Array(fs.readFileSync(pdfPath));
    const stdFontsDir = path.resolve(path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1')), '..', 'node_modules', 'pdfjs-dist', 'standard_fonts');
    const docOptions = {
      data,
      verbosity: 0,
      useSystemFonts: true,
      disableFontFace: true,
      isEvalSupported: false
    };

    if (fs.existsSync(stdFontsDir)) {
      let url = pathToFileURL(stdFontsDir).href;
      if (!url.endsWith('/')) url += '/';
      docOptions.standardFontDataUrl = url;
    }

    if (password !== '') {
      docOptions.password = password;
    }

    const loadingTask = getDocument(docOptions);
    const pdf = await loadingTask.promise;

    const pages = [];
    const allLines = [];

    for (let pageNum = 1; pageNum <= pdf.numPages; pageNum++) {
      const page = await pdf.getPage(pageNum);
      const viewport = page.getViewport({ scale: 1.0 });
      const textContent = await page.getTextContent();

      const items = [];
      let maxItemEndX = 0;
      for (const item of textContent.items) {
        if (!item || typeof item.str !== 'string') continue;
        const trimmed = item.str.trim();
        if (trimmed === '') continue;
        const transform = item.transform || [1, 0, 0, 1, 0, 0];
        const x = Number(transform[4]) || 0;
        const y = Number(transform[5]) || 0;
        const width = Number(item.width) || 0;
        if (x + width > maxItemEndX) {
          maxItemEndX = x + width;
        }
        items.push({ str: item.str, x, y, width });
      }

      const pageWidth = viewport.width || maxItemEndX || 595;
      const pageLines = extractPageLines(items, pageWidth);
      allLines.push(...pageLines);

      pages.push({
        page: pageNum,
        lines: pageLines
      });
    }

    console.warn = origWarn;
    console.log = origLog;

    outputJson({
      ok: true,
      num_pages: pdf.numPages,
      pages,
      lines: allLines,
      text: allLines.join('\n')
    });
  } catch (err) {
    console.warn = origWarn;
    console.log = origLog;

    if (err && err.name === 'PasswordException') {
      if (err.code === 1) {
        outputJson({
          ok: false,
          error_code: 'PASSWORD_REQUIRED',
          message: 'Este PDF é protegido por senha. Informe a senha (geralmente os primeiros dígitos do CPF).'
        });
        process.exit(0);
      }
      if (err.code === 2) {
        outputJson({
          ok: false,
          error_code: 'INVALID_PASSWORD',
          message: 'Senha incorreta para abrir o PDF.'
        });
        process.exit(0);
      }
    }

    outputJson({
      ok: false,
      error_code: 'PDF_PARSE_ERROR',
      message: 'Não foi possível ler o PDF: ' + (err && err.message ? err.message : String(err))
    });
  }
}

main();
