<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/layout.php';

$dbStatus = Database::checkStatus();

$error = null;
$notice = null;

if ($dbStatus['ok']) {
    $availableMonths = FinanceService::getAvailableMonths();
    $defaultMes = !empty($availableMonths) ? $availableMonths[0] : date('Y-m');
    $mes = isset($_GET['mes']) && preg_match('/^\d{4}-\d{2}$/', $_GET['mes']) ? $_GET['mes'] : $defaultMes;

    $responsaveis = FinanceService::getResponsaveis();
    $individuais = [];
    foreach ($responsaveis as $r) {
        if ($r['tipo'] === 'individual') {
            $individuais[(int) $r['id']] = $r;
        }
    }

    $defaultBase = !empty($individuais) ? (string) array_key_first($individuais) : 'all';
    $base = isset($_GET['base']) ? trim((string) $_GET['base']) : $defaultBase;
    if ($base !== 'all' && !(ctype_digit($base) && isset($individuais[(int) $base]))) {
        $base = $defaultBase;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = isset($_POST['act']) ? (string) $_POST['act'] : '';
        $postMes = isset($_POST['mes_referencia']) && preg_match('/^\d{4}-\d{2}$/', (string) $_POST['mes_referencia'])
            ? (string) $_POST['mes_referencia']
            : $mes;
        $postBase = isset($_POST['redirect_base']) ? trim((string) $_POST['redirect_base']) : $base;

        if ($act === 'save_salary') {
            $res = FinanceService::saveMonthlySalary(
                $postMes,
                isset($_POST['valor_salario']) ? $_POST['valor_salario'] : '',
                isset($_POST['observacao']) ? $_POST['observacao'] : ''
            );
            if (!empty($res['ok'])) {
                header('Location: salario.php?mes=' . urlencode($postMes) . '&base=' . urlencode($postBase) . '&notice=salary_saved');
                exit;
            }
            $error = isset($res['message']) ? $res['message'] : 'Erro ao salvar salário.';
        } elseif ($act === 'add_extra') {
            $res = FinanceService::addSalaryExtra(
                $postMes,
                isset($_POST['tipo']) ? (string) $_POST['tipo'] : 'renda_extra',
                isset($_POST['descricao']) ? (string) $_POST['descricao'] : '',
                isset($_POST['valor']) ? $_POST['valor'] : ''
            );
            if (!empty($res['ok'])) {
                header('Location: salario.php?mes=' . urlencode($postMes) . '&base=' . urlencode($postBase) . '&notice=extra_added');
                exit;
            }
            $error = isset($res['message']) ? $res['message'] : 'Erro ao adicionar acréscimo.';
        } elseif ($act === 'delete_extra') {
            $delId = isset($_POST['extra_id']) ? (int) $_POST['extra_id'] : 0;
            if ($delId > 0) {
                FinanceService::deleteSalaryExtra($delId);
            }
            header('Location: salario.php?mes=' . urlencode($postMes) . '&base=' . urlencode($postBase) . '&notice=extra_deleted');
            exit;
        }
    }

    if (isset($_GET['notice'])) {
        if ($_GET['notice'] === 'salary_saved') {
            $notice = 'Salário base do mês salvo com sucesso!';
        } elseif ($_GET['notice'] === 'extra_added') {
            $notice = 'Acréscimo salarial adicionado com sucesso!';
        } elseif ($_GET['notice'] === 'extra_deleted') {
            $notice = 'Acréscimo removido.';
        }
    }
}

renderHeader('Salário & Orçamento', 'salario');

if (!$dbStatus['ok']) {
    ?>
    <div class="page-header">
      <div>
        <h1 class="page-title">Salário &amp; Impacto da Fatura</h1>
        <p class="page-subtitle">Acompanhe quanto do seu salário e extras a fatura do mês consome</p>
      </div>
    </div>
    <?php
    renderMysqlOfflineCard((string) $dbStatus['error']);
    renderFooter();
    exit;
}

$dash = FinanceService::getMonthlyDashboard($mes);
$summary = $dash['summary'];
$byBank = $dash['by_bank'];
$sal = FinanceService::getSalarySummary($mes);

$baseLabel = 'Fatura Total (todos)';
$baseSub = 'Soma líquida de todos os lançamentos';
$valorFaturaBase = (float) $summary['total_despesas'];

