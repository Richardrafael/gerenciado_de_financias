<?php

class GenericParser
{
    /**
     * Parser genérico de fallback para qualquer fatura brasileira em PDF.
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

            if (preg_match('/^(\d{2})\/(\d{2})(?:\/(\d{2,4}))?\s+(.+)$/u', $line, $m)) {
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
            } elseif (preg_match('/^(\d{1,2})\s+(?:de\s+)?([A-Za-zçÇ]{3,10})\.?(?:\s+(?:de\s+)?(\d{4}))?\s+(.+)$/iu', $line, $m)) {
                $day = (int) $m[1];
                $month = ParserUtils::parsePtMonth($m[2]);
                if ($month !== null && $day >= 1 && $day <= 31) {
                    $year = !empty($m[3]) ? (int) $m[3] : ParserUtils::inferYearForMonth($month, $refYear, $refMonth);
                    if (checkdate($month, $day, $year)) {
                        $dataCompra = sprintf('%04d-%02d-%02d', $year, $month, $day);
                        $rest = $m[4];
                    }
                }
            }

            if ($rest === null) {
                continue;
            }

            if (!preg_match('/^(.+?)\s+([+\-−]?\s*(?:R\$\s*)?[+\-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/u', $rest, $vm)) {
                continue;
            }

            $rawDesc = trim(preg_replace('/^[•●\*]{2,6}\s*\d{4}\s*/u', '', $vm[1]));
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
