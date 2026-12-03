CREATE DATABASE IF NOT EXISTS gerenciador_financas
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE gerenciador_financas;

CREATE TABLE IF NOT EXISTS bancos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(30) NOT NULL UNIQUE,
  nome VARCHAR(60) NOT NULL,
  cor_hex VARCHAR(10) NOT NULL DEFAULT '#334155'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS responsaveis (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(60) NOT NULL UNIQUE,
  tipo ENUM('individual', 'compartilhado') NOT NULL DEFAULT 'individual',
  cor_hex VARCHAR(10) NOT NULL DEFAULT '#2563EB'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS faturas (
  id INT AUTO_INCREMENT PRIMARY KEY,
  banco_id INT NOT NULL,
  mes_referencia CHAR(7) NOT NULL,
  data_vencimento DATE NULL,
  valor_total_pdf DECIMAL(10, 2) NULL,
  arquivo_nome VARCHAR(255) NOT NULL,
  arquivo_hash CHAR(64) NOT NULL UNIQUE,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_faturas_banco FOREIGN KEY (banco_id) REFERENCES bancos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS lancamentos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  fatura_id INT NOT NULL,
  data_compra DATE NULL,
  descricao VARCHAR(255) NOT NULL,
  parcela_atual SMALLINT NULL,
  total_parcelas SMALLINT NULL,
  valor DECIMAL(10, 2) NOT NULL,
  tipo ENUM('compra', 'estorno', 'pagamento') NOT NULL DEFAULT 'compra',
  responsavel_id INT NULL,
  observacao VARCHAR(255) NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_lanc_fatura (fatura_id),
  INDEX idx_lanc_resp (responsavel_id),
  INDEX idx_lanc_data (data_compra),
  CONSTRAINT fk_lanc_fatura FOREIGN KEY (fatura_id) REFERENCES faturas(id) ON DELETE CASCADE,
  CONSTRAINT fk_lanc_resp FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS regras_responsavel (
  id INT AUTO_INCREMENT PRIMARY KEY,
  padrao VARCHAR(120) NOT NULL UNIQUE,
  responsavel_id INT NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_regra_resp FOREIGN KEY (responsavel_id) REFERENCES responsaveis(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS responsavel_rateio_membros (
  compartilhado_id INT NOT NULL,
  membro_id INT NOT NULL,
  PRIMARY KEY (compartilhado_id, membro_id),
  CONSTRAINT fk_rateio_comp FOREIGN KEY (compartilhado_id) REFERENCES responsaveis(id) ON DELETE CASCADE,
  CONSTRAINT fk_rateio_membro FOREIGN KEY (membro_id) REFERENCES responsaveis(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salarios_mensais (
  id INT AUTO_INCREMENT PRIMARY KEY,
  mes_referencia CHAR(7) NOT NULL UNIQUE,
  valor_salario DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
  observacao VARCHAR(255) NULL,
  atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS salario_acrescimos (
  id INT AUTO_INCREMENT PRIMARY KEY,
  mes_referencia CHAR(7) NOT NULL,
  tipo VARCHAR(40) NOT NULL DEFAULT 'renda_extra',
  descricao VARCHAR(120) NOT NULL,
  valor DECIMAL(10, 2) NOT NULL,
  criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_acresc_mes (mes_referencia)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bancos (slug, nome, cor_hex) VALUES
  ('inter', 'Banco Inter', '#FF7A00'),
  ('nubank', 'Nubank', '#820AD1'),
  ('santander', 'Santander', '#EC0000');

INSERT IGNORE INTO responsaveis (nome, tipo, cor_hex) VALUES
  ('Eu', 'individual', '#2563EB'),
  ('Mãe', 'individual', '#DB2777'),
  ('Dividido (50/50)', 'compartilhado', '#059669');
