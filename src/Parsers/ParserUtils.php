<?php

class ParserUtils
{
    /**
     * Converte valores monetários brasileiros/mistos para float.
     * Exemplos: "1.234,56" -> 1234.56 | "-R$ 45,90" -> -45.90 | "45,90-" -> -45.90
     *
     * @param string $str
     * @return float|null
     */
    public static function parseBrAmount($str)
    {
        $s = trim((string) $str);
        if ($s === '') {
            return null;
        }

        $isNegative = false;
        if (preg_match('/^\s*[-−]/u', $s) || preg_match('/[-−]\s*$/u', $s) || preg_match('/R\$\s*[-−]/iu', $s)) {
            $isNegative = true;
        }

        $clean = preg_replace('/[^0-9.,]/', '', $s);
        if ($clean === '' || $clean === null) {
            return null;
        }

        // Formato brasileiro com vírgula decimal: 1.234,56 ou 45,90
        if (strpos($clean, ',') !== false) {
            $clean = str_replace('.', '', $clean);
            $clean = str_replace(',', '.', $clean);
        } elseif (substr_count($clean, '.') > 1) {
            // Múltiplos pontos sem vírgula: separador de milhar
            $clean = str_replace('.', '', $clean);
        }

        if (!is_numeric($clean)) {
            return null;
        }

        $val = (float) $clean;
        return $isNegative ? -abs($val) : $val;
    }

    /**
     * Mapeia mês em português (abreviado ou completo, sem depender de acento) para 1..12.
     *
     * @param string $abbr
     * @return int|null
     */
    public static function parsePtMonth($abbr)
    {
        $s = mb_strtolower(trim((string) $abbr), 'UTF-8');
        $s = str_replace(['.', ',', 'ç'], ['', '', 'c'], $s);
        $s = strtr($s, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u',
        ]);

        $map = [
            'jan' => 1, 'janeiro' => 1,
            'fev' => 2, 'fevereiro' => 2,
            'mar' => 3, 'marco' => 3,
            'abr' => 4, 'abril' => 4,
            'mai' => 5, 'maio' => 5,
            'jun' => 6, 'junho' => 6,
            'jul' => 7, 'julho' => 7,
            'ago' => 8, 'agosto' => 8,
            'set' => 9, 'setembro' => 9,
            'out' => 10, 'outubro' => 10,
            'nov' => 11, 'novembro' => 11,
            'dez' => 12, 'dezembro' => 12,
        ];

        if (isset($map[$s])) {
            return $map[$s];
        }

