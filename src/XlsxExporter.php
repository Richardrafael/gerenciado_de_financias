<?php

class XlsxExporter
{
    /**
     * Gera um arquivo .xlsx (OOXML) em memória com duas abas: Resumo e Lançamentos.
     *
     * @param string $mes
     * @param array $dash Retorno de FinanceService::getMonthlyDashboard
     * @param array $filteredRows Linhas já filtradas e ordenadas
     * @param array $meta Metadados opcionais (filter_label, resp_filter)
     * @return string Conteúdo binário do .xlsx
     * @throws RuntimeException
     */
    public static function buildMonthlyReport($mes, array $dash, array $filteredRows, array $meta = [])
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Extensão ZipArchive não está habilitada no PHP.');
        }

        $summary = isset($dash['summary']) ? $dash['summary'] : [];
        $byBank = isset($dash['by_bank']) ? $dash['by_bank'] : [];
        $individuals = isset($summary['individuals']) ? $summary['individuals'] : [];
        $respFilter = isset($meta['resp_filter']) ? (string) $meta['resp_filter'] : '';
        $filterLabel = isset($meta['filter_label']) ? trim((string) $meta['filter_label']) : '';

        // Aba 1: Resumo
        $sheet1Rows = [];
        $sheet1Rows[] = [self::strCell('Resumo Mensal - ' . $mes, 1)];
        if ($filterLabel !== '') {
            $sheet1Rows[] = [self::strCell('Filtros ativos: ' . $filterLabel, 0)];
        }
        $sheet1Rows[] = [];
        $sheet1Rows[] = [self::strCell('Resumo por Pessoa', 2)];
        $sheet1Rows[] = [
            self::strCell('Responsável', 3),
            self::strCell('Direto (R$)', 3),
            self::strCell('Rateio (R$)', 3),
            self::strCell('Total (R$)', 3),
        ];

        foreach ($individuals as $ind) {
            $sheet1Rows[] = [
                self::strCell($ind['nome'], 4),
                self::numCell($ind['direto'], 5),
                self::numCell($ind['rateio'], 5),
                self::numCell($ind['total'], 5),
            ];
        }

        $sheet1Rows[] = [
            self::strCell('Compartilhado (Rateio)', 4),
            self::strCell('', 4),
            self::strCell('', 4),
            self::numCell(isset($summary['total_compartilhado']) ? $summary['total_compartilhado'] : 0, 5),
        ];
        $sheet1Rows[] = [
            self::strCell('Pendente (' . (int) (isset($summary['qtd_pendente']) ? $summary['qtd_pendente'] : 0) . ' item(ns))', 4),
            self::strCell('', 4),
            self::strCell('', 4),
            self::numCell(isset($summary['total_pendente']) ? $summary['total_pendente'] : 0, 5),
        ];
        $sheet1Rows[] = [
            self::strCell('Total Líquido do Mês', 6),
            self::strCell('', 6),
            self::strCell('', 6),
            self::numCell(isset($summary['total_despesas']) ? $summary['total_despesas'] : 0, 7),
        ];
        $sheet1Rows[] = [
            self::strCell('Pagamentos de Fatura', 4),
            self::strCell('', 4),
            self::strCell('', 4),
            self::numCell(isset($summary['total_pagamentos']) ? $summary['total_pagamentos'] : 0, 5),
        ];

        $sheet1Rows[] = [];
        $sheet1Rows[] = [self::strCell('Resumo por Banco', 2)];
        $bankHeader = [self::strCell('Banco', 3)];
        foreach ($individuals as $ind) {
            $bankHeader[] = self::strCell($ind['nome'], 3);
        }
        $bankHeader[] = self::strCell('Pendente', 3);
        $bankHeader[] = self::strCell('Total do Banco', 3);
        $sheet1Rows[] = $bankHeader;

        foreach ($byBank as $bankRow) {
            $r = [self::strCell($bankRow['nome'], 4)];
            foreach ($individuals as $rid => $_) {
                $val = isset($bankRow['por_pessoa'][$rid]) ? $bankRow['por_pessoa'][$rid] : 0.0;
                $r[] = self::numCell($val, 5);
            }
            $r[] = self::numCell(isset($bankRow['pendente']) ? $bankRow['pendente'] : 0.0, 5);
            $r[] = self::numCell(isset($bankRow['total']) ? $bankRow['total'] : 0.0, 5);
            $sheet1Rows[] = $r;
        }

        // Aba 2: Lançamentos
        $sheet2Rows = [];
        $sheet2Rows[] = [
            self::strCell('Data', 3),
            self::strCell('Banco', 3),
            self::strCell('Descrição', 3),
            self::strCell('Parcela', 3),
            self::strCell('Tipo', 3),
            self::strCell('Valor (R$)', 3),
            self::strCell('Responsável', 3),
        ];

        $sumTotal = 0.0;
        foreach ($filteredRows as $row) {
            $dataStr = '-';
            if (!empty($row['data_compra'])) {
                $ts = strtotime((string) $row['data_compra']);
                $dataStr = $ts ? date('d/m/Y', $ts) : (string) $row['data_compra'];
            }

            $parcelaStr = '-';
            if (!empty($row['parcela_atual']) && !empty($row['total_parcelas'])) {
                $parcelaStr = ((int) $row['parcela_atual']) . '/' . ((int) $row['total_parcelas']);
            }

            $tipo = isset($row['tipo']) ? (string) $row['tipo'] : 'compra';
            if ($tipo === 'estorno') {
                $tipoLabel = 'Estorno';
            } elseif ($tipo === 'pagamento') {
                $tipoLabel = 'Pagamento';
            } else {
                $tipoLabel = 'Compra';
            }

            $valor = isset($row['valor']) ? (float) $row['valor'] : 0.0;
            if ($respFilter === 'pagamento' || $tipo !== 'pagamento') {
                $sumTotal += $valor;
            }

            if ($tipo === 'pagamento') {
                $respLabel = 'Ignorado no rateio';
            } elseif (!empty($row['responsavel_nome'])) {
                $respLabel = (string) $row['responsavel_nome'];
            } else {
                $respLabel = 'Pendente';
            }

            $sheet2Rows[] = [
                self::strCell($dataStr, 4),
                self::strCell(isset($row['banco_nome']) ? $row['banco_nome'] : '', 4),
                self::strCell(isset($row['descricao']) ? $row['descricao'] : '', 4),
                self::strCell($parcelaStr, 4),
                self::strCell($tipoLabel, 4),
                self::numCell($valor, 5),
                self::strCell($respLabel, 4),
            ];
        }

        $totalLabel = ($respFilter === 'pagamento') ? 'Total dos Pagamentos' : 'Total Líquido (sem pagamentos)';
        $sheet2Rows[] = [
            self::strCell($totalLabel, 6),
            self::strCell('', 6),
            self::strCell(count($filteredRows) . ' lançamento(s)', 6),
            self::strCell('', 6),
            self::strCell('', 6),
            self::numCell($sumTotal, 7),
            self::strCell('', 6),
        ];

        $tmpFile = tempnam(sys_get_temp_dir(), 'xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Não foi possível criar arquivo temporário para exportar Excel.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Não foi possível abrir ZipArchive para gerar o .xlsx.');
        }

        $zip->addFromString('[Content_Types].xml', self::buildContentTypesXml());
        $zip->addFromString('_rels/.rels', self::buildRootRelsXml());
        $zip->addFromString('xl/workbook.xml', self::buildWorkbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::buildWorkbookRelsXml());
        $zip->addFromString('xl/styles.xml', self::buildStylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', self::buildWorksheetXml($sheet1Rows));
        $zip->addFromString('xl/worksheets/sheet2.xml', self::buildWorksheetXml($sheet2Rows));
        $zip->close();

        $binary = file_get_contents($tmpFile);
        @unlink($tmpFile);

        if ($binary === false) {
            throw new RuntimeException('Falha ao ler arquivo .xlsx gerado.');
        }

        return $binary;
    }

    /**
     * @param string $value
     * @param int $style
     * @return array
     */
    private static function strCell($value, $style = 0)
    {
        return ['type' => 's', 'value' => (string) $value, 'style' => (int) $style];
    }

    /**
     * @param float|int $value
     * @param int $style
     * @return array
     */
    private static function numCell($value, $style = 0)
    {
        return ['type' => 'n', 'value' => (float) $value, 'style' => (int) $style];
    }

    /**
     * @param string $str
     * @return string
     */
    private static function xmlText($str)
    {
        // Remove caracteres de controle inválidos no XML 1.0
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string) $str);
        if ($clean === null) {
            $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $str);
        }
        return htmlspecialchars((string) $clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Converte índice 0-based de coluna em letra(s) do Excel (0 -> A, 25 -> Z, 26 -> AA).
     *
     * @param int $idx
     * @return string
     */
    private static function colLetter($idx)
    {
        $idx = (int) $idx;
        $letter = '';
        while ($idx >= 0) {
            $letter = chr(65 + ($idx % 26)) . $letter;
            $idx = intdiv($idx, 26) - 1;
        }
        return $letter;
    }

    /**
     * @param array $rows
     * @return string
     */
    private static function buildWorksheetXml(array $rows)
    {
        $colWidths = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $colIdx => $cell) {
                if (!is_array($cell)) {
                    continue;
                }
                if ($cell['type'] === 'n') {
                    $len = strlen('R$ ' . number_format((float) $cell['value'], 2, ',', '.')) + 2;
                } else {
                    $len = mb_strlen((string) $cell['value'], 'UTF-8') + 2;
                }
                if (!isset($colWidths[$colIdx]) || $len > $colWidths[$colIdx]) {
                    $colWidths[$colIdx] = $len;
                }
            }
        }

        $colsXml = '';
        if (!empty($colWidths)) {
            ksort($colWidths);
            $colsXml = '<cols>';
            foreach ($colWidths as $colIdx => $w) {
                $width = max(12, min(48, $w));
                $colNum = $colIdx + 1;
                $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . $width . '" customWidth="1"/>';
            }
            $colsXml .= '</cols>';
        }

        $sheetDataXml = '<sheetData>';
        foreach ($rows as $rowIdx => $row) {
            $rNum = $rowIdx + 1;
            if (empty($row)) {
                $sheetDataXml .= '<row r="' . $rNum . '"/>';
                continue;
            }
            $sheetDataXml .= '<row r="' . $rNum . '">';
            foreach ($row as $colIdx => $cell) {
                $ref = self::colLetter($colIdx) . $rNum;
                $style = isset($cell['style']) ? (int) $cell['style'] : 0;
                if ($cell['type'] === 'n') {
                    $num = number_format((float) $cell['value'], 2, '.', '');
                    $sheetDataXml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $num . '</v></c>';
                } else {
                    $escaped = self::xmlText($cell['value']);
                    $sheetDataXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t>' . $escaped . '</t></is></c>';
                }
            }
            $sheetDataXml .= '</row>';
        }
        $sheetDataXml .= '</sheetData>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $colsXml
            . $sheetDataXml
            . '</worksheet>';
    }

    /**
     * @return string
     */
    private static function buildContentTypesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    /**
     * @return string
     */
    private static function buildRootRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    /**
     * @return string
     */
    private static function buildWorkbookXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="Resumo" sheetId="1" r:id="rId1"/>'
            . '<sheet name="Lançamentos" sheetId="2" r:id="rId2"/>'
            . '</sheets>'
            . '</workbook>';
    }

    /**
     * @return string
     */
    private static function buildWorkbookRelsXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /**
     * @return string
     */
    private static function buildStylesXml()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1">'
            . '<numFmt numFmtId="164" formatCode="&quot;R$ &quot;#,##0.00;-&quot;R$ &quot;#,##0.00;&quot;R$ &quot;0.00"/>'
            . '</numFmts>'
            . '<fonts count="4">'
            . '<font><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="2">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border>'
            . '<left style="thin"><color rgb="FFE2E8F0"/></left>'
            . '<right style="thin"><color rgb="FFE2E8F0"/></right>'
            . '<top style="thin"><color rgb="FFE2E8F0"/></top>'
            . '<bottom style="thin"><color rgb="FFE2E8F0"/></bottom>'
            . '<diagonal/>'
            . '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'
            . '</cellStyleXfs>'
            . '<cellXfs count="8">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
            . '<xf numFmtId="0" fontId="1" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '<xf numFmtId="164" fontId="1" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1">'
            . '<cellStyle name="Normal" xfId="0" builtinId="0"/>'
            . '</cellStyles>'
            . '</styleSheet>';
    }
}
