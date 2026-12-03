<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/layout.php';

$dbStatus = Database::checkStatus();
renderHeader('Faturas Importadas', 'faturas');

if (!$dbStatus['ok']) {
    ?>
    <div class="page-header">
      <div>
        <h1 class="page-title">Faturas Importadas</h1>
      </div>
      <a href="importar.php" class="btn btn-primary">+ Importar Fatura</a>
    </div>
    <?php
    renderMysqlOfflineCard((string) $dbStatus['error']);
    renderFooter();
    exit;
}

$msg = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $delId = (int) $_POST['delete_id'];
    if ($delId > 0) {
        FinanceService::deleteFatura($delId);
        $msg = 'Fatura #' . $delId . ' e seus lançamentos foram excluídos.';
    }
}

$faturas = FinanceService::listFaturas();
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Faturas Importadas</h1>
    <p class="page-subtitle">Histórico de PDFs/CSVs gravados no MySQL. Excluir uma fatura remove todos os lançamentos dela.</p>
  </div>
  <a href="importar.php" class="btn btn-primary">+ Importar Fatura</a>
</div>

<?php if ($msg !== null): ?>
  <div class="alert alert-success"><?php echo h($msg); ?></div>
<?php endif; ?>

<div class="card">
  <?php if (empty($faturas)): ?>
    <div class="alert alert-info" style="margin-bottom:0;">
      Nenhuma fatura importada ainda. <a href="importar.php">Importe sua primeira fatura aqui</a>.
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Banco</th>
            <th>Mês Ref.</th>
            <th>Vencimento</th>
            <th>Arquivo</th>
            <th class="text-right">Itens</th>
            <th class="text-right">Pendentes</th>
            <th class="text-right">Total Lançado</th>
            <th class="text-right">Total PDF</th>
            <th class="text-right">Ações</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($faturas as $f): ?>
            <tr>
              <td>#<?php echo (int) $f['id']; ?></td>
              <td>
                <span class="badge" style="background:<?php echo h($f['banco_cor']); ?>;">
                  <?php echo h($f['banco_nome']); ?>
                </span>
              </td>
              <td><strong><?php echo h($f['mes_referencia']); ?></strong></td>
              <td><?php echo h(brDate($f['data_vencimento'])); ?></td>
              <td><?php echo h($f['arquivo_nome']); ?></td>
              <td class="text-right"><?php echo (int) $f['qtd_itens']; ?></td>
              <td class="text-right">
                <?php if ((int) $f['qtd_pendentes'] > 0): ?>
                  <span class="badge badge-warning"><?php echo (int) $f['qtd_pendentes']; ?></span>
                <?php else: ?>
                  <span class="text-muted">0</span>
                <?php endif; ?>
              </td>
              <td class="text-right"><strong><?php echo h(brl($f['total_lancado'])); ?></strong></td>
              <td class="text-right">
                <?php echo $f['valor_total_pdf'] !== null ? h(brl($f['valor_total_pdf'])) : '<span class="text-muted">-</span>'; ?>
              </td>
              <td class="text-right" style="white-space:nowrap;">
                <a href="index.php?mes=<?php echo h($f['mes_referencia']); ?>&banco_id=<?php echo (int) $f['banco_id']; ?>" class="btn btn-sm btn-outline">
                  Ver itens
                </a>
                <a href="exportar.php?mes=<?php echo h($f['mes_referencia']); ?>&banco_id=<?php echo (int) $f['banco_id']; ?>" class="btn btn-sm btn-outline">
                  Excel
                </a>
                <form method="post" action="faturas.php" style="display:inline;" onsubmit="return confirm('Excluir esta fatura e todos os seus lançamentos?');">
                  <input type="hidden" name="delete_id" value="<?php echo (int) $f['id']; ?>">
                  <button type="submit" class="btn btn-sm btn-danger">Excluir</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php renderFooter(); ?>
