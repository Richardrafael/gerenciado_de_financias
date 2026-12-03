import fs from 'fs';
import path from 'path';

/**
 * Gera um PDF mínimo válido (sem dependências externas) com texto posicionado em (x, y)
 * simulando uma fatura real para testar o scripts/extract_pdf.mjs.
 */
function escapePdfText(str) {
  return str
    .replace(/\\/g, '\\\\')
    .replace(/\(/g, '\\(')
    .replace(/\)/g, '\\)');
}

function buildPdf(rows, fontSize = 11) {
  const ops = ['BT', `/F1 ${fontSize} Tf`];
  for (const r of rows) {
    ops.push(`1 0 0 1 ${r.x} ${r.y} Tm (${escapePdfText(r.text)}) Tj`);
  }
  ops.push('ET');
  const stream = ops.join('\n');

  const objects = [
    '1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n',
    '2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n',
    '3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n',
    `4 0 obj\n<< /Length ${Buffer.byteLength(stream, 'latin1')} >>\nstream\n${stream}\nendstream\nendobj\n`,
    '5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n'
  ];

  let pdf = '%PDF-1.4\n';
  const offsets = [0];
  for (const obj of objects) {
    offsets.push(Buffer.byteLength(pdf, 'latin1'));
    pdf += obj;
  }

  const xrefStart = Buffer.byteLength(pdf, 'latin1');
  pdf += `xref\n0 ${objects.length + 1}\n`;
  pdf += '0000000000 65535 f \n';
  for (let i = 1; i < offsets.length; i++) {
    pdf += String(offsets[i]).padStart(10, '0') + ' 00000 n \n';
  }
  pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xrefStart}\n%%EOF\n`;

  return Buffer.from(pdf, 'latin1');
}

const dir = path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'));
const nubankOutPath = process.argv[2] || path.join(dir, 'sample_nubank.pdf');

const nubankRows = [
  { x: 50, y: 780, text: 'Nu Pagamentos S.A. - Fatura do Cartao Nubank' },
  { x: 50, y: 760, text: 'Vencimento: 10/12/2025' },
  { x: 50, y: 740, text: 'Total da fatura: R$ 284,80' },
  { x: 50, y: 700, text: '05 NOV' },
  { x: 120, y: 700, text: 'DROGASIL 123' },
  { x: 450, y: 700, text: 'R$ 89,90' },
  { x: 50, y: 680, text: '12 NOV' },
  { x: 120, y: 680, text: 'MERCADO LIVRE - Parcela 2/5' },
  { x: 450, y: 680, text: 'R$ 199,90' },
  { x: 50, y: 660, text: '18 NOV' },
  { x: 120, y: 660, text: 'Estorno IFOOD' },
  { x: 450, y: 660, text: '-R$ 5,00' },
  { x: 50, y: 640, text: '20 NOV' },
  { x: 120, y: 640, text: 'Pagamento recebido' },
  { x: 450, y: 640, text: '-R$ 250,00' }
];

fs.writeFileSync(nubankOutPath, buildPdf(nubankRows));
console.log(nubankOutPath);

const santanderOutPath = path.join(dir, 'sample_santander_2col.pdf');

// Simula layout em 2 colunas da fatura Santander ("Detalhamento da Fatura") sem o nome "Santander" em texto
const santanderRows = [
  { x: 25, y: 810, text: 'Detalhamento da Fatura' },

  // Coluna Esquerda (x ~ 25..280) - Cartão 7649
  { x: 25, y: 785, text: 'RICHARD R S SOARES - 4893 XXXX XXXX 7649' },
  { x: 25, y: 765, text: 'Pagamento e Demais Créditos' },
  { x: 25, y: 750, text: 'Compra' },
  { x: 50, y: 750, text: 'Data' },
  { x: 75, y: 750, text: 'Descrição' },
  { x: 175, y: 750, text: 'Parcela' },
  { x: 225, y: 750, text: 'R$' },
  { x: 260, y: 750, text: 'US$' },
  { x: 50, y: 735, text: '06/10' },
  { x: 75, y: 735, text: 'PAGAMENTO DE FATURA-INTERNET' },
  { x: 220, y: 735, text: '-1.580,36' },

  { x: 25, y: 710, text: 'Parcelamentos' },
  { x: 25, y: 695, text: 'Compra' },
  { x: 50, y: 695, text: 'Data' },
  { x: 75, y: 695, text: 'Descrição' },
  { x: 175, y: 695, text: 'Parcela' },
  { x: 225, y: 695, text: 'R$' },
  { x: 260, y: 695, text: 'US$' },
  { x: 30, y: 680, text: '»' },
  { x: 50, y: 680, text: '09/07' },
  { x: 75, y: 680, text: 'BLU INSTITUICAO DE PAG' },
  { x: 180, y: 680, text: '04/10' },
  { x: 225, y: 680, text: '144,80' },

  { x: 25, y: 655, text: 'Despesas' },
  { x: 25, y: 640, text: 'Compra' },
  { x: 50, y: 640, text: 'Data' },
  { x: 75, y: 640, text: 'Descrição' },
  { x: 175, y: 640, text: 'Parcela' },
  { x: 225, y: 640, text: 'R$' },
  { x: 260, y: 640, text: 'US$' },

  { x: 50, y: 625, text: '04/10' },
  { x: 75, y: 625, text: 'CLARO *12991144775' },
  { x: 225, y: 625, text: '44,90' },

  { x: 50, y: 610, text: '06/10' },
  { x: 75, y: 610, text: 'WELLHUB JAMES DEAN SOARES' },
  { x: 225, y: 610, text: '119,90' },

  { x: 50, y: 595, text: '07/10' },
  { x: 75, y: 595, text: 'PGTO BOLETO' },
  { x: 225, y: 595, text: '168,39' },
  { x: 75, y: 583, text: 'TARIFA PAGAMENTOCONTAS' },
  { x: 225, y: 583, text: '5,88' },
  { x: 75, y: 571, text: 'IOF' },
  { x: 225, y: 571, text: '1,11' },

  { x: 50, y: 556, text: '07/10' },
  { x: 75, y: 556, text: 'WELLHUB RICHARD RAFAEL SA' },
  { x: 225, y: 556, text: '119,90' },

  { x: 30, y: 541, text: '»' },
  { x: 50, y: 541, text: '08/10' },
  { x: 75, y: 541, text: 'BARBOSA LOJA 45' },
  { x: 225, y: 541, text: '61,95' },

  { x: 50, y: 526, text: '08/10' },
  { x: 75, y: 526, text: '99*' },
  { x: 225, y: 526, text: '9,20' },

  { x: 30, y: 511, text: '»' },
  { x: 50, y: 511, text: '09/10' },
  { x: 75, y: 511, text: 'CANUTO E PAIVA LTDA' },
  { x: 225, y: 511, text: '103,40' },

  { x: 30, y: 496, text: '»' },
  { x: 50, y: 496, text: '09/10' },
  { x: 75, y: 496, text: 'DROGARIA CAMPEA POPULAR' },
  { x: 225, y: 496, text: '56,10' },

  { x: 30, y: 481, text: '»' },
  { x: 50, y: 481, text: '09/10' },
  { x: 75, y: 481, text: 'FLORICULTURA YOSHIDA' },
  { x: 225, y: 481, text: '45,00' },

  { x: 30, y: 466, text: '@' },
  { x: 50, y: 466, text: '10/10' },
  { x: 75, y: 466, text: 'DESKTOPSA' },
  { x: 225, y: 466, text: '94,99' },

  { x: 50, y: 451, text: '13/10' },
  { x: 75, y: 451, text: 'CTA CELULAR' },
  { x: 225, y: 451, text: '56,40' },
  { x: 75, y: 439, text: 'TARIFA PAGAMENTOCONTAS' },
  { x: 225, y: 439, text: '1,97' },
  { x: 75, y: 427, text: 'IOF' },
  { x: 225, y: 427, text: '0,34' },

  { x: 50, y: 412, text: '13/10' },
  { x: 75, y: 412, text: 'DL *UBERRIDES' },
  { x: 225, y: 412, text: '15,95' },

  { x: 50, y: 397, text: '16/10' },
  { x: 75, y: 397, text: 'WELLHUB LARISSA VITORIA S' },
  { x: 225, y: 397, text: '91,70' },

  { x: 50, y: 382, text: '18/10' },
  { x: 75, y: 382, text: '99FOOD *CASONA A A - SJC' },
  { x: 225, y: 382, text: '42,53' },

  { x: 30, y: 367, text: '»' },
  { x: 50, y: 367, text: '30/10' },
  { x: 75, y: 367, text: 'FABRICA DAS FESTAS' },
  { x: 225, y: 367, text: '42,40' },

  { x: 30, y: 352, text: '»' },
  { x: 50, y: 352, text: '30/10' },
  { x: 75, y: 352, text: 'DORINHOS - LOJA 47 - S' },
  { x: 225, y: 352, text: '35,00' },

  { x: 50, y: 335, text: 'VALOR TOTAL' },
  { x: 220, y: 335, text: '1.261,81' },
  { x: 260, y: 335, text: '0,00' },

  // Cartão 7548 (base da coluna esquerda)
  { x: 25, y: 305, text: '@ RICHARD R S SOARE - 4893 XXXX XXXX 7548' },
  { x: 25, y: 285, text: 'Pagamento e Demais Créditos' },
  { x: 25, y: 270, text: 'Compra' },
  { x: 50, y: 270, text: 'Data' },
  { x: 75, y: 270, text: 'Descrição' },
  { x: 175, y: 270, text: 'Parcela' },
  { x: 225, y: 270, text: 'R$' },
  { x: 260, y: 270, text: 'US$' },
  { x: 50, y: 255, text: '06/09' },
  { x: 75, y: 255, text: 'MERCADOLIVRE*MAGLOJA1' },
  { x: 225, y: 255, text: '-0,03' },

  { x: 25, y: 230, text: 'Parcelamentos' },
  { x: 25, y: 215, text: 'Compra' },
  { x: 50, y: 215, text: 'Data' },
  { x: 75, y: 215, text: 'Descrição' },
  { x: 175, y: 215, text: 'Parcela' },
  { x: 225, y: 215, text: 'R$' },
  { x: 260, y: 215, text: 'US$' },
  { x: 30, y: 200, text: '@' },
  { x: 50, y: 200, text: '17/07' },
  { x: 75, y: 200, text: 'VINDI *ESPACOCON' },
  { x: 180, y: 200, text: '04/10' },
  { x: 225, y: 200, text: '63,98' },

  // Coluna Direita (x ~ 320..565)
  { x: 345, y: 785, text: '06/09' },
  { x: 370, y: 785, text: 'MERCADOLIVRE*MAGLOJA1' },
  { x: 475, y: 785, text: '02/10' },
  { x: 520, y: 785, text: '146,33' },

  { x: 345, y: 770, text: '07/10' },
  { x: 370, y: 770, text: 'PIX MARTA REGINA RENTES' },
  { x: 475, y: 770, text: '01/01' },
  { x: 520, y: 770, text: '128,19' },
  { x: 370, y: 758, text: '*Juros = 7,40 / IOF = 0,79' },

  { x: 345, y: 740, text: '08/10' },
  { x: 370, y: 740, text: 'PIX ANSELMO ALVES DA ROSA' },
  { x: 475, y: 740, text: '01/01' },
  { x: 520, y: 740, text: '95,98' },
  { x: 370, y: 728, text: '*Juros = 5,39 / IOF = 0,59' },

  { x: 320, y: 695, text: 'Despesas' },
  { x: 320, y: 680, text: 'Compra' },
  { x: 345, y: 680, text: 'Data' },
  { x: 370, y: 680, text: 'Descrição' },
  { x: 470, y: 680, text: 'Parcela' },
  { x: 520, y: 680, text: 'R$' },
  { x: 555, y: 680, text: 'US$' },
  { x: 345, y: 665, text: '26/10' },
  { x: 370, y: 665, text: 'AMAZONPRIMEBR' },
  { x: 520, y: 665, text: '19,90' },
  { x: 345, y: 650, text: 'VALOR TOTAL' },
  { x: 520, y: 650, text: '454,38' },
  { x: 555, y: 650, text: '0,00' },

  { x: 320, y: 615, text: 'Resumo da Fatura' },
  { x: 345, y: 600, text: 'Descrição' },
  { x: 520, y: 600, text: 'R$' },
  { x: 555, y: 600, text: 'US$' },
  { x: 345, y: 585, text: 'Saldo Anterior' },
  { x: 520, y: 585, text: '1.580,36' },
  { x: 345, y: 570, text: '(+) Total Despesas/Débitos no Brasil' },
  { x: 520, y: 570, text: '1.716,19' },
  { x: 345, y: 555, text: 'Total de encargos + IOF dos parcelamentos' },
  { x: 495, y: 555, text: 'Juros: 12,79 | IOF 1,38' },
  { x: 345, y: 540, text: '(+) Total Despesas/Débitos no Exterior' },
  { x: 520, y: 540, text: '0,00' },
  { x: 345, y: 525, text: '(-) Total de pagamentos' },
  { x: 520, y: 525, text: '1.580,36' },
  { x: 345, y: 510, text: '(-) Total de créditos' },
  { x: 520, y: 510, text: '0,03' },
  { x: 345, y: 495, text: '(=) Saldo Desta Fatura' },
  { x: 520, y: 495, text: '1.716,16' },

  { x: 320, y: 440, text: 'Saldo total consolidado de obrigações futuras' },
  { x: 345, y: 425, text: 'Descrição' },
  { x: 520, y: 425, text: 'R$' },
  { x: 555, y: 425, text: 'US$' },
  { x: 345, y: 410, text: 'Compras parceladas com e sem juros: operações de' },
  { x: 520, y: 410, text: '2.445,56' },
  { x: 345, y: 398, text: 'crédito e tarifas' }
];

fs.writeFileSync(santanderOutPath, buildPdf(santanderRows, 7));
console.log(santanderOutPath);