if ($base !== 'all' && isset($summary['individuals'][(int) $base])) {
    $indInfo = $summary['individuals'][(int) $base];
    $baseLabel = 'Sua Parte (' . $indInfo['nome'] . ')';
    $baseSub = 'Direto: ' . brl($indInfo['direto']) . ' + Rateio: ' . brl($indInfo['rateio']);
    $valorFaturaBase = (float) $indInfo['total'];
}

$impact = FinanceService::computeSalaryImpact($sal['salario_base'], $sal['acrescimos'], $valorFaturaBase);

$pctBar = min(100.0, max(0.0, $impact['pct_renda_total']));
$barClass = 'is-ok';
if ($impact['pct_renda_total'] > 80.0) {
    $barClass = 'is-danger';
} elseif ($impact['pct_renda_total'] >= 50.0) {
    $barClass = 'is-warn';
}

$tipoLabels = [
    'decimo_terceiro' => '13º Salário',
    'renda_extra' => 'Renda Extra',
    'bonus' => 'Bônus / PLR',
    'ferias' => 'Férias',
    'outros' => 'Outros',
];
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Salário &amp; Orçamento (<?php echo h($mes); ?>)</h1>
    <p class="page-subtitle">Informe seu salário, adicione 13º ou renda extra e veja quanto a fatura consome.</p>
  </div>
  <div class="filters-bar">
    <form method="get" action="salario.php" class="filters-bar">
      <input type="month" name="mes" value="<?php echo h($mes); ?>" onchange="this.form.submit()">
      <select name="base" onchange="this.form.submit()" aria-label="Base de cálculo da fatura">
        <?php foreach ($individuais as $rid => $ind): ?>
          <option value="<?php echo (int) $rid; ?>" <?php echo $base === (string) $rid ? 'selected' : ''; ?>>
            Fatura: <?php echo h($ind['nome']); ?> (direto + rateio)
          </option>
        <?php endforeach; ?>
        <option value="all" <?php echo $base === 'all' ? 'selected' : ''; ?>>Fatura total (todos)</option>
      </select>
    </form>
  </div>
</div>

<?php if ($notice !== null): ?>
  <div class="alert alert-success"><?php echo h($notice); ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="alert alert-danger"><?php echo h($error); ?></div>
<?php endif; ?>

<div class="stats-grid">
  <div class="stat-card" style="border-top-color:#2563EB;">
    <div class="stat-label">Renda Total do Mês</div>
    <div class="stat-value"><?php echo h(brl($impact['renda_total'])); ?></div>
    <div class="stat-sub">
      Salário: <?php echo h(brl($impact['salario_base'])); ?> + Extras: <?php echo h(brl($impact['total_acrescimos'])); ?>
    </div>
  </div>

  <div class="stat-card" style="border-top-color:#0f172a;">
    <div class="stat-label"><?php echo h($baseLabel); ?></div>
    <div class="stat-value"><?php echo h(brl($impact['valor_fatura'])); ?></div>
    <div class="stat-sub"><?php echo h($baseSub); ?></div>
  </div>

  <div class="stat-card" style="border-top-color:<?php echo $impact['pct_renda_total'] > 80 ? '#dc2626' : ($impact['pct_renda_total'] >= 50 ? '#d97706' : '#059669'); ?>;">
    <div class="stat-label">Comprometido pela Fatura</div>
    <div class="stat-value">
      <?php echo $impact['renda_total'] > 0 ? number_format($impact['pct_renda_total'], 1, ',', '.') . '%' : '-'; ?>
    </div>
    <div class="stat-sub">
      <?php if ($impact['salario_base'] > 0): ?>
        Sem extras (só salário): <?php echo number_format($impact['pct_so_salario'], 1, ',', '.'); ?>%
      <?php else: ?>
        Informe o salário abaixo para calcular
      <?php endif; ?>
    </div>
  </div>

  <div class="stat-card" style="border-top-color:<?php echo $impact['saldo_restante'] >= 0 ? '#059669' : '#dc2626'; ?>;">
    <div class="stat-label">Saldo Livre Restante</div>
    <div class="stat-value" style="color:<?php echo $impact['saldo_restante'] >= 0 ? '#059669' : '#dc2626'; ?>;">
      <?php echo h(brl($impact['saldo_restante'])); ?>
    </div>
    <div class="stat-sub">
      Só salário base: <?php echo h(brl($impact['saldo_so_salario'])); ?>
    </div>
  </div>
