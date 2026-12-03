<?php
require_once dirname(__DIR__) . '/src/bootstrap.php';

$failures = 0;
$assertions = 0;

function assertTrue($cond, $msg)
{
    global $failures, $assertions;
    $assertions++;
    if (!$cond) {
        $failures++;
        echo "[FAIL] {$msg}\n";
    }
}

function assertEquals($expected, $actual, $msg)
{
    global $failures, $assertions;
    $assertions++;
    if ($expected !== $actual) {
        $failures++;
        echo "[FAIL] {$msg} | esperado=" . var_export($expected, true) . " atual=" . var_export($actual, true) . "\n";
    }
}

// 1. Teste de extração real de PDF via Node.js (pdfjs-dist) usando PdfExtractor
$samplePdf = __DIR__ . DIRECTORY_SEPARATOR . 'sample_nubank.pdf';
assertTrue(file_exists($samplePdf), 'sample_nubank.pdf deve existir');

$extract = PdfExtractor::extract($samplePdf);
assertTrue(!empty($extract['ok']), 'PdfExtractor::extract deve retornar ok=true: ' . (isset($extract['message']) ? $extract['message'] : ''));
assertEquals(1, isset($extract['num_pages']) ? $extract['num_pages'] : 0, 'PDF de teste deve ter 1 página');

$parsedPdf = StatementParser::parseFile($samplePdf, 'fatura_nubank.pdf', 'auto', '', '', [
    ['padrao' => 'DROGASIL', 'responsavel_id' => 2],
]);
assertTrue(!empty($parsedPdf['ok']), 'StatementParser::parseFile deve ler sample_nubank.pdf');
assertEquals('nubank', $parsedPdf['banco_slug'], 'Deve detectar Nubank automaticamente');
assertEquals('2025-12', $parsedPdf['mes_referencia'], 'Deve detectar mês de referência pelo vencimento');
assertEquals(284.80, $parsedPdf['valor_total_pdf'], 'Deve detectar total da fatura no PDF');
assertEquals(4, count($parsedPdf['itens']), 'Deve extrair 4 linhas da fatura de teste');
assertEquals(2, $parsedPdf['itens'][0]['responsavel_id'], 'Regra DROGASIL deve pré-preencher responsavel_id=2');
assertEquals(2, $parsedPdf['itens'][1]['parcela_atual'], 'Deve extrair parcela atual=2');
assertEquals(5, $parsedPdf['itens'][1]['total_parcelas'], 'Deve extrair total parcelas=5');
assertEquals('estorno', $parsedPdf['itens'][2]['tipo'], 'Deve classificar estorno');
assertEquals(-5.00, $parsedPdf['itens'][2]['valor'], 'Estorno deve ser negativo');
assertEquals('pagamento', $parsedPdf['itens'][3]['tipo'], 'Deve classificar pagamento recebido');

// 2. Teste Nubank virada de ano (compra de Dezembro numa fatura de Janeiro/2026)
$nubankLines = [
    '28 DEZ  •••• 1234  PADARIA CENTRAL  R$ 32,50',
    '04 JAN  UBER *TRIP  R$ 19,90',
    'Total de compras  R$ 52,40',
];
$nbItems = NubankParser::parse($nubankLines, '2026-01');
assertEquals(2, count($nbItems), 'NubankParser deve ignorar linha Total de compras');
assertEquals('2025-12-28', $nbItems[0]['data_compra'], 'Compra de dez numa fatura de jan/2026 deve ser 2025');
assertEquals('2026-01-04', $nbItems[1]['data_compra'], 'Compra de jan numa fatura de jan/2026 deve ser 2026');

