<?php

class Database
{
    /** @var PDO|null */
    private static $pdo = null;

    /** @var array|null */
    private static $config = null;

    /**
     * @return array
     */
    public static function getConfig()
    {
        if (self::$config === null) {
            self::$config = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.php';
        }
        return self::$config;
    }

    /**
     * Conecta ao MySQL e garante que o banco, tabelas e seeds iniciais existam.
     *
     * @return PDO
     * @throws PDOException
     */
    public static function connect()
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $cfg = self::getConfig();
        $db = $cfg['db'];
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $db['host'],
            (int) $db['port'],
            $db['name'],
            $db['charset']
        );

        try {
            $pdo = new PDO($dsn, $db['user'], $db['pass'], $options);
            self::ensureSchema($pdo, $db['name']);
            self::$pdo = $pdo;
            return self::$pdo;
        } catch (PDOException $e) {
            // Erro 1049: Unknown database -> cria o banco e tabelas automaticamente
            $code = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : (int) $e->getCode();
            if ($code === 1049 || strpos($e->getMessage(), 'Unknown database') !== false) {
                $baseDsn = sprintf(
                    'mysql:host=%s;port=%d;charset=%s',
                    $db['host'],
                    (int) $db['port'],
                    $db['charset']
                );
                $rootPdo = new PDO($baseDsn, $db['user'], $db['pass'], $options);
                $safeDbName = str_replace('`', '', $db['name']);
                $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $rootPdo->exec("USE `{$safeDbName}`");
                self::runSchemaSql($rootPdo, $db['name']);

                $pdo = new PDO($dsn, $db['user'], $db['pass'], $options);
                self::$pdo = $pdo;
                return self::$pdo;
            }
            throw $e;
        }
    }

    /**
     * Verifica se o servidor MySQL está ativo e acessível.
     *
     * @return array{ok:bool, error:?string}
     */
    public static function checkStatus()
    {
        try {
            self::connect();
            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Garante que as tabelas principais existam mesmo se o banco foi criado manualmente vazio.
     *
     * @param PDO $pdo
     * @param string $dbName
     * @return void
     */
    private static function ensureSchema(PDO $pdo, $dbName)
    {
        $stmt = $pdo->query("SHOW TABLES LIKE 'bancos'");
        $exists = $stmt->fetchColumn();
        if (!$exists) {
            self::runSchemaSql($pdo, $dbName);
            return;
        }

        $stmtMembros = $pdo->query("SHOW TABLES LIKE 'responsavel_rateio_membros'");
        if (!$stmtMembros->fetchColumn()) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS responsavel_rateio_membros (
                  compartilhado_id INT NOT NULL,
                  membro_id INT NOT NULL,
                  PRIMARY KEY (compartilhado_id, membro_id),
                  CONSTRAINT fk_rateio_comp FOREIGN KEY (compartilhado_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
                  CONSTRAINT fk_rateio_membro FOREIGN KEY (membro_id) REFERENCES responsaveis(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        $stmtSal = $pdo->query("SHOW TABLES LIKE 'salarios_mensais'");
        if (!$stmtSal->fetchColumn()) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS salarios_mensais (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  mes_referencia CHAR(7) NOT NULL UNIQUE,
                  valor_salario DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
                  observacao VARCHAR(255) NULL,
                  atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }

        $stmtAcresc = $pdo->query("SHOW TABLES LIKE 'salario_acrescimos'");
        if (!$stmtAcresc->fetchColumn()) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS salario_acrescimos (
                  id INT AUTO_INCREMENT PRIMARY KEY,
                  mes_referencia CHAR(7) NOT NULL,
                  tipo VARCHAR(40) NOT NULL DEFAULT 'renda_extra',
                  descricao VARCHAR(120) NOT NULL,
                  valor DECIMAL(10, 2) NOT NULL,
                  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX idx_acresc_mes (mes_referencia)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
        }
    }

    /**
     * Executa o arquivo database/schema.sql.
     *
     * @param PDO $pdo
     * @param string $dbName
     * @return void
     */
    private static function runSchemaSql(PDO $pdo, $dbName)
    {
        $schemaPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql';
        if (!file_exists($schemaPath)) {
            return;
        }
        $sql = file_get_contents($schemaPath);
        // Remove CREATE DATABASE / USE hardcoded name if configured name differs
        $safeDbName = str_replace('`', '', $dbName);
        $sql = preg_replace('/CREATE\s+DATABASE\s+IF\s+NOT\s+EXISTS\s+`?gerenciador_financas`?[^;]*;/i', '', $sql);
        $sql = preg_replace('/USE\s+`?gerenciador_financas`?\s*;/i', "USE `{$safeDbName}`;", $sql);

        $statements = array_filter(array_map('trim', explode(';', $sql)));
        foreach ($statements as $stmtSql) {
            if ($stmtSql !== '') {
                $pdo->exec($stmtSql);
            }
        }
    }
}
