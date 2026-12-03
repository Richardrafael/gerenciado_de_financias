<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/layout.php';

$dbStatus = Database::checkStatus();
renderHeader('Regras & Pessoas', 'regras');

if (!$dbStatus['ok']) {
    ?>
    <div class="page-header">
      <div>
        <h1 class="page-title">Regras Automáticas &amp; Pessoas</h1>
      </div>
    </div>
    <?php
    renderMysqlOfflineCard((string) $dbStatus['error']);
    renderFooter();
    exit;
}

$pdo = Database::connect();
$notice = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = isset($_POST['act']) ? (string) $_POST['act'] : '';

    if ($act === 'add_rule') {
        $padrao = isset($_POST['padrao']) ? trim((string) $_POST['padrao']) : '';
        $respId = isset($_POST['responsavel_id']) ? (int) $_POST['responsavel_id'] : 0;
        if ($padrao === '' || $respId <= 0) {
            $error = 'Informe a palavra-chave e selecione o responsável.';
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO regras_responsavel (padrao, responsavel_id) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE responsavel_id = VALUES(responsavel_id)'
            );
            $stmt->execute([$padrao, $respId]);
            $notice = 'Regra salva com sucesso.';
        }
    } elseif ($act === 'delete_rule') {
        $rid = isset($_POST['rule_id']) ? (int) $_POST['rule_id'] : 0;
        $stmt = $pdo->prepare('DELETE FROM regras_responsavel WHERE id = ?');
        $stmt->execute([$rid]);
        $notice = 'Regra removida.';
    } elseif ($act === 'apply_pending') {
        $updated = FinanceService::applyRulesToPending();
        $notice = $updated . ' lançamento(s) pendente(s) classificado(s) automaticamente pelas regras.';
    } elseif ($act === 'add_person') {
        $nome = isset($_POST['nome']) ? trim((string) $_POST['nome']) : '';
        $tipo = isset($_POST['tipo']) && $_POST['tipo'] === 'compartilhado' ? 'compartilhado' : 'individual';
        $cor = isset($_POST['cor_hex']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $_POST['cor_hex']) ? $_POST['cor_hex'] : '#2563EB';
        $rawMembros = isset($_POST['membros_ids']) && is_array($_POST['membros_ids']) ? $_POST['membros_ids'] : [];

        $validIndRows = $pdo->query("SELECT id FROM responsaveis WHERE tipo = 'individual'")->fetchAll();
        $validIndSet = [];
        foreach ($validIndRows as $ir) {
            $validIndSet[(int) $ir['id']] = true;
        }
        $validMembers = [];
        foreach ($rawMembros as $mid) {
            $id = (int) $mid;
            if ($id > 0 && isset($validIndSet[$id]) && !in_array($id, $validMembers, true)) {
                $validMembers[] = $id;
            }
        }

        if ($nome === '') {
            $error = 'Informe o nome do responsável.';
        } elseif ($tipo === 'compartilhado' && count($validMembers) < 2) {
            $error = 'Selecione pelo menos 2 pessoas individuais para o rateio compartilhado.';
        } else {
            try {
                $stmt = $pdo->prepare('INSERT INTO responsaveis (nome, tipo, cor_hex) VALUES (?, ?, ?)');
                $stmt->execute([$nome, $tipo, $cor]);
                $newId = (int) $pdo->lastInsertId();
                if ($tipo === 'compartilhado') {
                    FinanceService::saveRateioMembros($newId, $validMembers);
                }
                $notice = 'Pessoa "' . $nome . '" adicionada.';
            } catch (Throwable $e) {
                $error = 'Não foi possível adicionar (nome já existe?).';
            }
        }
    } elseif ($act === 'update_rateio_membros') {
        $pid = isset($_POST['person_id']) ? (int) $_POST['person_id'] : 0;
        $rawMembros = isset($_POST['membros_ids']) && is_array($_POST['membros_ids']) ? $_POST['membros_ids'] : [];

        $validIndRows = $pdo->query("SELECT id FROM responsaveis WHERE tipo = 'individual'")->fetchAll();
        $validIndSet = [];
        foreach ($validIndRows as $ir) {
            $validIndSet[(int) $ir['id']] = true;
        }
        $validMembers = [];
        foreach ($rawMembros as $mid) {
            $id = (int) $mid;
            if ($id > 0 && $id !== $pid && isset($validIndSet[$id]) && !in_array($id, $validMembers, true)) {
                $validMembers[] = $id;
            }
        }

        $checkComp = $pdo->prepare("SELECT id FROM responsaveis WHERE id = ? AND tipo = 'compartilhado' LIMIT 1");
        $checkComp->execute([$pid]);
        if (!$checkComp->fetchColumn()) {
            $error = 'Perfil compartilhado não encontrado.';
        } elseif (count($validMembers) < 2) {
            $error = 'Selecione pelo menos 2 pessoas individuais para o rateio compartilhado.';
        } else {
            FinanceService::saveRateioMembros($pid, $validMembers);
            $notice = 'Participantes do rateio atualizados.';
        }
    } elseif ($act === 'delete_person') {
        $pid = isset($_POST['person_id']) ? (int) $_POST['person_id'] : 0;
        $stmt = $pdo->prepare('DELETE FROM responsaveis WHERE id = ?');
        $stmt->execute([$pid]);
        $notice = 'Responsável removido (lançamentos dele voltaram para Pendente).';
    }
}