// 3. Teste Banco Inter (formatos novo "15 de out. 2025" e tradicional "15/10/2025")
$interLines = [
    'Banco Inter S.A. - Fatura Cartão Inter',
    '15 de out. 2025  AMAZON BR (03/10)  R$ 120,00',
    '18/10/2025  ESTORNO CASHBACK  - R$ 12,00',
    '20/10/2025  PAGAMENTO DE FATURA  - R$ 500,00',
];
assertEquals('inter', ParserUtils::detectBank(implode("\n", $interLines)), 'Deve detectar Banco Inter');
$interItems = InterParser::parse($interLines, '2025-11');
assertEquals(3, count($interItems), 'InterParser deve extrair 3 itens');
assertEquals('2025-10-15', $interItems[0]['data_compra'], 'InterParser data por extenso');
assertEquals(3, $interItems[0]['parcela_atual'], 'InterParser parcela atual');
assertEquals(10, $interItems[0]['total_parcelas'], 'InterParser total parcelas');
assertEquals(-12.00, $interItems[1]['valor'], 'InterParser estorno negativo');
assertEquals('pagamento', $interItems[2]['tipo'], 'InterParser pagamento');

// 4. Teste Santander (com coluna de parcela e sinal negativo no final "150,00-")
$santanderLines = [
    'Santander Way - Resumo da Fatura',
    '08/11  SUPERMERCADO EXTRA 02/05  145,80',
    '09/11  DROGARIA SP  52,30',
    '10/11  PAGAMENTO FATURA  1.200,00-',
];
assertEquals('santander', ParserUtils::detectBank(implode("\n", $santanderLines)), 'Deve detectar Santander');
$santItems = SantanderParser::parse($santanderLines, '2025-11');
assertEquals(3, count($santItems), 'SantanderParser deve extrair 3 itens');
assertEquals(2, $santItems[0]['parcela_atual'], 'Santander parcela 2');
assertEquals(5, $santItems[0]['total_parcelas'], 'Santander parcela 5');
assertEquals('pagamento', $santItems[2]['tipo'], 'Santander pagamento com "-" no fim');

// 4b. Teste Santander compra internacional (colunas R$ e US$)
$santIntlItems = SantanderParser::parse([
    '15/10  OPENAI CHATGPT  110,50  20,00',
], '2025-11');
assertEquals(1, count($santIntlItems), 'Santander compra internacional deve extrair 1 item');
assertEquals(110.50, $santIntlItems[0]['valor'], 'Santander deve usar coluna R$ (primeira) e descartar US$');

// 4c. Teste end-to-end Santander 2 colunas (Detalhamento da Fatura)
$sampleSantanderPdf = __DIR__ . DIRECTORY_SEPARATOR . 'sample_santander_2col.pdf';
assertTrue(file_exists($sampleSantanderPdf), 'sample_santander_2col.pdf deve existir');

$parsedSantander = StatementParser::parseFile($sampleSantanderPdf, 'fatura_santander.pdf', 'auto', '2025-11', '', []);
assertTrue(!empty($parsedSantander['ok']), 'StatementParser::parseFile deve ler sample_santander_2col.pdf');
assertEquals('santander', $parsedSantander['banco_slug'], 'Deve detectar Santander automaticamente mesmo sem a palavra Santander');
assertEquals(1716.16, $parsedSantander['valor_total_pdf'], 'Deve detectar Saldo Desta Fatura (1716.16) no PDF Santander');

$sant2ColItems = $parsedSantander['itens'];
assertEquals(28, count($sant2ColItems), 'Santander 2 colunas deve extrair exatamente 28 lançamentos');

$qtdPagamento = 0;
$qtdEstorno = 0;
$qtdCompra = 0;
$somaLiquida = 0.0;
$byDesc = [];

foreach ($sant2ColItems as $it) {
    if ($it['tipo'] === 'pagamento') {
        $qtdPagamento++;
    } elseif ($it['tipo'] === 'estorno') {
        $qtdEstorno++;
        $somaLiquida += $it['valor'];
    } else {
        $qtdCompra++;
        $somaLiquida += $it['valor'];
    }
    $byDesc[$it['descricao']][] = $it;
    assertTrue(stripos($it['descricao'], 'VALOR TOTAL') === false, 'Não deve incluir VALOR TOTAL como lançamento');
    assertTrue(stripos($it['descricao'], 'Juros =') === false, 'Não deve incluir nota de rodapé Juros =');
    assertTrue(stripos($it['descricao'], 'Resumo da Fatura') === false, 'Não deve incluir Resumo da Fatura');
    assertTrue(stripos($it['descricao'], 'Saldo total consolidado') === false, 'Não deve incluir Saldo total consolidado');
}

