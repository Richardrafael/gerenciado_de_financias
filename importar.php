<?php
require_once __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/layout.php';

$dbStatus = Database::checkStatus();
renderHeader('Importar Fatura', 'importar');

if (!$dbStatus['ok']) {
    ?>
    <div class="page-header">
      <div>
        <h1 class="page-title">Importar Fatura</h1>
        <p class="page-subtitle">Leitura 100% local de PDF (Inter, Nubank, Santander), CSV e OFX</p>
      </div>
    </div>
    <?php
    renderMysqlOfflineCard((string) $dbStatus['error']);
    renderFooter();
    exit;
}

$bancos = FinanceService::getBancos();
$responsaveis = FinanceService::getResponsaveis();
$regras = FinanceService::getRegras();

$error = null;
$passwordPrompt = false;
$previewData = null;

$action = isset($_POST['action']) ? (string) $_POST['action'] : '';

// Etapa 2: Confirmar e salvar prévia no MySQL
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    $bancoId = isset($_POST['banco_id']) ? (int) $_POST['banco_id'] : 0;
    $mesRef = isset($_POST['mes_referencia']) ? trim((string) $_POST['mes_referencia']) : '';
    $dataVenc = isset($_POST['data_vencimento']) ? trim((string) $_POST['data_vencimento']) : '';
    $valorPdf = isset($_POST['valor_total_pdf']) ? trim((string) $_POST['valor_total_pdf']) : '';
    $arquivoNome = isset($_POST['arquivo_nome']) ? trim((string) $_POST['arquivo_nome']) : 'fatura.pdf';
    $arquivoHash = isset($_POST['arquivo_hash']) ? trim((string) $_POST['arquivo_hash']) : hash('sha256', uniqid('', true));
    $tempFile = isset($_POST['temp_file']) ? basename((string) $_POST['temp_file']) : '';

    $postedItems = isset($_POST['items']) && is_array($_POST['items']) ? $_POST['items'] : [];
    $itemsToSave = [];

    foreach ($postedItems as $row) {
        if (empty($row['incluir'])) {
            continue;
        }
        $descRow = isset($row['descricao']) ? trim((string) $row['descricao']) : '';
        if ($descRow === '') {
            continue;
        }
        $tipoRow = isset($row['tipo']) && in_array($row['tipo'], ['compra', 'estorno', 'pagamento'], true) ? $row['tipo'] : 'compra';
        $valorRow = ParserUtils::normalizeSign(isset($row['valor']) ? (float) $row['valor'] : 0.0, $tipoRow);

        $itemsToSave[] = [
            'data_compra' => isset($row['data_compra']) ? trim((string) $row['data_compra']) : '',
            'descricao' => $descRow,
            'parcela_atual' => isset($row['parcela_atual']) ? $row['parcela_atual'] : '',
            'total_parcelas' => isset($row['total_parcelas']) ? $row['total_parcelas'] : '',
            'tipo' => $tipoRow,
            'valor' => $valorRow,
            'responsavel_id' => isset($row['responsavel_id']) ? $row['responsavel_id'] : '',
        ];
    }

    if ($bancoId <= 0 || !preg_match('/^\d{4}-\d{2}$/', $mesRef)) {
        $error = 'Selecione um banco e um mês de referência válido (AAAA-MM).';
    } elseif (empty($itemsToSave)) {
        $error = 'Nenhum item selecionado para salvar.';
    } else {
        $res = FinanceService::saveFatura([
            'banco_id' => $bancoId,
            'mes_referencia' => $mesRef,
            'data_vencimento' => $dataVenc,
            'valor_total_pdf' => $valorPdf,
            'arquivo_nome' => $arquivoNome,
            'arquivo_hash' => $arquivoHash,
        ], $itemsToSave);

        if (!empty($res['ok'])) {
            if ($tempFile !== '') {
                $fullTemp = Database::getConfig()['upload_dir'] . DIRECTORY_SEPARATOR . $tempFile;
                if (file_exists($fullTemp)) {
                    @unlink($fullTemp);
                }
            }
            header('Location: index.php?mes=' . urlencode($mesRef) . '&imported=1&count=' . (int) $res['count']);
            exit;
        } else {
            $error = isset($res['message']) ? $res['message'] : 'Erro ao salvar fatura.';
        }
    }
}

