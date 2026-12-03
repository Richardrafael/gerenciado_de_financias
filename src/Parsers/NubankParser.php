<?php

class NubankParser
{
    /**
     * Extrai lançamentos de linhas de fatura do Nubank.
     * Formatos suportados:
     *   - "05 NOV  •••• 1234  UBER TRIP  R$ 24,90"
     *   - "05 NOV  IFOOD *IFOOD - Parcela 2/4  49,90"
     *   - "05/11/2025  ESTABELECIMENTO  -R$ 15,00"
     *   - "05/11  ESTABELECIMENTO  R$ 100,00"
     *
     * @param array $lines
     * @param string $mesReferencia
     * @return array
     */
    public static function parse(array $lines, $mesReferencia)
    {
        list($refYear, $refMonth) = ParserUtils::splitRefMonth($mesReferencia);
        $items = [];

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '' || ParserUtils::isSummaryLine($line)) {
                continue;
            }

            $dataCompra = null;
            $rest = null;

            // Formato 1: "05 NOV ..." ou "05 NOV 2025 ..."
            if (preg_match('/^(\d{1,2})\s+([A-Za-zçÇ]{3,9})(?:\s+(\d{4}))?\s+(.+)$/u', $line, $m)) {
                $day = (int) $m[1];
                $month = ParserUtils::parsePtMonth($m[2]);
                if ($month !== null && $day >= 1 && $day <= 31) {
                    $year = !empty($m[3]) ? (int) $m[3] : ParserUtils::inferYearForMonth($month, $refYear, $refMonth);
                    if (checkdate($month, $day, $year)) {
                        $dataCompra = sprintf('%04d-%02d-%02d', $year, $month, $day);
                        $rest = $m[4];
                    }
                }
            } elseif (preg_match('/^(\d{2})\/(\d{2})(?:\/(\d{2,4}))?\s+(.+)$/u', $line, $m)) {
                // Formato 2: "05/11" ou "05/11/2025"
                $day = (int) $m[1];
                $month = (int) $m[2];
                $year = !empty($m[3]) ? (int) $m[3] : ParserUtils::inferYearForMonth($month, $refYear, $refMonth);
                if ($year < 100) {
                    $year += 2000;
                }
                if (checkdate($month, $day, $year)) {
                    $dataCompra = sprintf('%04d-%02d-%02d', $year, $month, $day);
                    $rest = $m[4];
                }
            }

            if ($rest === null) {
                continue;
            }

            // Valor no final da linha: "-R$ 49,90", "R$ -49,90", "R$ 1.234,56", "49,90-"
            if (!preg_match('/^(.+?)\s+([-−]?\s*(?:R\$\s*)?[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/u', $rest, $vm)) {
                continue;
            }

            $rawDesc = trim($vm[1]);
            // Remove indicador de cartão mascarado do Nubank ("•••• 1234" ou "**** 1234")
            $rawDesc = preg_replace('/^[•●\*]{2,6}\s*\d{4}\s*/u', '', $rawDesc);
            $rawDesc = trim($rawDesc);

            if ($rawDesc === '' || ParserUtils::isSummaryLine($rawDesc)) {
                continue;
            }

            $valor = ParserUtils::parseBrAmount($vm[2]);
            if ($valor === null || abs($valor) < 0.001) {
                continue;
            }

            $inst = ParserUtils::extractInstallment($rawDesc);
            $tipo = ParserUtils::classifyType($inst['descricao_limpa'], $valor);
            $valor = ParserUtils::normalizeSign($valor, $tipo);

            $items[] = [
                'data_compra' => $dataCompra,
                'descricao' => $inst['descricao_limpa'],
                'parcela_atual' => $inst['parcela_atual'],
                'total_parcelas' => $inst['total_parcelas'],
                'valor' => $valor,
                'tipo' => $tipo,
            ];
        }

        return $items;
    }
}