assertEquals(1, $qtdPagamento, 'Santander 2 colunas deve ter 1 pagamento');
assertEquals(1, $qtdEstorno, 'Santander 2 colunas deve ter 1 estorno');
assertEquals(26, $qtdCompra, 'Santander 2 colunas deve ter 26 compras');
assertEquals(1716.16, round($somaLiquida, 2), 'Soma líquida dos lançamentos não-pagamento deve bater com 1716.16');

assertTrue(!empty($byDesc['DESKTOPSA']), 'Deve extrair DESKTOPSA com ícone @ removido');
assertEquals(94.99, $byDesc['DESKTOPSA'][0]['valor'], 'DESKTOPSA valor 94.99');

assertTrue(!empty($byDesc['VINDI *ESPACOCON']), 'Deve extrair VINDI *ESPACOCON com ícone @ removido');
assertEquals(4, $byDesc['VINDI *ESPACOCON'][0]['parcela_atual'], 'VINDI parcela 4');
assertEquals(10, $byDesc['VINDI *ESPACOCON'][0]['total_parcelas'], 'VINDI total parcelas 10');
assertEquals(63.98, $byDesc['VINDI *ESPACOCON'][0]['valor'], 'VINDI valor 63.98');

assertTrue(!empty($byDesc['BLU INSTITUICAO DE PAG']), 'Deve extrair BLU INSTITUICAO DE PAG com ícone removido');
assertEquals(4, $byDesc['BLU INSTITUICAO DE PAG'][0]['parcela_atual'], 'BLU parcela 4');
assertEquals(10, $byDesc['BLU INSTITUICAO DE PAG'][0]['total_parcelas'], 'BLU total parcelas 10');
assertEquals(144.80, $byDesc['BLU INSTITUICAO DE PAG'][0]['valor'], 'BLU valor 144.80');

assertTrue(!empty($byDesc['PIX MARTA REGINA RENTES']), 'Deve extrair PIX MARTA REGINA RENTES');
assertEquals(1, $byDesc['PIX MARTA REGINA RENTES'][0]['parcela_atual'], 'PIX MARTA parcela 1');
assertEquals(1, $byDesc['PIX MARTA REGINA RENTES'][0]['total_parcelas'], 'PIX MARTA total parcelas 1');
assertEquals(128.19, $byDesc['PIX MARTA REGINA RENTES'][0]['valor'], 'PIX MARTA valor 128.19');

assertTrue(!empty($byDesc['PIX ANSELMO ALVES DA ROSA']), 'Deve extrair PIX ANSELMO ALVES DA ROSA');
assertEquals(1, $byDesc['PIX ANSELMO ALVES DA ROSA'][0]['parcela_atual'], 'PIX ANSELMO parcela 1');
assertEquals(1, $byDesc['PIX ANSELMO ALVES DA ROSA'][0]['total_parcelas'], 'PIX ANSELMO total parcelas 1');
assertEquals(95.98, $byDesc['PIX ANSELMO ALVES DA ROSA'][0]['valor'], 'PIX ANSELMO valor 95.98');

assertEquals(2, isset($byDesc['TARIFA PAGAMENTOCONTAS']) ? count($byDesc['TARIFA PAGAMENTOCONTAS']) : 0, 'Deve extrair 2 subitens TARIFA PAGAMENTOCONTAS');
assertEquals('2025-10-07', $byDesc['TARIFA PAGAMENTOCONTAS'][0]['data_compra'], '1a TARIFA herda data 2025-10-07');
assertEquals(5.88, $byDesc['TARIFA PAGAMENTOCONTAS'][0]['valor'], '1a TARIFA valor 5.88');
assertEquals('2025-10-13', $byDesc['TARIFA PAGAMENTOCONTAS'][1]['data_compra'], '2a TARIFA herda data 2025-10-13');
assertEquals(1.97, $byDesc['TARIFA PAGAMENTOCONTAS'][1]['valor'], '2a TARIFA valor 1.97');

