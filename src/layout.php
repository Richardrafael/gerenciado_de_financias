<?php

/**
 * Escapa texto para HTML.
 *
 * @param mixed $val
 * @return string
 */
function h($val)
{
    return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
}

/**
 * Formata valor numérico em Reais (R$ 1.234,56).
 *
 * @param float|int|string $val
 * @return string
 */
function brl($val)
{
    return 'R$ ' . number_format((float) $val, 2, ',', '.');
}

/**
 * Formata data YYYY-MM-DD para DD/MM/YYYY.
 *
 * @param string|null $date
 * @return string
 */
function brDate($date)
{
    if (empty($date)) {
        return '-';
    }
    $ts = strtotime((string) $date);
    return $ts ? date('d/m/Y', $ts) : (string) $date;
}

/**
 * Renderiza o cabeçalho HTML da aplicação.
 *
 * @param string $title
 * @param string $activeNav ('dashboard', 'importar', 'faturas', 'regras')
 * @return void
 */
function renderHeader($title, $activeNav = 'dashboard')
{
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo h($title); ?> - Gerenciador de Faturas</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
  <header class="topbar">
    <div class="topbar-inner">
      <a href="index.php" class="brand" style="text-decoration:none;">
        <span class="brand-dot"></span>
        <span>Gerenciador de Faturas</span>
      </a>
      <nav class="nav">
        <a href="index.php" class="<?php echo $activeNav === 'dashboard' ? 'active' : ''; ?>">Resumo Mensal</a>
        <a href="importar.php" class="<?php echo $activeNav === 'importar' ? 'active' : ''; ?>">Importar Fatura</a>
        <a href="faturas.php" class="<?php echo $activeNav === 'faturas' ? 'active' : ''; ?>">Faturas</a>
        <a href="salario.php" class="<?php echo $activeNav === 'salario' ? 'active' : ''; ?>">Salário</a>
        <a href="regras.php" class="<?php echo $activeNav === 'regras' ? 'active' : ''; ?>">Regras &amp; Pessoas</a>
      </nav>
    </div>
  </header>
  <main class="container">
    <?php
}

/**
 * Renderiza o rodapé HTML.
 *
 * @return void
 */
function renderFooter()
{
    ?>
  </main>
  <script src="assets/app.js"></script>
</body>
</html>
    <?php
}

/**
 * Renderiza instrução amigável caso o MySQL do XAMPP esteja desligado.
 *
 * @param string $errorMsg
 * @return void
 */
function renderMysqlOfflineCard($errorMsg)
{
    ?>
    <div class="alert alert-warning">
      <strong>MySQL do XAMPP está desligado ou inacessível.</strong>
      <p style="margin:8px 0 0;">
        Abra o <strong>XAMPP Control Panel</strong> e clique em <strong>Start</strong> na linha do <strong>MySQL</strong>.
        Assim que o MySQL estiver verde, recarregue esta página — o banco <code>gerenciador_financas</code>, as tabelas e os bancos (Inter, Nubank, Santander) serão criados automaticamente.
      </p>
      <p style="margin:8px 0 0;font-size:0.84rem;opacity:0.85;">Detalhe técnico: <?php echo h($errorMsg); ?></p>
    </div>
    <?php
}
