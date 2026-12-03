<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/layout.php';

$dbStatus = Database::checkStatus();

$manualError = null;
if ($dbStatus['ok'] && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_manual') {
    $manualRes = FinanceService::addManualLancamento([
        'banco_id' => isset($_POST['banco_id']) ? (int) $_POST['banco_id'] : 0,
        'mes_referencia' => isset($_POST['mes_referencia']) ? trim((string) $_POST['mes_referencia']) : '',
        'data_compra' => isset($_POST['data_compra']) ? trim((string) $_POST['data_compra']) : '',
        'descricao' => isset($_POST['descricao']) ? trim((string) $_POST['descricao']) : '',
        'parcela_atual' => isset($_POST['parcela_atual']) ? $_POST['parcela_atual'] : '',
        'total_parcelas' => isset($_POST['total_parcelas']) ? $_POST['total_parcelas'] : '',
        'tipo' => isset($_POST['tipo']) ? (string) $_POST['tipo'] : 'compra',
        'valor' => isset($_POST['valor']) ? $_POST['valor'] : '',
        'responsavel_id' => isset($_POST['responsavel_id']) ? $_POST['responsavel_id'] : '',
    ]);

    if (!empty($manualRes['ok'])) {
        $redirMes = isset($_POST['mes_referencia']) && preg_match('/^\d{4}-\d{2}$/', (string) $_POST['mes_referencia'])
            ? (string) $_POST['mes_referencia']
            : date('Y-m');
        $redirBanco = isset($_POST['redirect_banco_id']) && $_POST['redirect_banco_id'] !== ''
            ? '&banco_id=' . (int) $_POST['redirect_banco_id']
            : '';
        header('Location: index.php?mes=' . urlencode($redirMes) . $redirBanco . '&manual_added=1');
        exit;
    }
    $manualError = isset($manualRes['message']) ? $manualRes['message'] : 'Erro ao salvar lançamento manual.';
}

renderHeader('Resumo Mensal', 'dashboard');

if (!$dbStatus['ok']) {
    ?>
    <div class="page-header">
      <div>
        <h1 class="page-title">Resumo Mensal de Faturas</h1>
        <p class="page-subtitle">Divisão de gastos por pessoa e por banco (Inter, Nubank e Santander)</p>
      </div>
      <a href="importar.php" class="btn btn-primary">+ Importar Fatura</a>
    </div>
    <?php
    renderMysqlOfflineCard((string) $dbStatus['error']);
    renderFooter();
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

$dash = FinanceService::getMonthlyDashboard($mes, $bancoFilter);
$summary = $dash['summary'];
$rows = $dash['rows'];
$responsaveis = $dash['responsaveis'];
$bancos = $dash['bancos'];
$byBank = $dash['by_bank'];

$sharedIdsList = [];
foreach ($responsaveis as $resp) {
    if (isset($resp['tipo']) && $resp['tipo'] === 'compartilhado') {
        $sharedIdsList[] = (int) $resp['id'];
    }
}
$sharedQuickResp = '';
if (count($sharedIdsList) > 1) {
    $sharedQuickResp = 'shared';
} elseif (count($sharedIdsList) === 1) {
    $sharedQuickResp = (string) $sharedIdsList[0];
}
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Resumo Mensal (<?php echo h($mes); ?>)</h1>
    <p class="page-subtitle">Marque com 1 clique quem é o responsável por cada compra.</p>
  </div>
  <div class="filters-bar">
    <form method="get" action="index.php" class="filters-bar">
      <input type="hidden" name="resp" id="top-filter-resp" value="<?php echo h($respFilter); ?>">
      <input type="hidden" name="sort" id="top-filter-sort" value="<?php echo h($sortFilter); ?>">
      <input type="month" name="mes" value="<?php echo h($mes); ?>" onchange="this.form.submit()">
      <select name="banco_id" onchange="this.form.submit()">
        <option value="">Todos os bancos</option>
        <?php foreach ($bancos as $b): ?>
          <option value="<?php echo (int) $b['id']; ?>" <?php echo $bancoFilter === (int) $b['id'] ? 'selected' : ''; ?>>
            <?php echo h($b['nome']); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </form>
    <?php
      $exportParams = ['mes' => $mes];
      if ($bancoFilter !== null) {
          $exportParams['banco_id'] = $bancoFilter;
      }
      if ($respFilter !== '') {
          $exportParams['resp'] = $respFilter;
      }
      if ($sortFilter !== '') {
          $exportParams['sort'] = $sortFilter;
      }
    ?>
    <a href="exportar.php?<?php echo h(http_build_query($exportParams)); ?>" id="btn-export-excel" class="btn btn-outline">Exportar Excel</a>
    <button type="button" id="btn-toggle-manual" class="btn btn-outline">+ Lançamento Manual</button>
    <a href="importar.php" class="btn btn-primary">+ Importar Fatura</a>
  </div>
</div>

<?php if (!empty($_GET['imported'])): ?>
  <div class="alert alert-success">
    Fatura importada e salva no MySQL com sucesso!
    <?php if (isset($_GET['count'])): ?>
      <strong><?php echo (int) $_GET['count']; ?></strong> lançamento(s) inserido(s).
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!empty($_GET['manual_added'])): ?>
  <div class="alert alert-success">
    Lançamento manual salvo com sucesso!
  </div>