assertEquals(2, isset($byDesc['IOF']) ? count($byDesc['IOF']) : 0, 'Deve extrair 2 subitens IOF');
assertEquals('2025-10-07', $byDesc['IOF'][0]['data_compra'], '1o IOF herda data 2025-10-07');
assertEquals(1.11, $byDesc['IOF'][0]['valor'], '1o IOF valor 1.11');
assertEquals('2025-10-13', $byDesc['IOF'][1]['data_compra'], '2o IOF herda data 2025-10-13');
assertEquals(0.34, $byDesc['IOF'][1]['valor'], '2o IOF valor 0.34');

// 5. Teste CSV (Nubank) e OFX
$tmpCsv = __DIR__ . DIRECTORY_SEPARATOR . 'tmp_test.csv';
file_put_contents($tmpCsv, "date,title,amount\n2025-11-05,Uber Trip,24.90\n2025-11-06,Pagamento recebido,-200.00\n");
$csvRes = CsvOfxParser::parse($tmpCsv, 'csv');
@unlink($tmpCsv);
assertTrue(!empty($csvRes['ok']), 'CsvOfxParser deve ler CSV Nubank');
assertEquals(2, count($csvRes['itens']), 'CSV deve ter 2 itens');
assertEquals('nubank', $csvRes['banco_slug'], 'CSV com coluna title deve identificar nubank');

$tmpOfx = __DIR__ . DIRECTORY_SEPARATOR . 'tmp_test.ofx';
file_put_contents($tmpOfx, "<OFX><STMTTRN><DTPOSTED>20251105120000<TRNAMT>-45.50<MEMO>PADARIA</MEMO></STMTTRN></OFX>");
$ofxRes = CsvOfxParser::parse($tmpOfx, 'ofx');
@unlink($tmpOfx);
assertTrue(!empty($ofxRes['ok']), 'CsvOfxParser deve ler OFX');
assertEquals(1, count($ofxRes['itens']), 'OFX deve ter 1 item');
assertEquals(45.50, $ofxRes['itens'][0]['valor'], 'OFX compra negativa convertida para despesa positiva');

// 6. Teste cálculo do painel (Eu, Mãe, Dividido 50/50, estorno e pagamento ignorado)
$responsaveis = [
    ['id' => 1, 'nome' => 'Eu', 'tipo' => 'individual', 'cor_hex' => '#2563EB'],
    ['id' => 2, 'nome' => 'Mãe', 'tipo' => 'individual', 'cor_hex' => '#DB2777'],
    ['id' => 3, 'nome' => 'Dividido (50/50)', 'tipo' => 'compartilhado', 'cor_hex' => '#059669'],
];
$bancos = [
    ['id' => 1, 'slug' => 'inter', 'nome' => 'Banco Inter', 'cor_hex' => '#FF7A00'],
    ['id' => 2, 'slug' => 'nubank', 'nome' => 'Nubank', 'cor_hex' => '#820AD1'],
];
$rows = [
    ['banco_id' => 1, 'valor' => 100.00, 'tipo' => 'compra', 'responsavel_id' => 1],   // Eu: 100
    ['banco_id' => 1, 'valor' => 60.00, 'tipo' => 'compra', 'responsavel_id' => 2],    // Mãe: 60
    ['banco_id' => 2, 'valor' => 80.00, 'tipo' => 'compra', 'responsavel_id' => 3],    // 50/50: +40 cada
    ['banco_id' => 2, 'valor' => -10.00, 'tipo' => 'estorno', 'responsavel_id' => 1],  // Eu: -10
    ['banco_id' => 2, 'valor' => 50.00, 'tipo' => 'compra', 'responsavel_id' => null], // Pendente: 50
    ['banco_id' => 1, 'valor' => -300.00, 'tipo' => 'pagamento', 'responsavel_id' => null], // Ignorado
];

