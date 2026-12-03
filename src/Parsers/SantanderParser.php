<?php

class SantanderParser
{
    /**
     * Extrai lançamentos de linhas de fatura do Santander / Santander Way.
     * Formatos suportados:
     *   - "08/11  SUPERMERCADO EXTRA  02/05  145,80"
     *   - "08/11/2025  FARMACIA SAO PAULO  R$ 52,30"
     *   - "08/11/25  PAGAMENTO DE FATURA  1.200,00-"
     *   - "08/11  ESTORNO COMPRA  -50,00"
     *
     * @param array $lines
     * @param string $mesReferencia
     * @return array
     */
    public static function parse(array $lines, $mesReferencia)
    {
        list($refYear, $refMonth) = ParserUtils::splitRefMonth($mesReferencia);
        $items = [];
        $inSummarySection = false;
        $lastDataCompra = null;

        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            // Cabeçalho de cartão (ex.: "RICHARD R S SOARES - 4893 XXXX XXXX 7649") ou seções de lançamentos
            if (
                preg_match('/\b\d{4}\s+x{4}\s+x{4}\s+\d{4}\b/iu', $line) ||
                preg_match('/^pagamento(?:s)?\s+e\s+demais\s+cr[eé]ditos$/iu', $line) ||
                preg_match('/^parcelamentos$/iu', $line) ||
                preg_match('/^despesas(?:\s+no\s+(?:brasil|exterior))?$/iu', $line)
            ) {
                $inSummarySection = false;
                $lastDataCompra = null;
                continue;
            }

            // Cabeçalhos isolados de seções de resumo (não confundir com "Santander Way - Resumo da Fatura")
            if (
                preg_match('/^resumo\s+da\s+fatura$/iu', $line) ||
                preg_match('/^saldo\s+total\s+consolidado/iu', $line) ||
                preg_match('/^op[cç][oõ]es\s+de\s+pagamento/iu', $line) ||
                preg_match('/^parcelamento\s+da\s+fatura/iu', $line) ||
                preg_match('/^demonstrativo\s+de\s+encargos/iu', $line)
            ) {
                $inSummarySection = true;
                $lastDataCompra = null;
                continue;
            }

            if (preg_match('/^valor\s+total\b/iu', $line)) {
                $lastDataCompra = null;
                continue;
            }

            // Cabeçalhos de tabela e notas informativas de rodapé (ex.: "*Juros = 7,40 / IOF = 0,79")
            if (
                preg_match('/^compra\s+data\s+descri[cç][aã]o/iu', $line) ||
                preg_match('/^descri[cç][aã]o\s+r\$\s+us\$/iu', $line) ||
                preg_match('/^\*/u', $line) ||
                preg_match('/\bjuros\s*=\s*\d/iu', $line)
            ) {
                continue;
            }

            if ($inSummarySection || ParserUtils::isSummaryLine($line)) {
                continue;
            }

            // Remove ícone da coluna "Compra" antes da data (ex.: "@", contactless, PUA ou glyph único)
            $cleanLine = preg_replace('/^(?:[^\p{L}\p{N}\s]|[\x{E000}-\x{F8FF}]|@){1,4}\s*(?=\d{2}\/\d{2}\b)/u', '', $line);
            if (!preg_match('/^\d{2}\/\d{2}(?:\/\d{2,4})?\s+/u', $cleanLine)) {
                if (preg_match('/^[A-Za-z0-9]\s+(\d{2}\/\d{2}(?:\/\d{2,4})?\s+.+)$/u', $cleanLine, $iconMatch)) {
                    $cleanLine = $iconMatch[1];
                }
            }

            $dataCompra = null;
            $rest = null;

            if (preg_match('/^(\d{2})\/(\d{2})(?:\/(\d{2,4}))?\s+(.+)$/u', $cleanLine, $m)) {
                $day = (int) $m[1];
                $month = (int) $m[2];
                $year = !empty($m[3]) ? (int) $m[3] : ParserUtils::inferYearForMonth($month, $refYear, $refMonth);
                if ($year < 100) {
                    $year += 2000;
                }

                if (!checkdate($month, $day, $year)) {
                    continue;
                }
                $dataCompra = sprintf('%04d-%02d-%02d', $year, $month, $day);
                $rest = $m[4];
            } elseif ($lastDataCompra !== null) {
                // Subitem sem data logo abaixo do lançamento pai (ex.: "TARIFA PAGAMENTOCONTAS  5,88", "IOF  1,11")
                $extracted = self::extractDescriptionAndAmount($line);
                if ($extracted === null) {
                    continue;
                }
                list($subDesc, $subAmountToken) = $extracted;
                if (
                    !preg_match('/^(?:iof|tarifa|anuidade|juros|multa|encargos|seguro|taxa|ajuste|desconto|estorno|cr[eé]dito)\b/iu', $subDesc) ||
                    ParserUtils::isSummaryLine($subDesc)
                ) {
                    continue;
                }
                $valor = ParserUtils::parseBrAmount($subAmountToken);
                if ($valor === null || abs($valor) < 0.001) {
                    continue;
                }

                $inst = ParserUtils::extractInstallment($subDesc);
                $tipo = ParserUtils::classifyType($inst['descricao_limpa'], $valor);
                $valor = ParserUtils::normalizeSign($valor, $tipo);

                $items[] = [
                    'data_compra' => $lastDataCompra,
                    'descricao' => $inst['descricao_limpa'],
                    'parcela_atual' => $inst['parcela_atual'],
                    'total_parcelas' => $inst['total_parcelas'],
                    'valor' => $valor,
                    'tipo' => $tipo,
                ];
                continue;
            } else {
                continue;
            }

            $extracted = self::extractDescriptionAndAmount($rest);
            if ($extracted === null) {
                continue;
            }

            list($rawDesc, $amountToken) = $extracted;
            if ($rawDesc === '' || ParserUtils::isSummaryLine($rawDesc)) {
                continue;
            }

            $valor = ParserUtils::parseBrAmount($amountToken);
            if ($valor === null || abs($valor) < 0.001) {
                continue;
            }

            $inst = ParserUtils::extractInstallment($rawDesc);
            if ($inst['parcela_atual'] === null && preg_match('/^(.+?)(?:\s+|(?<=[A-Za-zÀ-ÿ]))(\d{1,2})\/(\d{1,2})$/u', $inst['descricao_limpa'], $pm)) {
                $p1 = (int) $pm[2];
                $p2 = (int) $pm[3];
                if (($p1 === 1 && $p2 === 1) || ($p1 >= 1 && $p2 >= 2 && $p2 >= $p1 && $p2 <= 48)) {
                    $inst['descricao_limpa'] = trim($pm[1]);
                    $inst['parcela_atual'] = $p1;
                    $inst['total_parcelas'] = $p2;
                }
            }

            $tipo = ParserUtils::classifyType($inst['descricao_limpa'], $valor);
            $valor = ParserUtils::normalizeSign($valor, $tipo);

            $lastDataCompra = $dataCompra;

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

    /**
     * Separa descrição e token monetário em R$, tratando colunas R$ / US$ do Santander.
     *
     * @param string $rest
     * @return array{0:string, 1:string}|null
     */
    private static function extractDescriptionAndAmount($rest)
    {
        $rest = trim((string) $rest);
        if ($rest === '') {
            return null;
        }

        // Caso 1: Valor explícito em US$/USD antes do valor em R$
        if (preg_match('/^(.+?)\s+(?:US\$|USD)\s*[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}\s+([-−]?\s*(?:R\$\s*)?[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/iu', $rest, $vm)) {
            return [trim($vm[1]), $vm[2]];
        }

        // Caso 2: Duas colunas numéricas no fim da linha (ordem padrão Santander: R$ primeiro, US$ depois)
        if (preg_match('/^(.+?)\s+([-−]?\s*(?:R\$\s*)?[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)\s+([-−]?\s*(?:US\$\s*)?[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/iu', $rest, $vm)) {
            return [trim($vm[1]), $vm[2]];
        }

        // Caso 3: Valor único em R$ no fim da linha
        if (preg_match('/^(.+?)\s+([-−]?\s*(?:R\$\s*)?[-−]?\s*\d{1,3}(?:\.\d{3})*,\d{2}[-−]?)$/u', $rest, $vm)) {
            $rawDesc = preg_replace('/\s+(?:US\$|USD)\s*\d{1,3}(?:\.\d{3})*,\d{2}$/iu', '', trim($vm[1]));
            return [trim($rawDesc), $vm[2]];
        }

        return null;
    }
}