</div>

<div class="card">
  <h2 class="card-title">Quanto a fatura consome da renda</h2>

  <?php if ($impact['renda_total'] <= 0): ?>
    <div class="alert alert-info" style="margin-bottom:0;">
      Cadastre seu salário base ou um acréscimo abaixo para calcular o comprometimento da renda em <strong><?php echo h($mes); ?></strong>.
    </div>
  <?php else: ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;flex-wrap:wrap;gap:8px;">
      <span>
        A fatura (<strong><?php echo h(brl($impact['valor_fatura'])); ?></strong>) consome
        <strong><?php echo number_format($impact['pct_renda_total'], 1, ',', '.'); ?>%</strong>
        da sua renda total de <strong><?php echo h(brl($impact['renda_total'])); ?></strong>.
      </span>
      <span class="text-muted" style="font-size:0.86rem;">
        Sobra livre: <strong><?php echo h(brl($impact['saldo_restante'])); ?></strong>
      </span>
    </div>

    <div class="progress-track">
      <div class="progress-bar <?php echo h($barClass); ?>" style="width:<?php echo number_format($pctBar, 1, '.', ''); ?>%;"></div>
    </div>

    <?php if ($impact['valor_fatura'] > $impact['renda_total']): ?>
      <div class="alert alert-danger" style="margin-top:14px;margin-bottom:0;">
        A fatura selecionada ultrapassou sua renda total do mês em <strong><?php echo h(brl($impact['valor_fatura'] - $impact['renda_total'])); ?></strong>.
      </div>
    <?php endif; ?>

    <div class="table-wrap" style="margin-top:18px;">
      <table>
        <thead>
          <tr>
            <th>Banco / Cartão</th>
            <th class="text-right">Valor na Base Selecionada</th>
            <th class="text-right">% da Renda Total</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($byBank as $bankRow): ?>
            <?php
              $bankVal = ($base === 'all')
                  ? (float) $bankRow['total']
                  : (isset($bankRow['por_pessoa'][(int) $base]) ? (float) $bankRow['por_pessoa'][(int) $base] : 0.0);
              $bankPct = $impact['renda_total'] > 0 ? ($bankVal / $impact['renda_total']) * 100 : 0.0;
            ?>
            <tr>
              <td>
                <span class="badge" style="background:<?php echo h($bankRow['cor_hex']); ?>;">
                  <?php echo h($bankRow['nome']); ?>
                </span>
              </td>
              <td class="text-right"><strong><?php echo h(brl($bankVal)); ?></strong></td>
              <td class="text-right"><?php echo number_format($bankPct, 1, ',', '.'); ?>%</td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2 class="card-title">Salário Base do Mês (<?php echo h($mes); ?>)</h2>

  <?php if (!$sal['has_record'] && !empty($sal['ultimo_salario'])): ?>
    <div class="alert alert-info" style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <span>
        Ainda não há salário cadastrado para <strong><?php echo h($mes); ?></strong>.
        Último salário registrado em <strong><?php echo h($sal['ultimo_salario']['mes_referencia']); ?></strong>:
        <strong><?php echo h(brl($sal['ultimo_salario']['valor_salario'])); ?></strong>.
      </span>
      <button type="button"
              class="btn btn-sm btn-outline"
              id="btn-reuse-salary"
              data-val="<?php echo number_format((float) $sal['ultimo_salario']['valor_salario'], 2, '.', ''); ?>"
              data-obs="<?php echo h((string) $sal['ultimo_salario']['observacao']); ?>">
        Preencher com <?php echo h(brl($sal['ultimo_salario']['valor_salario'])); ?>
      </button>
    </div>
  <?php endif; ?>

  <form method="post" action="salario.php?mes=<?php echo h($mes); ?>&base=<?php echo h($base); ?>" class="form-grid">
    <input type="hidden" name="act" value="save_salary">
    <input type="hidden" name="mes_referencia" value="<?php echo h($mes); ?>">
    <input type="hidden" name="redirect_base" value="<?php echo h($base); ?>">

    <div class="form-group">
      <label for="valor_salario">Salário Base Líquido (R$)</label>
      <input type="number" step="0.01" min="0" id="valor_salario" name="valor_salario" required
             value="<?php echo $sal['has_record'] ? number_format((float) $sal['salario_base'], 2, '.', '') : ''; ?>"
             placeholder="Ex: 3500.00">
    </div>

    <div class="form-group">
      <label for="observacao_salario">Observação (opcional)</label>
      <input type="text" id="observacao_salario" name="observacao"
             value="<?php echo h($sal['observacao']); ?>"
             placeholder="Ex: Salário mensal líquido">
    </div>

    <div class="form-group" style="justify-content:flex-end;">
      <button type="submit" class="btn btn-primary">Salvar Salário do Mês</button>
    </div>
  </form>