$dash = FinanceService::computeDashboardFromRows($rows, $responsaveis, $bancos);
assertEquals(280.00, $dash['total_despesas'], 'Total despesas líquidas = 100 + 60 + 80 - 10 + 50');
assertEquals(300.00, $dash['total_pagamentos'], 'Total pagamentos = 300');
assertEquals(80.00, $dash['total_compartilhado'], 'Total compartilhado = 80');
assertEquals(50.00, $dash['total_pendente'], 'Total pendente = 50');
assertEquals(130.00, $dash['individuals'][1]['total'], 'Total Eu = 100 - 10 + 40');
assertEquals(100.00, $dash['individuals'][2]['total'], 'Total Mãe = 60 + 40');

// 7. Teste de rateio seletivo (Eu + Bianca 50/50 excluindo Mãe, e Eu + Mãe 50/50 excluindo Bianca)
$responsaveisSeletivos = [
    ['id' => 1, 'nome' => 'Eu', 'tipo' => 'individual', 'cor_hex' => '#2563EB', 'membros_ids' => []],
    ['id' => 2, 'nome' => 'Mãe', 'tipo' => 'individual', 'cor_hex' => '#DB2777', 'membros_ids' => []],
    ['id' => 4, 'nome' => 'Bianca', 'tipo' => 'individual', 'cor_hex' => '#7C3AED', 'membros_ids' => []],
    ['id' => 3, 'nome' => 'Dividido (Eu + Mãe)', 'tipo' => 'compartilhado', 'cor_hex' => '#059669', 'membros_ids' => [1, 2]],
    ['id' => 5, 'nome' => 'Dividido (Eu + Bianca)', 'tipo' => 'compartilhado', 'cor_hex' => '#0EA5E9', 'membros_ids' => [1, 4]],
];
$rowsSeletivos = [
    ['banco_id' => 1, 'valor' => 50.00, 'tipo' => 'compra', 'responsavel_id' => 1],   // Direto Eu: 50
    ['banco_id' => 1, 'valor' => 30.00, 'tipo' => 'compra', 'responsavel_id' => 2],   // Direto Mãe: 30
    ['banco_id' => 2, 'valor' => 20.00, 'tipo' => 'compra', 'responsavel_id' => 4],   // Direto Bianca: 20
    ['banco_id' => 1, 'valor' => 80.00, 'tipo' => 'compra', 'responsavel_id' => 3],   // Eu + Mãe: +40 cada (Bianca +0)
    ['banco_id' => 2, 'valor' => 100.00, 'tipo' => 'compra', 'responsavel_id' => 5],  // Eu + Bianca: +50 cada (Mãe +0)
];
$dashSel = FinanceService::computeDashboardFromRows($rowsSeletivos, $responsaveisSeletivos, $bancos);
assertEquals(280.00, $dashSel['total_despesas'], 'Rateio seletivo: total despesas = 280');
assertEquals(180.00, $dashSel['total_compartilhado'], 'Rateio seletivo: total compartilhado = 180');
assertEquals(140.00, $dashSel['individuals'][1]['total'], 'Rateio seletivo: Eu = 50 + 40 + 50 = 140');
assertEquals(90.00, $dashSel['individuals'][1]['rateio'], 'Rateio seletivo: Eu rateio = 40 + 50 = 90');
assertEquals(70.00, $dashSel['individuals'][2]['total'], 'Rateio seletivo: Mãe = 30 + 40 = 70 (sem Bianca)');
assertEquals(70.00, $dashSel['individuals'][4]['total'], 'Rateio seletivo: Bianca = 20 + 50 = 70 (sem Mãe)');
assertEquals(90.00, $dashSel['by_bank'][1]['por_pessoa'][1], 'Banco Inter Eu = 50 + 40');
assertEquals(70.00, $dashSel['by_bank'][1]['por_pessoa'][2], 'Banco Inter Mãe = 30 + 40');
assertEquals(0.00, $dashSel['by_bank'][1]['por_pessoa'][4], 'Banco Inter Bianca = 0');
assertEquals(50.00, $dashSel['by_bank'][2]['por_pessoa'][1], 'Nubank Eu = 50');
assertEquals(0.00, $dashSel['by_bank'][2]['por_pessoa'][2], 'Nubank Mãe = 0');
assertEquals(70.00, $dashSel['by_bank'][2]['por_pessoa'][4], 'Nubank Bianca = 20 + 50');