$responsaveis = FinanceService::getResponsaveis();
$regras = FinanceService::getRegras();

$individuais = [];
$indNameById = [];
foreach ($responsaveis as $r) {
    if ($r['tipo'] === 'individual') {
        $individuais[] = $r;
        $indNameById[(int) $r['id']] = $r['nome'];
    }
}
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Regras Automáticas &amp; Pessoas</h1>
    <p class="page-subtitle">Cadastre palavras-chave (ex.: <code>DROGASIL</code>, <code>UBER</code>, <code>NETFLIX</code>) para preencher o responsável automaticamente.</p>
  </div>
  <form method="post" action="regras.php">
    <input type="hidden" name="act" value="apply_pending">
    <button type="submit" class="btn btn-success">Aplicar Regras nos Pendentes Agora</button>
  </form>
</div>

<?php if ($notice !== null): ?>
  <div class="alert alert-success"><?php echo h($notice); ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="alert alert-danger"><?php echo h($error); ?></div>
<?php endif; ?>

<div class="card">
  <h2 class="card-title">Nova Regra de Classificação</h2>
  <form method="post" action="regras.php" class="form-grid">
    <input type="hidden" name="act" value="add_rule">
    <div class="form-group">
      <label for="padrao">Se a descrição contiver (sem diferenciar maiúsculas):</label>
      <input type="text" id="padrao" name="padrao" required placeholder="Ex: DROGASIL, IFOOD, MERCADOLIVRE">
    </div>
    <div class="form-group">
      <label for="responsavel_id">Atribuir automaticamente para:</label>
      <select id="responsavel_id" name="responsavel_id" required>
        <?php foreach ($responsaveis as $resp): ?>
          <option value="<?php echo (int) $resp['id']; ?>"><?php echo h($resp['nome']); ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group" style="justify-content:flex-end;">
      <button type="submit" class="btn btn-primary">+ Salvar Regra</button>
    </div>
  </form>
</div>

