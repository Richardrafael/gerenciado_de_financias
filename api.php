<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/src/bootstrap.php';

$status = Database::checkStatus();
if (!$status['ok']) {
    echo json_encode(['ok' => false, 'message' => 'MySQL desconectado: ' . $status['error']]);
    exit;
}

$raw = file_get_contents('php://input');
$input = json_decode((string) $raw, true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = isset($input['action']) ? (string) $input['action'] : '';
$mes = isset($input['mes']) ? (string) $input['mes'] : date('Y-m');
$bancoId = !empty($input['banco_id']) ? (int) $input['banco_id'] : null;

$pdo = Database::connect();

try {
    switch ($action) {
        case 'assign_responsible':
            $id = isset($input['id']) ? (int) $input['id'] : 0;
            $respId = isset($input['responsavel_id']) && $input['responsavel_id'] !== '' && $input['responsavel_id'] !== null
                ? (int) $input['responsavel_id']
                : null;

            $stmt = $pdo->prepare('UPDATE lancamentos SET responsavel_id = ? WHERE id = ?');
            $stmt->execute([$respId, $id]);

            $dash = FinanceService::getMonthlyDashboard($mes, $bancoId);
            echo json_encode(['ok' => true, 'summary' => $dash['summary']]);
            break;

        case 'bulk_assign':
            $ids = isset($input['ids']) && is_array($input['ids']) ? array_map('intval', $input['ids']) : [];
            $ids = array_values(array_filter($ids, function ($v) { return $v > 0; }));
            $respId = isset($input['responsavel_id']) && $input['responsavel_id'] !== '' && $input['responsavel_id'] !== null
                ? (int) $input['responsavel_id']
                : null;

            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare("UPDATE lancamentos SET responsavel_id = ? WHERE id IN ({$placeholders})");
                $params = array_merge([$respId], $ids);
                $stmt->execute($params);
            }

            $dash = FinanceService::getMonthlyDashboard($mes, $bancoId);
            echo json_encode(['ok' => true, 'summary' => $dash['summary']]);
            break;

        case 'delete_item':
            $id = isset($input['id']) ? (int) $input['id'] : 0;
            $stmt = $pdo->prepare('DELETE FROM lancamentos WHERE id = ?');
            $stmt->execute([$id]);

            $dash = FinanceService::getMonthlyDashboard($mes, $bancoId);
            echo json_encode(['ok' => true, 'summary' => $dash['summary']]);
            break;

        case 'add_rule':
            $padrao = isset($input['padrao']) ? trim((string) $input['padrao']) : '';
            $respId = isset($input['responsavel_id']) ? (int) $input['responsavel_id'] : 0;
            if ($padrao === '' || $respId <= 0) {
                echo json_encode(['ok' => false, 'message' => 'Informe um texto e um responsável válidos.']);
                exit;
            }
            $stmt = $pdo->prepare(
                'INSERT INTO regras_responsavel (padrao, responsavel_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE responsavel_id = VALUES(responsavel_id)'
            );
            $stmt->execute([$padrao, $respId]);
            echo json_encode(['ok' => true]);
            break;

        default:
            echo json_encode(['ok' => false, 'message' => 'Ação desconhecida.']);
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