<?php endif; ?>

<?php if ($manualError !== null): ?>
  <div class="alert alert-danger"><?php echo h($manualError); ?></div>
<?php endif; ?>

<div class="card" id="manual-entry-card" style="display:<?php echo $manualError !== null ? 'block' : 'none'; ?>;">
  <div class="page-header" style="margin-bottom:14px;">
    <h2 class="card-title" style="margin:0;">Novo Lançamento Manual</h2>
    <button type="button" id="btn-cancel-manual" class="btn btn-sm btn-outline">Fechar</button>
  </div>
  <form method="post" action="index.php?mes=<?php echo h($mes); ?><?php echo $bancoFilter ? '&banco_id=' . (int) $bancoFilter : ''; ?>">
    <input type="hidden" name="action" value="add_manual">
    <input type="hidden" name="redirect_banco_id" value="<?php echo $bancoFilter ? (int) $bancoFilter : ''; ?>">
    <div class="form-grid">
      <div class="form-group">
        <label for="manual_banco_id">Banco</label>
        <select id="manual_banco_id" name="banco_id" required>
          <?php
            $postBanco = isset($_POST['banco_id']) ? (int) $_POST['banco_id'] : ($bancoFilter ? (int) $bancoFilter : 0);
            foreach ($bancos as $b):
              $sel = ($postBanco > 0) ? ((int) $b['id'] === $postBanco) : false;
          ?>
            <option value="<?php echo (int) $b['id']; ?>" <?php echo $sel ? 'selected' : ''; ?>>
              <?php echo h($b['nome']); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label for="manual_mes">Mês da Fatura</label>
        <input type="month" id="manual_mes" name="mes_referencia" value="<?php echo h(isset($_POST['mes_referencia']) ? (string) $_POST['mes_referencia'] : $mes); ?>" required>
      </div>
      <div class="form-group">
        <label for="manual_data">Data da Compra</label>
        <input type="date" id="manual_data" name="data_compra" value="<?php echo h(isset($_POST['data_compra']) ? (string) $_POST['data_compra'] : date('Y-m-d')); ?>">
      </div>
      <div class="form-group">
        <label for="manual_desc">Descrição</label>
        <input type="text" id="manual_desc" name="descricao" required value="<?php echo h(isset($_POST['descricao']) ? (string) $_POST['descricao'] : ''); ?>" placeholder="Ex: SUPERMERCADO, UBER, FARMACIA">
      </div>
      <div class="form-group">
        <label for="manual_valor">Valor (R$)</label>
        <input type="number" step="0.01" min="0.01" id="manual_valor" name="valor" required value="<?php echo h(isset($_POST['valor']) ? (string) $_POST['valor'] : ''); ?>" placeholder="0.00">
      </div>
      <div class="form-group">
        <label for="manual_tipo">Tipo</label>
        <?php $postTipo = isset($_POST['tipo']) ? (string) $_POST['tipo'] : 'compra'; ?>
        <select id="manual_tipo" name="tipo">
          <option value="compra" <?php echo $postTipo === 'compra' ? 'selected' : ''; ?>>Compra</option>
          <option value="estorno" <?php echo $postTipo === 'estorno' ? 'selected' : ''; ?>>Estorno</option>
          <option value="pagamento" <?php echo $postTipo === 'pagamento' ? 'selected' : ''; ?>>Pagamento</option>
        </select>
      </div>
      <div class="form-group">
        <label>Parcela (opcional)</label>
        <div style="display:flex;align-items:center;gap:6px;">
          <input type="number" name="parcela_atual" min="1" placeholder="P" value="<?php echo h(isset($_POST['parcela_atual']) ? (string) $_POST['parcela_atual'] : ''); ?>" style="width:76px;">
          <span>/</span>
          <input type="number" name="total_parcelas" min="1" placeholder="Tot" value="<?php echo h(isset($_POST['total_parcelas']) ? (string) $_POST['total_parcelas'] : ''); ?>" style="width:76px;">
        </div>
      </div>
      <div class="form-group">
        <label for="manual_resp">Responsável</label>
        <?php $postResp = isset($_POST['responsavel_id']) ? (string) $_POST['responsavel_id'] : ''; ?>
        <select id="manual_resp" name="responsavel_id">
          <option value="">-- Pendente --</option>
          <?php foreach ($responsaveis as $resp): ?>
            <option value="<?php echo (int) $resp['id']; ?>" <?php echo $postResp === (string) ((int) $resp['id']) ? 'selected' : ''; ?>>
              <?php echo h($resp['nome']); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
      <button type="submit" class="btn btn-success">Salvar Lançamento</button>
    </div>
  </form>