<div class="card">
  <h2 class="card-title">Regras Cadastradas (<?php echo count($regras); ?>)</h2>
  <?php if (empty($regras)): ?>
    <p class="text-muted" style="margin:0;">Nenhuma regra cadastrada ainda.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Palavra-chave</th>
            <th>Responsável</th>
            <th class="text-right">Ações</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($regras as $reg): ?>
            <tr>
              <td><code><?php echo h($reg['padrao']); ?></code></td>
              <td>
                <span class="badge" style="background:<?php echo h($reg['responsavel_cor']); ?>;">
                  <?php echo h($reg['responsavel_nome']); ?>
                </span>
              </td>
              <td class="text-right">
                <form method="post" action="regras.php" style="display:inline;">
                  <input type="hidden" name="act" value="delete_rule">
                  <input type="hidden" name="rule_id" value="<?php echo (int) $reg['id']; ?>">
                  <button type="submit" class="btn btn-sm btn-outline">Remover</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2 class="card-title">Pessoas / Perfis de Rateio</h2>
  <form method="post" action="regras.php" class="form-grid" style="margin-bottom:18px;">
    <input type="hidden" name="act" value="add_person">
    <div class="form-group">
      <label for="nome">Nome</label>
      <input type="text" id="nome" name="nome" required placeholder="Ex: Bianca ou Dividido (Eu + Bianca)">
    </div>
    <div class="form-group">
      <label for="tipo">Tipo</label>
      <select id="tipo" name="tipo">
        <option value="individual">Individual (pessoa)</option>
        <option value="compartilhado">Compartilhado (rateio entre pessoas selecionadas)</option>
      </select>
    </div>
    <div class="form-group">
      <label for="cor_hex">Cor</label>
      <input type="color" id="cor_hex" name="cor_hex" value="#7C3AED" style="height:38px;padding:2px;">
    </div>
    <div class="form-group" style="justify-content:flex-end;">
      <button type="submit" class="btn btn-outline">+ Adicionar Pessoa</button>
    </div>

    <div id="rateio-membros-box" class="form-group" style="grid-column:1 / -1;display:none;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">
      <label style="margin-bottom:6px;">Participantes do rateio (ex.: marque apenas Eu + Bianca para dividir 50/50 sem incluir outras pessoas):</label>
      <div style="display:flex;gap:14px;flex-wrap:wrap;">
        <?php foreach ($individuais as $ind): ?>
          <label style="display:inline-flex;align-items:center;gap:6px;font-weight:500;cursor:pointer;">
            <input type="checkbox" name="membros_ids[]" value="<?php echo (int) $ind['id']; ?>">
            <?php echo h($ind['nome']); ?>
          </label>
        <?php endforeach; ?>
      </div>
    </div>
  </form>

  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Nome</th>
          <th>Tipo / Participantes</th>
          <th class="text-right">Ações</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($responsaveis as $resp): ?>
          <tr>
            <td>
              <span class="badge" style="background:<?php echo h($resp['cor_hex']); ?>;">
                <?php echo h($resp['nome']); ?>
              </span>
            </td>
            <td>
              <?php if ($resp['tipo'] === 'compartilhado'): ?>
                <?php
                  $membrosIds = isset($resp['membros_ids']) && is_array($resp['membros_ids']) ? $resp['membros_ids'] : [];
                  $memberNames = [];
                  foreach ($membrosIds as $mid) {
                      $midInt = (int) $mid;
                      if (isset($indNameById[$midInt])) {
                          $memberNames[] = $indNameById[$midInt];
                      }
                  }
                  $pctLabel = count($memberNames) > 0 ? round(100 / count($memberNames), 1) . '% cada' : 'Todos os individuais';
                ?>
                <div style="margin-bottom:6px;">
                  <strong>Compartilhado</strong>
                  <span class="text-muted" style="font-size:0.85rem;">
                    (<?php echo h($pctLabel); ?><?php echo !empty($memberNames) ? ': ' . h(implode(' + ', $memberNames)) : ''; ?>)
                  </span>
                </div>
                <?php if (!empty($individuais)): ?>
                  <form method="post" action="regras.php" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <input type="hidden" name="act" value="update_rateio_membros">
                    <input type="hidden" name="person_id" value="<?php echo (int) $resp['id']; ?>">
                    <?php foreach ($individuais as $ind): ?>
                      <?php $checked = in_array((int) $ind['id'], $membrosIds, true); ?>
                      <label style="display:inline-flex;align-items:center;gap:4px;font-size:0.83rem;cursor:pointer;">
                        <input type="checkbox" name="membros_ids[]" value="<?php echo (int) $ind['id']; ?>" <?php echo $checked ? 'checked' : ''; ?>>
                        <?php echo h($ind['nome']); ?>
                      </label>
                    <?php endforeach; ?>
                    <button type="submit" class="btn btn-sm btn-outline">Salvar rateio</button>
                  </form>
                <?php endif; ?>
              <?php else: ?>
                Individual
              <?php endif; ?>
            </td>
            <td class="text-right">
              <form method="post" action="regras.php" style="display:inline;" onsubmit="return confirm('Remover este responsável?');">
                <input type="hidden" name="act" value="delete_person">
                <input type="hidden" name="person_id" value="<?php echo (int) $resp['id']; ?>">
                <button type="submit" class="btn btn-sm btn-outline">Remover</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
(function () {
  var tipoEl = document.getElementById('tipo');
  var boxEl = document.getElementById('rateio-membros-box');
  if (!tipoEl || !boxEl) return;
  function syncRateioBox() {
    boxEl.style.display = (tipoEl.value === 'compartilhado') ? 'flex' : 'none';
  }
  tipoEl.addEventListener('change', syncRateioBox);
  syncRateioBox();
})();
</script>

<?php renderFooter(); ?>
