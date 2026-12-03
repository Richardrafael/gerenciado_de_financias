<?php

class StatementParser
{
    /**
     * Faz o parsing completo de uma fatura (.pdf, .csv ou .ofx) e aplica regras de responsável.
     *
     * @param string $filePath
     * @param string $originalName
     * @param string $forcedBankSlug ('auto', 'inter', 'nubank', 'santander')
     * @param string $forcedMesReferencia ('YYYY-MM' ou '')
     * @param string $password
     * @param array $regras
     * @return array
     */
    public static function parseFile(
        $filePath,
        $originalName,
        $forcedBankSlug = 'auto',
        $forcedMesReferencia = '',
        $password = '',
        array $regras = []
    ) {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($ext === 'csv' || $ext === 'ofx') {
            $result = CsvOfxParser::parse($filePath, $ext);
            if (empty($result['ok'])) {
                return $result;
            }
            if ($forcedBankSlug !== 'auto' && $forcedBankSlug !== '') {
                $result['banco_slug'] = $forcedBankSlug;
            }
            if ($forcedMesReferencia !== '') {
                $result['mes_referencia'] = $forcedMesReferencia;
            }
            $result['itens'] = self::applyRulesToItems($result['itens'], $regras);
            return $result;
        }

        // PDF via Node.js (pdfjs-dist)
        $extract = PdfExtractor::extract($filePath, $password);
        if (empty($extract['ok'])) {
            return $extract;
        }

        $lines = isset($extract['lines']) ? $extract['lines'] : [];
        $text = isset($extract['text']) ? $extract['text'] : implode("\n", $lines);

        $detectedBank = ParserUtils::detectBank($text);
        $bankSlug = ($forcedBankSlug !== 'auto' && $forcedBankSlug !== '') ? $forcedBankSlug : $detectedBank;

        $refInfo = ParserUtils::detectReferenceMonth($text);
        $mesReferencia = ($forcedMesReferencia !== '') ? $forcedMesReferencia : $refInfo['mes_referencia'];
        $dataVencimento = $refInfo['data_vencimento'];
        $valorTotalPdf = ParserUtils::detectPdfTotal($text);

        $parserUsed = $bankSlug;
        $itens = self::runBankParser($bankSlug, $lines, $mesReferencia);

        // Fallback automático para o GenericParser caso o parser específico não encontre itens
        if (empty($itens) && $bankSlug !== 'generic') {
            $itens = GenericParser::parse($lines, $mesReferencia);
            $parserUsed = 'generic (fallback)';
        }

        $itens = self::applyRulesToItems($itens, $regras);

        return [
            'ok' => true,
            'banco_slug' => ($bankSlug === 'generic') ? 'nubank' : $bankSlug,
            'detected_bank' => $detectedBank,
            'mes_referencia' => $mesReferencia,
            'data_vencimento' => $dataVencimento,
            'valor_total_pdf' => $valorTotalPdf,
            'itens' => $itens,
            'raw_text' => $text,
            'num_pages' => isset($extract['num_pages']) ? (int) $extract['num_pages'] : 1,
            'parser_used' => $parserUsed,
        ];
    }

    /**
     * Faz o parsing de texto colado manualmente (linhas no formato do banco ou simples "DESCRIÇÃO 49,90").
     *
     * @param string $text
     * @param string $bankSlug
     * @param string $mesReferencia
     * @param array $regras
     * @return array
     */
    public static function parseRawText($text, $bankSlug, $mesReferencia, array $regras = [])
    {
        $rawLines = preg_split('/\r\n|\r|\n/', (string) $text);
        $lines = [];
        foreach ($rawLines as $l) {
            $trimmed = trim((string) $l);
            if ($trimmed !== '') {
                $lines[] = $trimmed;
            }
        }

        if (empty($lines)) {
            return [];
        }

        $slug = ($bankSlug === 'auto' || $bankSlug === '') ? ParserUtils::detectBank($text) : $bankSlug;
        $itens = self::runBankParser($slug, $lines, $mesReferencia);

        if (empty($itens) && $slug !== 'generic') {
            $itens = GenericParser::parse($lines, $mesReferencia);
        }

        if (empty($itens)) {
            $defaultDate = preg_match('/^\d{4}-\d{2}$/', (string) $mesReferencia)
                ? ($mesReferencia . '-01')
                : date('Y-m-d');

            foreach ($lines as $line) {
                if (ParserUtils::isSummaryLine($line)) {
                    continue;
                }
                if (!preg_match('/^(.+?)(?:\s+[-–])?\s+([+\-−]?\s*(?:R\$\s*)?[+\-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/u', $line, $m)) {
                    continue;
                }
                $rawDesc = trim($m[1]);
                if ($rawDesc === '' || ParserUtils::isSummaryLine($rawDesc)) {
                    continue;
                }
                $valor = ParserUtils::parseBrAmount($m[2]);
                if ($valor === null || abs($valor) < 0.001) {
                    continue;
                }
                $inst = ParserUtils::extractInstallment($rawDesc);
                $tipo = ParserUtils::classifyType($inst['descricao_limpa'], $valor);
                $valor = ParserUtils::normalizeSign($valor, $tipo);

                $itens[] = [
                    'data_compra' => $defaultDate,
                    'descricao' => $inst['descricao_limpa'],
                    'parcela_atual' => $inst['parcela_atual'],
                    'total_parcelas' => $inst['total_parcelas'],
                    'valor' => $valor,
                    'tipo' => $tipo,
                ];
            }
        }

        return self::applyRulesToItems($itens, $regras);
    }

    /**
     * @param string $bankSlug
     * @param array $lines
     * @param string $mesReferencia
     * @return array
     */
    public static function runBankParser($bankSlug, array $lines, $mesReferencia)
    {
        switch ($bankSlug) {
            case 'nubank':
                return NubankParser::parse($lines, $mesReferencia);
            case 'inter':
                return InterParser::parse($lines, $mesReferencia);
            case 'santander':
                return SantanderParser::parse($lines, $mesReferencia);
            default:
                return GenericParser::parse($lines, $mesReferencia);
        }
    }

    /**
     * Preenche responsavel_id em cada item conforme regras cadastradas.
     *
     * @param array $itens
     * @param array $regras
     * @return array
     */
    public static function applyRulesToItems(array $itens, array $regras)
    {
        foreach ($itens as $idx => $item) {
            $respId = null;
            foreach ($regras as $regra) {
                $padrao = isset($regra['padrao']) ? trim((string) $regra['padrao']) : '';
                if ($padrao !== '' && mb_stripos((string) $item['descricao'], $padrao, 0, 'UTF-8') !== false) {
                    $respId = (int) $regra['responsavel_id'];
                    break;
                }
            }
            $itens[$idx]['responsavel_id'] = $respId;
        }
        return $itens;
    }
}