</div>

<div class="card">
  <h2 class="card-title">Acréscimos ao Salário (13º Salário, Renda Extra, Bônus...)</h2>
  <form method="post" action="salario.php?mes=<?php echo h($mes); ?>&base=<?php echo h($base); ?>" class="form-grid" style="margin-bottom:18px;">
    <input type="hidden" name="act" value="add_extra">
    <input type="hidden" name="mes_referencia" value="<?php echo h($mes); ?>">
    <input type="hidden" name="redirect_base" value="<?php echo h($base); ?>">

    <div class="form-group">
      <label for="extra_tipo">Tipo</label>
      <select id="extra_tipo" name="tipo">
        <option value="decimo_terceiro">13º Salário</option>
        <option value="renda_extra">Renda Extra</option>
        <option value="bonus">Bônus / PLR</option>
        <option value="ferias">Férias</option>
        <option value="outros">Outros</option>
      </select>
    </div>

    <div class="form-group">
      <label for="extra_desc">Descrição</label>
      <input type="text" id="extra_desc" name="descricao" required placeholder="Ex: 2ª parcela do 13º, Freelance, Hora extra">
    </div>

    <div class="form-group">
      <label for="extra_valor">Valor (R$)</label>
      <input type="number" step="0.01" min="0.01" id="extra_valor" name="valor" required placeholder="0.00">
    </div>

    <div class="form-group" style="justify-content:flex-end;">
      <button type="submit" class="btn btn-success">+ Adicionar Acréscimo</button>
    </div>
  </form>

  <?php if (empty($sal['acrescimos'])): ?>
    <p class="text-muted" style="margin:0;">Nenhum acréscimo cadastrado para <strong><?php echo h($mes); ?></strong>.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Tipo</th>
            <th>Descrição</th>
            <th class="text-right">Valor</th>
            <th class="text-right">Ações</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($sal['acrescimos'] as $ext): ?>
            <tr>
              <td>
                <span class="badge badge-light">
                  <?php echo h(isset($tipoLabels[$ext['tipo']]) ? $tipoLabels[$ext['tipo']] : $ext['tipo']); ?>
                </span>
              </td>
              <td><strong><?php echo h($ext['descricao']); ?></strong></td>
              <td class="text-right amount-neg"><strong><?php echo h(brl($ext['valor'])); ?></strong></td>
              <td class="text-right">
                <form method="post" action="salario.php?mes=<?php echo h($mes); ?>&base=<?php echo h($base); ?>" style="display:inline;">
                  <input type="hidden" name="act" value="delete_extra">
                  <input type="hidden" name="mes_referencia" value="<?php echo h($mes); ?>">
                  <input type="hidden" name="redirect_base" value="<?php echo h($base); ?>">
                  <input type="hidden" name="extra_id" value="<?php echo (int) $ext['id']; ?>">
                  <button type="submit" class="btn btn-sm btn-outline">Remover</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr>
            <td colspan="2"><strong>Total de Acréscimos</strong></td>
            <td class="text-right"><strong><?php echo h(brl($sal['total_acrescimos'])); ?></strong></td>
            <td></td>
          </tr>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<script>
(function () {
  var reuseBtn = document.getElementById('btn-reuse-salary');
  if (!reuseBtn) return;
  reuseBtn.addEventListener('click', function () {
    var valInput = document.getElementById('valor_salario');
    var obsInput = document.getElementById('observacao_salario');
    if (valInput) valInput.value = reuseBtn.getAttribute('data-val') || '';
    if (obsInput && !obsInput.value) obsInput.value = reuseBtn.getAttribute('data-obs') || '';
    if (valInput) valInput.focus();
  });
})();
</script>

<?php renderFooter(); ?>