// 8. Teste de parsing de texto colado manualmente (StatementParser::parseRawText)
$rawSantanderText = "02/12  SUPERMERCADO EXTRA  02/05  145,80\n@ 03/12  DESKTOPSA  94,99";
$rawItems1 = StatementParser::parseRawText($rawSantanderText, 'santander', '2026-12', [
    ['padrao' => 'DESKTOPSA', 'responsavel_id' => 6],
]);
assertEquals(2, count($rawItems1), 'parseRawText Santander com data deve extrair 2 itens');
assertEquals('2026-12-02', $rawItems1[0]['data_compra'], 'parseRawText item 1 data');
assertEquals(2, $rawItems1[0]['parcela_atual'], 'parseRawText item 1 parcela');
assertEquals(145.80, $rawItems1[0]['valor'], 'parseRawText item 1 valor');
assertEquals('DESKTOPSA', $rawItems1[1]['descricao'], 'parseRawText item 2 descricao sem icone');
assertEquals(6, $rawItems1[1]['responsavel_id'], 'parseRawText aplica regra de responsavel');

$rawSimpleText = "PADARIA CENTRAL  28,50\nUBER TRIP - 19,90\nESTORNO LOJA  -10,00";
$rawItems2 = StatementParser::parseRawText($rawSimpleText, 'santander', '2026-12', []);
assertEquals(3, count($rawItems2), 'parseRawText simples sem data deve extrair 3 itens');
assertEquals('2026-12-01', $rawItems2[0]['data_compra'], 'parseRawText simples usa dia 01 do mes');
assertEquals(28.50, $rawItems2[0]['valor'], 'parseRawText simples item 1 valor');
assertEquals('UBER TRIP', $rawItems2[1]['descricao'], 'parseRawText simples item 2 descricao');
assertEquals(19.90, $rawItems2[1]['valor'], 'parseRawText simples item 2 valor positivo com separador "-"');
assertEquals('estorno', $rawItems2[2]['tipo'], 'parseRawText simples item 3 estorno');
assertEquals(-10.00, $rawItems2[2]['valor'], 'parseRawText simples item 3 valor negativo');

// 9. Teste de geração de Excel (.xlsx) via XlsxExporter
$xlsxRows = [
    [
        'data_compra' => '2026-12-02',
        'banco_nome' => 'Santander',
        'descricao' => 'SUPERMERCADO & CIA',
        'parcela_atual' => 2,
        'total_parcelas' => 5,
        'tipo' => 'compra',
        'valor' => 145.80,
        'responsavel_nome' => 'Dividido (Eu + Bianca)',
    ],
    [
        'data_compra' => '2026-12-03',
        'banco_nome' => 'Banco Inter',
        'descricao' => 'Estorno IFOOD',
        'parcela_atual' => null,
        'total_parcelas' => null,
        'tipo' => 'estorno',
        'valor' => -15.00,
        'responsavel_nome' => 'Bianca',
    ],
    [
        'data_compra' => '2026-12-01',
        'banco_nome' => 'Santander',
        'descricao' => 'PAGAMENTO DE FATURA',
        'parcela_atual' => null,
        'total_parcelas' => null,
        'tipo' => 'pagamento',
        'valor' => -500.00,
        'responsavel_nome' => null,
    ],
];
$xlsxBinary = XlsxExporter::buildMonthlyReport('2026-12', [
    'summary' => $dashSel,
    'by_bank' => $dashSel['by_bank'],
], $xlsxRows, [
    'resp_filter' => '',
    'filter_label' => 'Banco: Santander',
]);
assertTrue(strlen($xlsxBinary) > 500, 'XlsxExporter deve gerar binário .xlsx não vazio');