        $short = substr($s, 0, 3);
        return isset($map[$short]) ? $map[$short] : null;
    }

    /**
     * Infere o ano de uma compra sem ano explícito com base no mês de referência da fatura.
     * Ex.: compra em dezembro (12) numa fatura de janeiro/2026 (2026-01) -> 2025.
     *
     * @param int $txMonth
     * @param int $refYear
     * @param int $refMonth
     * @return int
     */
    public static function inferYearForMonth($txMonth, $refYear, $refMonth)
    {
        if ($txMonth > $refMonth && ($txMonth - $refMonth) >= 6) {
            return $refYear - 1;
        }
        if ($txMonth < $refMonth && ($refMonth - $txMonth) >= 10) {
            return $refYear + 1;
        }
        return $refYear;
    }

    /**
     * Extrai parcela da descrição (ex.: "Parcela 2/6", "PARC 02/06", "(2/6)", "LOJA X 02/06").
     *
     * @param string $desc
     * @return array{descricao_limpa:string, parcela_atual:?int, total_parcelas:?int}
     */
    public static function extractInstallment($desc)
    {
        $desc = trim(preg_replace('/\s+/', ' ', (string) $desc));
        $parcelaAtual = null;
        $totalParcelas = null;

        // Padrões explícitos: "Parcela 2/6", "Parcela 02 de 06", "Parc. 2/6"
        if (preg_match('/\b(?:parcela|parc\.?)\s*(\d{1,2})\s*(?:\/|de)\s*(\d{1,2})\b/iu', $desc, $m)) {
            $p1 = (int) $m[1];
            $p2 = (int) $m[2];
            if ($p1 >= 1 && $p2 >= $p1 && $p2 <= 60) {
                $parcelaAtual = $p1;
                $totalParcelas = $p2;
                $desc = trim(preg_replace('/[-–\s]*\b(?:parcela|parc\.?)\s*\d{1,2}\s*(?:\/|de)\s*\d{1,2}\b/iu', '', $desc, 1));
            }
        } elseif (preg_match('/(?:\s|^)[\(\[]?\b(\d{1,2})\/(\d{1,2})\b[\)\]]?(?:\s|$)/', $desc, $m)) {
            $p1 = (int) $m[1];
            $p2 = (int) $m[2];
            // Evita confundir datas tipo 12/11 (p1 > p2) ou dias do mês
            if ($p1 >= 1 && $p2 >= 2 && $p2 >= $p1 && $p2 <= 48) {
                $parcelaAtual = $p1;
                $totalParcelas = $p2;
                $desc = trim(str_replace($m[0], ' ', $desc));
            }
        }

        $desc = trim(preg_replace('/\s+/', ' ', $desc), " -–\t");

        return [
            'descricao_limpa' => $desc !== '' ? $desc : 'Compra no cartão',
            'parcela_atual' => $parcelaAtual,
            'total_parcelas' => $totalParcelas,
        ];
    }

    /**
     * Classifica o tipo do lançamento: 'compra', 'estorno' ou 'pagamento'.
     *
     * @param string $desc
     * @param float $valor
     * @return string
     */
    public static function classifyType($desc, $valor)
    {
        $lower = mb_strtolower((string) $desc, 'UTF-8');
        $norm = strtr($lower, [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ç' => 'c',
        ]);

        $pagamentoKeywords = [
            'pagamento recebido',
            'pagamento em ',
            'pagamento de fatura',
            'pagamento fatura',
            'pagamento efetuado',
            'pagto fatura',
            'pagto de fatura',
            'deb. automatico fatura',
            'debito automatico fatura',
            'pagamento da fatura',
        ];

        foreach ($pagamentoKeywords as $kw) {
            if (strpos($norm, $kw) !== false) {
                return 'pagamento';
            }
        }

        $estornoKeywords = [
            'estorno',
            'credito de ',
            'credito em fatura',
            'cashback',
            'desconto na fatura',
            'devolucao',
            'reembolso',
            'ajuste a credito',
        ];

        foreach ($estornoKeywords as $kw) {
            if (strpos($norm, $kw) !== false) {
                return 'estorno';
            }
        }

        if ($valor < 0) {
            return 'estorno';
        }

        return 'compra';
    }

    /**
     * Padroniza o sinal do valor conforme o tipo.
     *
     * @param float $valor
     * @param string $tipo
     * @return float
     */
    public static function normalizeSign($valor, $tipo)
    {
        if ($tipo === 'estorno' || $tipo === 'pagamento') {
            return -abs((float) $valor);
        }
        return abs((float) $valor);
    }

    /**
     * Detecta o banco provável pelo texto extraído do PDF.
     *
     * @param string $text
     * @return string
     */
    public static function detectBank($text)
    {
        $lower = mb_strtolower((string) $text, 'UTF-8');

        if (
            strpos($lower, 'nu pagamentos') !== false ||
            strpos($lower, 'nubank') !== false ||
            strpos($lower, 'roxinho') !== false ||
            strpos($lower, 'nu financeira') !== false
        ) {
            return 'nubank';
        }

        if (
            strpos($lower, 'banco inter') !== false ||
            strpos($lower, 'intermedium') !== false ||
            strpos($lower, 'inter.co') !== false ||
            strpos($lower, 'inter s.a') !== false ||
            strpos($lower, 'fatura cartão inter') !== false ||
            strpos($lower, 'fatura cartao inter') !== false
        ) {
            return 'inter';
        }

        if (
            strpos($lower, 'santander') !== false ||
            strpos($lower, 'app way') !== false ||
            strpos($lower, 'santander way') !== false ||
            strpos($lower, 'esfera') !== false ||
            (
                strpos($lower, 'detalhamento da fatura') !== false &&
                (
                    strpos($lower, 'pagamento e demais cr') !== false ||
                    strpos($lower, 'saldo desta fatura') !== false ||
                    strpos($lower, 'obrigações futuras') !== false ||
                    strpos($lower, 'obrigacoes futuras') !== false
                )
            )
        ) {
            return 'santander';
        }

        return 'generic';
    }

    /**
     * Tenta identificar mês de referência (YYYY-MM) e data de vencimento (YYYY-MM-DD) no texto.
     *
     * @param string $text
     * @return array{mes_referencia:string, data_vencimento:?string}
     */
    public static function detectReferenceMonth($text)
    {
        $dataVencimento = null;
        $mesReferencia = date('Y-m');

        // Procura "Vencimento: DD/MM/YYYY" ou "Vence em DD MMM YYYY"
        if (preg_match('/vencimento[^\d\n]{0,20}(\d{2})\/(\d{2})\/(\d{4})/iu', $text, $m)) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                $dataVencimento = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                $mesReferencia = sprintf('%04d-%02d', $y, $mo);
                return ['mes_referencia' => $mesReferencia, 'data_vencimento' => $dataVencimento];
            }
        }

        if (preg_match('/venc(?:imento|e em)[^\d\n]{0,20}(\d{1,2})\s+(?:de\s+)?([A-Za-zçÇáéíóúãõêâ]{3,10})\s*(?:de\s+)?(\d{4})?/iu', $text, $m)) {
            $d = (int) $m[1];
            $mo = self::parsePtMonth($m[2]);
            $y = !empty($m[3]) ? (int) $m[3] : (int) date('Y');
            if ($mo !== null && checkdate($mo, $d, $y)) {
                $dataVencimento = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                $mesReferencia = sprintf('%04d-%02d', $y, $mo);
                return ['mes_referencia' => $mesReferencia, 'data_vencimento' => $dataVencimento];
            }
        }

        // Procura "Fatura de Outubro/2025" ou "Fatura de OUT/2025"
        if (preg_match('/fatura\s+(?:de\s+)?([A-Za-zçÇáéíóúãõêâ]{3,12})\s*[\/\sde]+\s*(\d{4})/iu', $text, $m)) {
            $mo = self::parsePtMonth($m[1]);
            $y = (int) $m[2];
            if ($mo !== null && $y >= 2000 && $y <= 2100) {
                $mesReferencia = sprintf('%04d-%02d', $y, $mo);
            }
        } elseif (preg_match('/\b(\d{2})\/(\d{2})\/(\d{4})\b/', $text, $m)) {
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if ($mo >= 1 && $mo <= 12 && $y >= 2000 && $y <= 2100) {
                $mesReferencia = sprintf('%04d-%02d', $y, $mo);
            }
        }

        return [
            'mes_referencia' => $mesReferencia,
            'data_vencimento' => $dataVencimento,
        ];
    }

    /**
     * Tenta identificar o valor total exibido na fatura em PDF para conferência.
     *
     * @param string $text
     * @return float|null
     */
    public static function detectPdfTotal($text)
    {
        $patterns = [
            '/(?:total\s+da\s+fatura|valor\s+total\s+da\s+fatura|total\s+a\s+pagar|valor\s+desta\s+fatura|fatura\s+atual|saldo\s+desta\s+fatura|total\s+desta\s+fatura)[^\d\n]{0,30}R?\$?\s*(\d{1,3}(?:\.\d{3})*,\d{2})/iu',
            '/(?:valor\s+total)[^\d\n]{0,20}R\$\s*(\d{1,3}(?:\.\d{3})*,\d{2})/iu',
        ];

        foreach ($patterns as $pat) {
            if (preg_match($pat, $text, $m)) {
                $val = self::parseBrAmount($m[1]);
                if ($val !== null && $val > 0) {
                    return $val;
                }
            }
        }

        return null;
    }

    /**
     * Verifica se uma linha parece cabeçalho/resumo e não uma transação individual.
     *
     * @param string $line
     * @return bool
     */
    public static function isSummaryLine($line)
    {
        $lower = mb_strtolower(trim((string) $line), 'UTF-8');
        $skipKeywords = [
            'saldo anterior',
            'saldo da fatura anterior',
            'total de compras',
            'total dos lançamentos',
            'total dos lancamentos',
            'total da fatura',
            'total a pagar',
            'pagamento mínimo',
            'pagamento minimo',
            'limite total',
            'limite disponível',
            'limite disponivel',
            'crédito rotativo',
            'credito rotativo',
            'encargos financeiros',
            'resumo da fatura',
            'subtotal',
            'fatura fechada em',
            'melhor dia de compra',
            'emissão da fatura',
            'emissao da fatura',
            'saldo desta fatura',
            'total despesas/débitos',
            'total despesas/debitos',
            'total de pagamentos',
            'total de créditos',
            'total de creditos',
            'total de encargos',
            'saldo total consolidado',
            'compras parceladas com e sem juros',
            'pagamento e demais créditos',
            'pagamento e demais creditos',
        ];

        if (preg_match('/^valor\s+total\b/iu', $lower)) {
            return true;
        }

        foreach ($skipKeywords as $kw) {
            if (strpos($lower, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extrai refYear e refMonth de 'YYYY-MM'.
     *
     * @param string $mesReferencia
     * @return array{0:int, 1:int}
     */
    public static function splitRefMonth($mesReferencia)
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', (string) $mesReferencia, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }
        return [(int) date('Y'), (int) date('n')];
    }
}