</div>

<div class="stats-grid">
  <div class="stat-card is-clickable" data-quick-resp="" title="Clique para filtrar lançamentos" style="border-top-color:#0f172a;">
    <div class="stat-label">Total Líquido do Mês</div>
    <div class="stat-value" id="stat-total-despesas"><?php echo h(brl($summary['total_despesas'])); ?></div>
    <div class="stat-sub">Compras menos estornos (sem pagamentos)</div>
  </div>

  <?php foreach ($summary['individuals'] as $rid => $ind): ?>
    <div class="stat-card is-clickable" data-quick-resp="<?php echo (int) $rid; ?>" title="Clique para filtrar lançamentos" style="border-top-color:<?php echo h($ind['cor_hex']); ?>;">
      <div class="stat-label"><?php echo h($ind['nome']); ?></div>
      <div class="stat-value" id="stat-resp-<?php echo (int) $rid; ?>"><?php echo h(brl($ind['total'])); ?></div>
      <div class="stat-sub" id="stat-resp-sub-<?php echo (int) $rid; ?>">
        Direto: <?php echo h(brl($ind['direto'])); ?> + Rateio: <?php echo h(brl($ind['rateio'])); ?>
      </div>
    </div>
  <?php endforeach; ?>

  <div class="<?php echo $sharedQuickResp !== '' ? 'stat-card is-clickable' : 'stat-card'; ?>"<?php echo $sharedQuickResp !== '' ? ' data-quick-resp="' . h($sharedQuickResp) . '" title="Clique para filtrar lançamentos"' : ''; ?> style="border-top-color:#059669;">
    <div class="stat-label">Compartilhado (Rateio)</div>
    <div class="stat-value" id="stat-compartilhado"><?php echo h(brl($summary['total_compartilhado'])); ?></div>
    <div class="stat-sub">Já rateado nos cards individuais</div>
  </div>

  <div class="stat-card is-clickable" data-quick-resp="pending" title="Clique para filtrar lançamentos" style="border-top-color:#d97706;">
    <div class="stat-label">Pendente de Classificação</div>
    <div class="stat-value" id="stat-pendente"><?php echo h(brl($summary['total_pendente'])); ?></div>
    <div class="stat-sub" id="stat-pendente-sub"><?php echo (int) $summary['qtd_pendente']; ?> lançamento(s) sem responsável</div>
  </div>
</div>