// Etapa 1b: Criar fatura manualmente ou a partir de texto colado
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'manual_init') {
    $bancoId = isset($_POST['banco_id']) ? (int) $_POST['banco_id'] : 0;
    $mesRef = isset($_POST['mes_referencia']) && preg_match('/^\d{4}-\d{2}$/', (string) $_POST['mes_referencia'])
        ? (string) $_POST['mes_referencia']
        : date('Y-m');
    $manualText = isset($_POST['manual_text']) ? trim((string) $_POST['manual_text']) : '';

    $bancoObj = null;
    foreach ($bancos as $b) {
        if ((int) $b['id'] === $bancoId) {
            $bancoObj = $b;
            break;
        }
    }
    if (!$bancoObj && !empty($bancos)) {
        $bancoObj = $bancos[0];
    }

    $selectedBancoId = $bancoObj ? (int) $bancoObj['id'] : 0;
    $bancoSlug = $bancoObj ? $bancoObj['slug'] : 'generic';

    $itens = [];
    if ($manualText !== '') {
        $itens = StatementParser::parseRawText($manualText, $bancoSlug, $mesRef, $regras);
    }

    if (empty($itens)) {
        $defaultDate = date('Y-m-d');
        for ($i = 0; $i < 3; $i++) {
            $itens[] = [
                'data_compra' => $defaultDate,
                'descricao' => '',
                'parcela_atual' => null,
                'total_parcelas' => null,
                'valor' => 0.0,
                'tipo' => 'compra',
                'responsavel_id' => null,
            ];
        }
    }

    $previewData = [
        'banco_id' => $selectedBancoId,
        'banco_slug' => $bancoSlug,
        'detected_bank' => $bancoSlug,
        'mes_referencia' => $mesRef,
        'data_vencimento' => '',
        'valor_total_pdf' => null,
        'arquivo_nome' => 'Fatura Manual (' . $mesRef . ')',
        'arquivo_hash' => hash('sha256', 'manual_batch:' . $selectedBancoId . ':' . $mesRef . ':' . microtime(true) . ':' . bin2hex(random_bytes(4))),
        'temp_file' => '',
        'itens' => $itens,
        'raw_text' => $manualText,
        'parser_used' => ($manualText !== '' ? 'manual/texto' : 'manual'),
    ];
}

// Etapa 1: Upload e leitura do arquivo (ou re-tentativa com senha em temp_file)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'parse') {
    $forcedBank = isset($_POST['banco_slug']) ? trim((string) $_POST['banco_slug']) : 'auto';
    $forcedMes = isset($_POST['mes_referencia']) ? trim((string) $_POST['mes_referencia']) : '';
    $password = isset($_POST['pdf_password']) ? (string) $_POST['pdf_password'] : '';

    $uploadDir = Database::getConfig()['upload_dir'];
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $targetPath = '';
    $origName = '';

    if (isset($_FILES['arquivo']) && $_FILES['arquivo']['error'] === UPLOAD_ERR_OK) {
        $origName = basename((string) $_FILES['arquivo']['name']);
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'csv', 'ofx'], true)) {
            $error = 'Formato não suportado. Envie arquivos .pdf, .csv ou .ofx.';
        } else {
            $tempName = 'tmp_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $targetPath = $uploadDir . DIRECTORY_SEPARATOR . $tempName;
            if (!move_uploaded_file($_FILES['arquivo']['tmp_name'], $targetPath)) {
                $error = 'Falha ao salvar o arquivo temporário na pasta uploads/.';
                $targetPath = '';
            }
        }
    } elseif (!empty($_POST['retry_temp_file'])) {
        $tempName = basename((string) $_POST['retry_temp_file']);
        $candidate = $uploadDir . DIRECTORY_SEPARATOR . $tempName;
        if (file_exists($candidate)) {
            $targetPath = $candidate;
            $origName = isset($_POST['retry_orig_name']) ? (string) $_POST['retry_orig_name'] : $tempName;
        } else {
            $error = 'Arquivo temporário expirado. Envie o PDF novamente.';
        }
    } else {
        $error = 'Selecione um arquivo PDF, CSV ou OFX para importar.';
    }

    if ($error === null && $targetPath !== '') {
        $fileHash = hash_file('sha256', $targetPath);
        $parsed = StatementParser::parseFile($targetPath, $origName, $forcedBank, $forcedMes, $password, $regras);

        if (empty($parsed['ok'])) {
            $errCode = isset($parsed['error_code']) ? $parsed['error_code'] : '';
            if ($errCode === 'PASSWORD_REQUIRED' || $errCode === 'INVALID_PASSWORD') {
                $passwordPrompt = true;
                $error = $parsed['message'];
                $previewData = [
                    'retry_temp_file' => basename($targetPath),
                    'retry_orig_name' => $origName,
                    'forced_bank' => $forcedBank,
                    'forced_mes' => $forcedMes,
                ];
            } else {
                $error = isset($parsed['message']) ? $parsed['message'] : 'Erro ao ler o arquivo.';
                @unlink($targetPath);
            }
        } else {
            $bancoObj = FinanceService::getBancoBySlug($parsed['banco_slug']);
            $selectedBancoId = $bancoObj ? (int) $bancoObj['id'] : (int) $bancos[0]['id'];

            $previewData = [
                'banco_id' => $selectedBancoId,
                'banco_slug' => $parsed['banco_slug'],
                'detected_bank' => isset($parsed['detected_bank']) ? $parsed['detected_bank'] : $parsed['banco_slug'],
                'mes_referencia' => $parsed['mes_referencia'],
                'data_vencimento' => $parsed['data_vencimento'],
                'valor_total_pdf' => $parsed['valor_total_pdf'],
                'arquivo_nome' => $origName,
                'arquivo_hash' => $fileHash,
                'temp_file' => basename($targetPath),
                'itens' => $parsed['itens'],
                'raw_text' => isset($parsed['raw_text']) ? $parsed['raw_text'] : '',
                'parser_used' => isset($parsed['parser_used']) ? $parsed['parser_used'] : '',
            ];
        }
    }
}
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Importar Fatura</h1>
    <p class="page-subtitle">Extração 100% local e gratuita via Node.js (<code>pdfjs-dist</code>) + PHP, sem gastar tokens de API.</p>
  </div>
  <a href="index.php" class="btn btn-outline">← Voltar ao Resumo</a>
