<?php

class CsvOfxParser
{
    /**
     * Faz parsing de arquivos CSV (Nubank / padrão BR ;) ou OFX.
     *
     * @param string $filePath
     * @param string $ext
     * @return array
     */
    public static function parse($filePath, $ext)
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            return ['ok' => false, 'message' => 'Não foi possível ler o arquivo enviado.'];
        }

        // Remove BOM UTF-8 se presente
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (strtolower($ext) === 'ofx') {
            return self::parseOfx($content);
        }

        return self::parseCsv($content);
    }

    /**
     * @param string $content
     * @return array
     */
    private static function parseCsv($content)
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($content));
        if (!$lines || count($lines) < 2) {
            return ['ok' => false, 'message' => 'CSV vazio ou sem lançamentos.'];
        }

        $firstLine = $lines[0];
        $delimiter = (substr_count($firstLine, ';') >= substr_count($firstLine, ',')) ? ';' : ',';

        $header = str_getcsv($firstLine, $delimiter);
        $headerLower = array_map(function ($h) {
            return mb_strtolower(trim((string) $h), 'UTF-8');
        }, $header);

        $dateIdx = self::findColumn($headerLower, ['date', 'data', 'dt']);
        $descIdx = self::findColumn($headerLower, ['title', 'descricao', 'descrição', 'historico', 'histórico', 'estabelecimento', 'memo']);
        $amtIdx = self::findColumn($headerLower, ['amount', 'valor', 'value']);

        // Fallback posicional se não houver cabeçalho padrão
        $startRow = 1;
        if ($dateIdx === null || $descIdx === null || $amtIdx === null) {
            $cols = count($header);
            if ($cols >= 4) {
                $dateIdx = 0;
                $descIdx = 2;
                $amtIdx = 3;
            } else {
                $dateIdx = 0;
                $descIdx = 1;
                $amtIdx = 2;
            }
            if (!preg_match('/^\d{2,4}[-\/]\d{2}[-\/]\d{2,4}$/', trim((string) $header[0]))) {
                $startRow = 1;
            } else {
                $startRow = 0;
            }
        }

        $items = [];
        $dates = [];

        for ($i = $startRow; $i < count($lines); $i++) {
            $rawLine = trim($lines[$i]);
            if ($rawLine === '') {
                continue;
            }
            $row = str_getcsv($rawLine, $delimiter);
            if (!isset($row[$dateIdx], $row[$descIdx], $row[$amtIdx])) {
                continue;
            }

            $dataCompra = self::normalizeDate($row[$dateIdx]);
            $rawDesc = trim((string) $row[$descIdx]);
            $rawAmt = trim((string) $row[$amtIdx]);

            if ($rawDesc === '' || $rawAmt === '') {
                continue;
            }

            $valor = self::parseCsvAmount($rawAmt);
            if ($valor === null || abs($valor) < 0.001) {
                continue;
            }

            if ($dataCompra !== null) {
                $dates[] = $dataCompra;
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

        $mesReferencia = self::guessRefMonthFromDates($dates);
        $bancoSlug = ($delimiter === ',' && in_array('title', $headerLower, true)) ? 'nubank' : 'generic';

        return [
            'ok' => true,
            'banco_slug' => $bancoSlug,
            'mes_referencia' => $mesReferencia,
            'data_vencimento' => null,
            'valor_total_pdf' => null,
            'itens' => $items,
            'raw_text' => $content,
            'parser_used' => 'csv',
        ];
    }

    /**
     * @param string $content
     * @return array
     */
    private static function parseOfx($content)
    {
        // Converte ISO-8859-1 para UTF-8 se necessário
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'ISO-8859-1');
        }

        preg_match_all('/<STMTTRN>(.*?)<\/STMTTRN>/is', $content, $matches);
        $blocks = isset($matches[1]) ? $matches[1] : [];

        $items = [];
        $dates = [];

        foreach ($blocks as $block) {
            $dtRaw = self::extractOfxTag($block, 'DTPOSTED');
            $amtRaw = self::extractOfxTag($block, 'TRNAMT');
            $memo = self::extractOfxTag($block, 'MEMO');
            $name = self::extractOfxTag($block, 'NAME');

            $rawDesc = trim($memo !== '' ? $memo : $name);
            if ($rawDesc === '' || $amtRaw === '') {
                continue;
            }

            $dataCompra = null;
            if (preg_match('/^(\d{4})(\d{2})(\d{2})/', $dtRaw, $dm)) {
                $dataCompra = $dm[1] . '-' . $dm[2] . '-' . $dm[3];
                $dates[] = $dataCompra;
            }

            $valor = self::parseCsvAmount($amtRaw);
            if ($valor === null || abs($valor) < 0.001) {
                continue;
            }

            // Em OFX de cartão de crédito Nubank/bancos, compras costumam vir negativas e pagamentos positivos
            // Se quase todos os itens são negativos e a descrição não é pagamento/estorno, inverte a convenção
            $inst = ParserUtils::extractInstallment($rawDesc);
            $tipo = ParserUtils::classifyType($inst['descricao_limpa'], $valor);

            // Em OFX, se o valor veio negativo para compra normal (ex: Nubank OFX), trata como compra positiva
            if ($tipo === 'estorno' && strpos(mb_strtolower($inst['descricao_limpa'], 'UTF-8'), 'estorno') === false && $valor < 0) {
                $tipo = 'compra';
                $valor = abs($valor);
            } else {
                $valor = ParserUtils::normalizeSign($valor, $tipo);
            }

            $items[] = [
                'data_compra' => $dataCompra,
                'descricao' => $inst['descricao_limpa'],
                'parcela_atual' => $inst['parcela_atual'],
                'total_parcelas' => $inst['total_parcelas'],
                'valor' => $valor,
                'tipo' => $tipo,
            ];
        }

        $bancoSlug = ParserUtils::detectBank($content);
        $mesReferencia = self::guessRefMonthFromDates($dates);

        return [
            'ok' => true,
            'banco_slug' => $bancoSlug,
            'mes_referencia' => $mesReferencia,
            'data_vencimento' => null,
            'valor_total_pdf' => null,
            'itens' => $items,
            'raw_text' => $content,
            'parser_used' => 'ofx',
        ];
    }

    private static function extractOfxTag($block, $tag)
    {
        if (preg_match('/<' . preg_quote($tag, '/') . '>([^<\r\n]+)/i', $block, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    private static function findColumn(array $headers, array $candidates)
    {
        foreach ($headers as $idx => $h) {
            foreach ($candidates as $cand) {
                if ($h === $cand || strpos($h, $cand) !== false) {
                    return $idx;
                }
            }
        }
        return null;
    }

    private static function normalizeDate($str)
    {
        $s = trim((string) $str);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $s, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        return null;
    }

    private static function parseCsvAmount($str)
    {
        $s = trim((string) $str);
        if (strpos($s, ',') !== false) {
            return ParserUtils::parseBrAmount($s);
        }
        $clean = preg_replace('/[^0-9.\-]/', '', $s);
        return is_numeric($clean) ? (float) $clean : null;
    }

    private static function guessRefMonthFromDates(array $dates)
    {
        if (empty($dates)) {
            return date('Y-m');
        }
        sort($dates);
        $last = end($dates);
        return substr($last, 0, 7);
    }
}
