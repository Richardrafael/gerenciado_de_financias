<?php
require_once __DIR__ . '/src/bootstrap.php';

$dbStatus = Database::checkStatus();
if (!$dbStatus['ok']) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'MySQL desconectado: ' . $dbStatus['error'];
    exit;
}

$availableMonths = FinanceService::getAvailableMonths();
$defaultMes = !empty($availableMonths) ? $availableMonths[0] : date('Y-m');
$mes = isset($_GET['mes']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mes']) ? $_GET['mes'] : $defaultMes;
$bancoFilter = isset($_GET['banco_id']) && $_GET['banco_id'] !== '' ? (int) $_GET['banco_id'] : null;

$respFilter = isset($_GET['resp']) ? trim((string) $_GET['resp']) : '';
if ($respFilter !== '' && $respFilter !== 'pending' && $respFilter !== 'pagamento' && $respFilter !== 'shared' && !(ctype_digit($respFilter) && (int) $respFilter > 0)) {
    $respFilter = '';
}

$sortFilter = isset($_GET['sort']) ? trim((string) $_GET['sort']) : '';
if (!in_array($sortFilter, ['', 'valor_desc', 'valor_asc'], true)) {
    $sortFilter = '';
}

$searchQuery = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

$dash = FinanceService::getMonthlyDashboard($mes, $bancoFilter);
$rows = $dash['rows'];
$bancos = $dash['bancos'];
$responsaveis = $dash['responsaveis'];

$filteredRows = [];
foreach ($rows as $row) {
    $tipo = isset($row['tipo']) ? (string) $row['tipo'] : 'compra';
    $isPagamento = ($tipo === 'pagamento');
    $isPending = (!$isPagamento && empty($row['responsavel_id']));

    if ($searchQuery !== '' && mb_stripos((string) $row['descricao'], $searchQuery, 0, 'UTF-8') === false) {
        continue;
    }

    if ($respFilter === 'pending') {
        if (!$isPending) {
            continue;
        }
    } elseif ($respFilter === 'pagamento') {
        if (!$isPagamento) {
            continue;
        }
    } elseif ($respFilter === 'shared') {
        if ((isset($row['responsavel_tipo']) ? (string) $row['responsavel_tipo'] : '') !== 'compartilhado') {
            continue;
        }
    } elseif ($respFilter !== '') {
        if ((string) (!empty($row['responsavel_id']) ? (int) $row['responsavel_id'] : '') !== $respFilter) {
            continue;
        }
    }

    $filteredRows[] = $row;
}

if ($sortFilter === 'valor_desc' || $sortFilter === 'valor_asc') {
    usort($filteredRows, function ($a, $b) use ($sortFilter) {
        $va = (float) $a['valor'];
        $vb = (float) $b['valor'];
        if (abs($va - $vb) < 0.0001) {
            return 0;
        }
        return $sortFilter === 'valor_desc' ? ($vb <=> $va) : ($va <=> $vb);
    });
}

$bankSlug = '';
$filterParts = [];
if ($bancoFilter !== null) {
    foreach ($bancos as $b) {
        if ((int) $b['id'] === $bancoFilter) {
            $bankSlug = preg_replace('/[^a-z0-9_-]/i', '', (string) $b['slug']);
            $filterParts[] = 'Banco: ' . $b['nome'];
            break;
        }
    }
}
if ($respFilter === 'pending') {
    $filterParts[] = 'Responsável: Pendentes';
} elseif ($respFilter === 'pagamento') {
    $filterParts[] = 'Tipo: Pagamentos';
} elseif ($respFilter === 'shared') {
    $filterParts[] = 'Responsável: Todos compartilhados';
} elseif ($respFilter !== '') {
    foreach ($responsaveis as $r) {
        if ((string) ((int) $r['id']) === $respFilter) {
            $filterParts[] = 'Responsável: ' . $r['nome'];
            break;
        }
    }
}
if ($searchQuery !== '') {
    $filterParts[] = 'Busca: "' . $searchQuery . '"';
}
if ($sortFilter === 'valor_desc') {
    $filterParts[] = 'Ordem: Maior valor';
} elseif ($sortFilter === 'valor_asc') {
    $filterParts[] = 'Ordem: Menor valor';
}

try {
    $binary = XlsxExporter::buildMonthlyReport($mes, $dash, $filteredRows, [
        'resp_filter' => $respFilter,
        'filter_label' => implode(' | ', $filterParts),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Erro ao gerar arquivo Excel: ' . $e->getMessage();
    exit;
}

$filename = 'faturas_' . $mes . ($bankSlug !== '' ? '_' . $bankSlug : '') . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($binary));
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: public');

echo $binary;
exit;