$tmpXlsx = __DIR__ . DIRECTORY_SEPARATOR . 'tmp_test_export.xlsx';
file_put_contents($tmpXlsx, $xlsxBinary);
$zip = new ZipArchive();
$openOk = $zip->open($tmpXlsx);
assertTrue($openOk === true, 'Arquivo .xlsx deve abrir como ZipArchive válido');

$expectedEntries = [
    '[Content_Types].xml',
    '_rels/.rels',
    'xl/workbook.xml',
    'xl/_rels/workbook.xml.rels',
    'xl/styles.xml',
    'xl/worksheets/sheet1.xml',
    'xl/worksheets/sheet2.xml',
];
foreach ($expectedEntries as $entry) {
    $xmlStr = $zip->getFromName($entry);
    assertTrue($xmlStr !== false, "Entrada {$entry} deve existir no .xlsx");
    $dom = new DOMDocument();
    assertTrue($dom->loadXML((string) $xmlStr), "Entrada {$entry} deve ser XML válido");
}

$sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
$zip->close();
@unlink($tmpXlsx);

assertTrue(strpos($sheet1Xml, 'Resumo Mensal - 2026-12') !== false, 'Aba Resumo deve conter título do mês');
assertTrue(strpos($sheet1Xml, 'Bianca') !== false, 'Aba Resumo deve conter Bianca');
assertTrue(strpos($sheet2Xml, 'SUPERMERCADO &amp; CIA') !== false, 'Aba Lançamentos deve escapar & corretamente');
assertTrue(strpos($sheet2Xml, 'Dividido (Eu + Bianca)') !== false, 'Aba Lançamentos deve conter responsável');
assertTrue(strpos($sheet2Xml, '<v>130.80</v>') !== false, 'Aba Lançamentos deve calcular total líquido sem pagamentos (145.80 - 15.00 = 130.80)');

// 10. Teste de cálculo de impacto da fatura no salário e acréscimos (13º / renda extra)
$impact1 = FinanceService::computeSalaryImpact(
    3000.00,
    [['valor' => 1500.00], ['valor' => 500.00]],
    1500.00
);
assertEquals(3000.00, $impact1['salario_base'], 'Impacto 1: salario_base = 3000');
assertEquals(2000.00, $impact1['total_acrescimos'], 'Impacto 1: total_acrescimos = 2000');
assertEquals(5000.00, $impact1['renda_total'], 'Impacto 1: renda_total = 5000');
assertEquals(3500.00, $impact1['saldo_restante'], 'Impacto 1: saldo_restante = 3500');
assertEquals(1500.00, $impact1['saldo_so_salario'], 'Impacto 1: saldo_so_salario = 1500');
assertEquals(30.0, $impact1['pct_renda_total'], 'Impacto 1: 1500 / 5000 = 30.0%');
assertEquals(50.0, $impact1['pct_so_salario'], 'Impacto 1: 1500 / 3000 = 50.0%');

$impact2 = FinanceService::computeSalaryImpact(2000.00, [], 2500.00);
assertEquals(-500.00, $impact2['saldo_restante'], 'Impacto 2: fatura maior que salário gera saldo negativo');
assertEquals(125.0, $impact2['pct_renda_total'], 'Impacto 2: 2500 / 2000 = 125.0%');

$impact3 = FinanceService::computeSalaryImpact(0.00, [], 500.00);
assertEquals(0.0, $impact3['pct_renda_total'], 'Impacto 3: renda zero não gera divisão por zero');
assertEquals(-500.00, $impact3['saldo_restante'], 'Impacto 3: saldo negativo com renda zero');

echo "Assertions: {$assertions} | Failures: {$failures}\n";
exit($failures > 0 ? 1 : 0);