<div class="card">
  <h2 class="card-title">Resumo por Banco (<?php echo h($mes); ?>)</h2>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Banco</th>
          <?php foreach ($summary['individuals'] as $ind): ?>
            <th class="text-right"><?php echo h($ind['nome']); ?></th>
          <?php endforeach; ?>
          <th class="text-right">Pendente</th>
          <th class="text-right">Total do Banco</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($byBank as $bid => $bankRow): ?>
          <tr>
            <td>
              <span class="badge" style="background:<?php echo h($bankRow['cor_hex']); ?>;">
                <?php echo h($bankRow['nome']); ?>
              </span>
            </td>
            <?php foreach ($summary['individuals'] as $rid => $_): ?>
              <td class="text-right" id="bank-<?php echo (int) $bid; ?>-resp-<?php echo (int) $rid; ?>">
                <?php echo h(brl(isset($bankRow['por_pessoa'][$rid]) ? $bankRow['por_pessoa'][$rid] : 0)); ?>
              </td>
            <?php endforeach; ?>
            <td class="text-right" id="bank-pend-<?php echo (int) $bid; ?>">
              <?php echo h(brl($bankRow['pendente'])); ?>
            </td>
            <td class="text-right" id="bank-total-<?php echo (int) $bid; ?>">
              <strong><?php echo h(brl($bankRow['total'])); ?></strong>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="page-header" style="margin-bottom:14px;">
    <h2 class="card-title" style="margin:0;">
      Lançamentos (<span id="lancamentos-total-count"><?php echo count($rows); ?></span>)
      <span id="lancamentos-filter-meta" class="text-muted" style="font-size:0.84rem;font-weight:500;margin-left:8px;"></span>
    </h2>
    <div class="filters-bar">
      <select id="filter-responsavel" aria-label="Filtrar por responsável">
        <option value="" <?php echo $respFilter === '' ? 'selected' : ''; ?>>Todos os responsáveis</option>
        <?php foreach ($responsaveis as $resp): ?>
          <option value="<?php echo (int) $resp['id']; ?>" <?php echo $respFilter === (string) ((int) $resp['id']) ? 'selected' : ''; ?>>
            <?php echo h($resp['nome']); ?>
          </option>
        <?php endforeach; ?>
        <?php if (count($sharedIdsList) > 1): ?>
          <option value="shared" <?php echo $respFilter === 'shared' ? 'selected' : ''; ?>>Todos compartilhados</option>
        <?php endif; ?>
        <option value="pending" <?php echo $respFilter === 'pending' ? 'selected' : ''; ?>>Pendentes (sem responsável)</option>
        <option value="pagamento" <?php echo $respFilter === 'pagamento' ? 'selected' : ''; ?>>Pagamentos de fatura</option>
      </select>
      <select id="filter-sort" aria-label="Ordenar lançamentos">
        <option value="" <?php echo $sortFilter === '' ? 'selected' : ''; ?>>Ordenar: Data (padrão)</option>
        <option value="valor_desc" <?php echo $sortFilter === 'valor_desc' ? 'selected' : ''; ?>>Maior valor</option>
        <option value="valor_asc" <?php echo $sortFilter === 'valor_asc' ? 'selected' : ''; ?>>Menor valor</option>
      </select>
      <input type="text" id="filter-search" placeholder="Buscar descrição..." style="min-width:210px;">
      <label style="display:flex;align-items:center;gap:6px;font-size:0.88rem;cursor:pointer;">
        <input type="checkbox" id="filter-only-pending" <?php echo $respFilter === 'pending' ? 'checked' : ''; ?>> Somente pendentes
      </label>
    </div>
  </div>

  <div id="bulk-bar" class="bulk-bar">
    <strong id="bulk-count">0 selecionado(s)</strong>
    <div class="pill-group">
      <span class="text-muted" style="font-size:0.84rem;margin-right:6px;">Atribuir em lote para:</span>
      <?php foreach ($responsaveis as $resp): ?>
        <button type="button"
                class="btn btn-sm btn-outline js-bulk-assign"
                data-resp-id="<?php echo (int) $resp['id']; ?>"
                data-mes="<?php echo h($mes); ?>"
                data-banco-filter="<?php echo $bancoFilter ? (int) $bancoFilter : ''; ?>">
          <?php echo h($resp['nome']); ?>
        </button>
      <?php endforeach; ?>
      <button type="button"
              class="btn btn-sm btn-outline js-bulk-assign"
              data-resp-id=""
              data-mes="<?php echo h($mes); ?>"
              data-banco-filter="<?php echo $bancoFilter ? (int) $bancoFilter : ''; ?>">
        Limpar (Pendente)
      </button>
    </div>
  </div>

  <?php if (empty($rows)): ?>
    <div class="alert alert-info" style="margin-bottom:0;">
      Nenhum lançamento encontrado para <strong><?php echo h($mes); ?></strong>.
      <a href="importar.php">Clique aqui para importar uma fatura em PDF, CSV ou OFX</a>.
    </div>
  <?php else: ?>
    <div class="table-wrap">
      <table id="lancamentos-table">
        <thead>
          <tr>
            <th style="width:32px;"><input type="checkbox" id="js-select-all" title="Selecionar todos"></th>
            <th>Data</th>
            <th>Banco</th>
            <th>Descrição</th>
            <th>Parcela</th>
            <th class="text-right sortable-th" id="sort-valor-th" title="Clique para ordenar por valor">
              Valor <span id="sort-valor-indicator" class="sort-indicator">↕</span>
            </th>
            <th>Responsável</th>
            <th class="text-right">Ações</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $rowIdx => $row): ?>
            <?php
              $isPagamento = ($row['tipo'] === 'pagamento');
              $isPending = (!$isPagamento && empty($row['responsavel_id']));
              $trClasses = [];
              if ($isPending) {
                  $trClasses[] = 'is-pending';
              }
              if ($isPagamento) {
                  $trClasses[] = 'is-pagamento';
              }
            ?>
            <tr class="<?php echo h(implode(' ', $trClasses)); ?>"
                data-desc="<?php echo h($row['descricao']); ?>"
                data-pending="<?php echo $isPending ? '1' : '0'; ?>"
                data-resp-id="<?php echo !empty($row['responsavel_id']) ? (int) $row['responsavel_id'] : ''; ?>"
                data-resp-tipo="<?php echo h(isset($row['responsavel_tipo']) ? (string) $row['responsavel_tipo'] : ''); ?>"
                data-tipo="<?php echo h($row['tipo']); ?>"
                data-valor="<?php echo number_format((float) $row['valor'], 2, '.', ''); ?>"
                data-orig-index="<?php echo (int) $rowIdx; ?>">
              <td>
                <input type="checkbox" class="js-row-check" value="<?php echo (int) $row['id']; ?>">
              </td>
              <td style="white-space:nowrap;"><?php echo h(brDate($row['data_compra'])); ?></td>
              <td>
                <span class="badge" style="background:<?php echo h($row['banco_cor']); ?>;">
                  <?php echo h($row['banco_nome']); ?>
                </span>
              </td>
              <td>
                <strong><?php echo h($row['descricao']); ?></strong>
                <?php if ($row['tipo'] === 'estorno'): ?>
                  <span class="badge badge-light">Estorno</span>
                <?php elseif ($row['tipo'] === 'pagamento'): ?>
                  <span class="badge badge-light">Pagamento fatura</span>
                <?php endif; ?>
              </td>
              <td>
                <?php if (!empty($row['parcela_atual']) && !empty($row['total_parcelas'])): ?>
                  <span class="badge badge-light"><?php echo (int) $row['parcela_atual']; ?>/<?php echo (int) $row['total_parcelas']; ?></span>
                <?php else: ?>
                  <span class="text-muted">-</span>
                <?php endif; ?>
              </td>
              <td class="text-right <?php echo ((float) $row['valor'] < 0) ? 'amount-neg' : 'amount-pos'; ?>" style="white-space:nowrap;">
                <?php echo h(brl($row['valor'])); ?>
              </td>
              <td>
                <?php if ($isPagamento): ?>
                  <span class="text-muted" style="font-size:0.82rem;">Ignorado no rateio</span>
                <?php else: ?>
                  <div class="pill-group">
                    <?php foreach ($responsaveis as $resp): ?>
                      <?php $isActive = ((int) $row['responsavel_id'] === (int) $resp['id']); ?>
                      <button type="button"
                              class="pill-btn js-assign-pill <?php echo $isActive ? 'active' : ''; ?>"
                              style="<?php echo $isActive ? 'background-color:' . h($resp['cor_hex']) . ';border-color:' . h($resp['cor_hex']) . ';' : ''; ?>"
                              data-item-id="<?php echo (int) $row['id']; ?>"
                              data-resp-id="<?php echo (int) $resp['id']; ?>"
                              data-resp-tipo="<?php echo h($resp['tipo']); ?>"
                              data-color="<?php echo h($resp['cor_hex']); ?>"
                              data-mes="<?php echo h($mes); ?>"
                              data-banco-filter="<?php echo $bancoFilter ? (int) $bancoFilter : ''; ?>">
                        <?php echo h($resp['nome']); ?>
                      </button>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </td>
              <td class="text-right" style="white-space:nowrap;">
                <?php if (!$isPagamento): ?>
                  <button type="button"
                          class="btn btn-sm btn-outline js-make-rule"
                          data-desc="<?php echo h($row['descricao']); ?>"
                          title="Salvar regra automática para esta descrição">
                    Regra
                  </button>
                <?php endif; ?>
                <button type="button"
                        class="btn btn-sm btn-outline js-delete-item"
                        data-item-id="<?php echo (int) $row['id']; ?>"
                        data-mes="<?php echo h($mes); ?>"
                        data-banco-filter="<?php echo $bancoFilter ? (int) $bancoFilter : ''; ?>"
                        title="Excluir lançamento">
                  ✕
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr id="filter-empty-row" style="display:none;">
            <td colspan="8" class="text-muted" style="text-align:center;padding:18px;">
              Nenhum lançamento corresponde aos filtros selecionados.
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<?php renderFooter(); ?>