</div>

<?php if ($error !== null): ?>
  <div class="alert <?php echo $passwordPrompt ? 'alert-warning' : 'alert-danger'; ?>">
    <?php echo h($error); ?>
  </div>
<?php endif; ?>

<?php if ($passwordPrompt && $previewData !== null): ?>
  <div class="card">
    <h2 class="card-title">PDF Protegido por Senha</h2>
    <p class="text-muted" style="margin-top:0;">
      Arquivo: <strong><?php echo h($previewData['retry_orig_name']); ?></strong>.
      Normalmente a senha são os primeiros dígitos do CPF do titular.
    </p>
    <form method="post" action="importar.php" class="form-grid">
      <input type="hidden" name="action" value="parse">
      <input type="hidden" name="retry_temp_file" value="<?php echo h($previewData['retry_temp_file']); ?>">
      <input type="hidden" name="retry_orig_name" value="<?php echo h($previewData['retry_orig_name']); ?>">
      <input type="hidden" name="banco_slug" value="<?php echo h($previewData['forced_bank']); ?>">
      <input type="hidden" name="mes_referencia" value="<?php echo h($previewData['forced_mes']); ?>">

      <div class="form-group">
        <label for="pdf_password">Senha do PDF</label>
        <input type="password" id="pdf_password" name="pdf_password" required autofocus placeholder="Ex: primeiros dígitos do CPF">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-primary">Desbloquear e Ler Fatura</button>
      </div>
    </form>
  </div>
<?php elseif ($previewData !== null && isset($previewData['itens'])): ?>
  <form method="post" action="importar.php">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="arquivo_nome" value="<?php echo h($previewData['arquivo_nome']); ?>">
    <input type="hidden" name="arquivo_hash" value="<?php echo h($previewData['arquivo_hash']); ?>">
    <input type="hidden" name="temp_file" value="<?php echo h($previewData['temp_file']); ?>">
    <input type="hidden" name="valor_total_pdf" value="<?php echo h($previewData['valor_total_pdf']); ?>">

    <div class="card">
      <div class="page-header" style="margin-bottom:14px;">
        <div>
          <h2 class="card-title" style="margin:0;">Prévia da Importação</h2>
          <p class="page-subtitle">
            Arquivo: <strong><?php echo h($previewData['arquivo_nome']); ?></strong>
            &middot; Parser usado: <code><?php echo h($previewData['parser_used']); ?></code>
          </p>
        </div>
        <div style="text-align:right;">
          <div>Soma selecionada: <strong id="preview-sum">R$ 0,00</strong> (<span id="preview-count">0</span> itens)</div>
          <?php if ($previewData['valor_total_pdf'] !== null): ?>
            <div class="text-muted" style="font-size:0.84rem;">
              Total detectado no PDF: <strong><?php echo h(brl($previewData['valor_total_pdf'])); ?></strong>
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="form-grid" style="margin-bottom:16px;">
        <div class="form-group">
          <label for="banco_id">Banco</label>
          <select id="banco_id" name="banco_id" required>
            <?php foreach ($bancos as $b): ?>
              <option value="<?php echo (int) $b['id']; ?>" <?php echo ((int) $b['id'] === (int) $previewData['banco_id']) ? 'selected' : ''; ?>>
                <?php echo h($b['nome']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label for="mes_referencia">Mês de Referência (Fatura)</label>
          <input type="month" id="mes_referencia" name="mes_referencia" value="<?php echo h($previewData['mes_referencia']); ?>" required>
        </div>
        <div class="form-group">
          <label for="data_vencimento">Vencimento (opcional)</label>
          <input type="date" id="data_vencimento" name="data_vencimento" value="<?php echo h($previewData['data_vencimento']); ?>">
        </div>
      </div>

      <?php if (empty($previewData['itens']) && $previewData['parser_used'] !== 'manual'): ?>
        <div class="alert alert-warning">
          Nenhuma linha de lançamento foi reconhecida automaticamente neste arquivo.
          Você pode conferir o texto bruto extraído abaixo e adicionar linhas manualmente, ou nos enviar o trecho anonimizado para ajustarmos o parser.
        </div>
      <?php endif; ?>

      <!-- Template de opções de responsáveis para o botão "+ Adicionar linha manual" -->
      <template id="resp-options-template">
        <option value="">-- Pendente --</option>
        <?php foreach ($responsaveis as $resp): ?>
          <option value="<?php echo (int) $resp['id']; ?>"><?php echo h($resp['nome']); ?></option>
        <?php endforeach; ?>
      </template>

      <div class="table-wrap">
        <table id="preview-table" data-next-index="<?php echo count($previewData['itens']); ?>">
          <thead>
            <tr>
              <th><input type="checkbox" id="preview-check-all" checked title="Marcar/Desmarcar todos"></th>
              <th>Data Compra</th>
              <th>Descrição</th>
              <th>Parcela</th>
              <th>Tipo</th>
              <th>Valor (R$)</th>
              <th>Responsável</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($previewData['itens'] as $idx => $item): ?>
              <tr>
                <td>
                  <input type="checkbox" class="js-item-include" name="items[<?php echo (int) $idx; ?>][incluir]" value="1" checked>
                </td>
                <td>
                  <input type="date" name="items[<?php echo (int) $idx; ?>][data_compra]" value="<?php echo h($item['data_compra']); ?>">
                </td>
                <td>
                  <input type="text" name="items[<?php echo (int) $idx; ?>][descricao]" value="<?php echo h($item['descricao']); ?>" style="width:100%;min-width:220px;">
                </td>
                <td style="white-space:nowrap;">
                  <input type="number" name="items[<?php echo (int) $idx; ?>][parcela_atual]" value="<?php echo h($item['parcela_atual']); ?>" min="1" placeholder="P" style="width:58px;"> /
                  <input type="number" name="items[<?php echo (int) $idx; ?>][total_parcelas]" value="<?php echo h($item['total_parcelas']); ?>" min="1" placeholder="Tot" style="width:58px;">
                </td>
                <td>
                  <select name="items[<?php echo (int) $idx; ?>][tipo]" class="js-item-tipo">
                    <option value="compra" <?php echo $item['tipo'] === 'compra' ? 'selected' : ''; ?>>Compra</option>
                    <option value="estorno" <?php echo $item['tipo'] === 'estorno' ? 'selected' : ''; ?>>Estorno</option>
                    <option value="pagamento" <?php echo $item['tipo'] === 'pagamento' ? 'selected' : ''; ?>>Pagamento</option>
                  </select>
                </td>
                <td>
                  <input type="number" step="0.01" class="js-item-valor" name="items[<?php echo (int) $idx; ?>][valor]" value="<?php echo number_format((float) $item['valor'], 2, '.', ''); ?>" style="width:110px;">
                </td>
                <td>
                  <select name="items[<?php echo (int) $idx; ?>][responsavel_id]">
                    <option value="">-- Pendente --</option>
                    <?php foreach ($responsaveis as $resp): ?>
                      <option value="<?php echo (int) $resp['id']; ?>" <?php echo ((int) $item['responsavel_id'] === (int) $resp['id']) ? 'selected' : ''; ?>>
                        <?php echo h($resp['nome']); ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div style="display:flex;justify-content:space-between;align-items:center;margin-top:16px;flex-wrap:wrap;gap:12px;">
        <button type="button" id="btn-add-preview-row" class="btn btn-outline">+ Adicionar linha manual</button>
        <div style="display:flex;gap:10px;">
          <a href="importar.php" class="btn btn-outline">Cancelar</a>
          <button type="submit" class="btn btn-success">Confirmar e Inserir no MySQL</button>
        </div>
      </div>

      <?php if ($previewData['raw_text'] !== ''): ?>
        <details class="debug-box">
          <summary>Ver texto extraído do arquivo (diagnóstico local)</summary>
          <pre><?php echo h($previewData['raw_text']); ?></pre>
        </details>
      <?php endif; ?>
    </div>
  </form>
<?php else: ?>
  <div class="card">
    <h2 class="card-title">Enviar Fatura</h2>
    <form method="post" action="importar.php" enctype="multipart/form-data">
      <input type="hidden" name="action" value="parse">

      <div class="form-grid">
        <div class="form-group">
          <label for="arquivo">Arquivo da Fatura (.pdf, .csv ou .ofx)</label>
          <input type="file" id="arquivo" name="arquivo" accept=".pdf,.csv,.ofx" required>
        </div>

        <div class="form-group">
          <label for="banco_slug">Banco</label>
          <select id="banco_slug" name="banco_slug">
            <option value="auto">Detectar automaticamente</option>
            <?php foreach ($bancos as $b): ?>
              <option value="<?php echo h($b['slug']); ?>"><?php echo h($b['nome']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="mes_referencia">Mês de Referência (opcional)</label>
          <input type="month" id="mes_referencia" name="mes_referencia" value="">
          <span class="text-muted" style="font-size:0.78rem;">Se vazio, tenta ler a data de vencimento do PDF.</span>
        </div>

        <div class="form-group">
          <label for="pdf_password">Senha do PDF (se tiver)</label>
          <input type="password" id="pdf_password" name="pdf_password" placeholder="Ex: primeiros dígitos do CPF">
        </div>
      </div>

      <div style="margin-top:18px;">
        <button type="submit" class="btn btn-primary">Ler Fatura e Gerar Prévia</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h2 class="card-title">Criar Fatura Manualmente (ou Colar Texto)</h2>
    <p class="text-muted" style="margin-top:0;">
      Útil quando o PDF oficial ainda não fechou (ex.: fatura em aberto do Santander). Você pode colar os lançamentos copiados da tela ou abrir o editor em branco para digitar linha por linha.
    </p>
    <form method="post" action="importar.php">
      <input type="hidden" name="action" value="manual_init">
      <div class="form-grid">
        <div class="form-group">
          <label for="manual_banco_id">Banco</label>
          <select id="manual_banco_id" name="banco_id" required>
            <?php foreach ($bancos as $b): ?>
              <option value="<?php echo (int) $b['id']; ?>"><?php echo h($b['nome']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label for="manual_mes_referencia">Mês de Referência</label>
          <input type="month" id="manual_mes_referencia" name="mes_referencia" value="<?php echo h(date('Y-m')); ?>" required>
        </div>
      </div>
      <div class="form-group" style="margin-top:14px;">
        <label for="manual_text">Colar lançamentos (opcional — deixe em branco para digitar na tabela)</label>
        <textarea id="manual_text" name="manual_text" rows="5" placeholder="Exemplos aceitos (uma linha por compra):&#10;03/12  SUPERMERCADO EXTRA  02/05  145,80&#10;PADARIA CENTRAL  28,50&#10;UBER TRIP  19,90"></textarea>
      </div>
      <div style="margin-top:16px;">
        <button type="submit" class="btn btn-outline">Abrir Editor Manual</button>
      </div>
    </form>
  </div>

  <div class="card">
    <h2 class="card-title">Dicas rápidas para cada banco</h2>
    <ul style="margin:0;padding-left:20px;color:#334155;">
      <li><strong>Nubank:</strong> Aceita tanto o <strong>PDF da fatura</strong> quanto o <strong>CSV / OFX</strong> exportado pelo app/web (CSV/OFX têm leitura 100% exata).</li>
      <li><strong>Banco Inter:</strong> Envie o <strong>PDF da fatura mensal</strong>. Se vier com senha (geralmente parte do CPF), informe no campo senha.</li>
      <li><strong>Santander:</strong> Envie o <strong>PDF da fatura (Santander / App Way)</strong>.</li>
      <li><strong>Regras automáticas:</strong> Após importar e classificar os gastos de <em>Eu</em>, <em>Mãe</em> ou <em>Dividido (50/50)</em>, clique em <strong>Regra</strong> para que nas próximas faturas a classificação já venha preenchida.</li>
    </ul>
  </div>
<?php endif; ?>

<?php renderFooter(); ?>
