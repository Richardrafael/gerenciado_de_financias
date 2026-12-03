<?php

class FinanceService
{
    /**
     * @return array
     */
    public static function getBancos()
    {
        $pdo = Database::connect();
        return $pdo->query('SELECT * FROM bancos ORDER BY nome ASC')->fetchAll();
    }

    /**
     * @param string $slug
     * @return array|null
     */
    public static function getBancoBySlug($slug)
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare('SELECT * FROM bancos WHERE slug = ? LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    /**
     * @return array
     */
    public static function getResponsaveis()
    {
        $pdo = Database::connect();
        $rows = $pdo->query("SELECT * FROM responsaveis ORDER BY FIELD(tipo, 'individual', 'compartilhado'), id ASC")->fetchAll();

        $membersByComp = [];
        $memberRows = $pdo->query('SELECT compartilhado_id, membro_id FROM responsavel_rateio_membros ORDER BY membro_id ASC')->fetchAll();
        foreach ($memberRows as $mr) {
            $cid = (int) $mr['compartilhado_id'];
            $mid = (int) $mr['membro_id'];
            if (!isset($membersByComp[$cid])) {
                $membersByComp[$cid] = [];
            }
            $membersByComp[$cid][] = $mid;
        }

        foreach ($rows as $idx => $r) {
            $rid = (int) $r['id'];
            $rows[$idx]['membros_ids'] = isset($membersByComp[$rid]) ? $membersByComp[$rid] : [];
        }

        return $rows;
    }

    /**
     * Salva os participantes individuais vinculados a um perfil de rateio compartilhado.
     *
     * @param int $compartilhadoId
     * @param array $membroIds
     * @return void
     */
    public static function saveRateioMembros($compartilhadoId, array $membroIds)
    {
        $pdo = Database::connect();
        $compId = (int) $compartilhadoId;

        $indRows = $pdo->query("SELECT id FROM responsaveis WHERE tipo = 'individual'")->fetchAll();
        $validIndSet = [];
        foreach ($indRows as $ir) {
            $validIndSet[(int) $ir['id']] = true;
        }

        $cleanIds = [];
        foreach ($membroIds as $mid) {
            $id = (int) $mid;
            if ($id > 0 && $id !== $compId && isset($validIndSet[$id]) && !in_array($id, $cleanIds, true)) {
                $cleanIds[] = $id;
            }
        }

        $del = $pdo->prepare('DELETE FROM responsavel_rateio_membros WHERE compartilhado_id = ?');
        $del->execute([$compId]);

        if (!empty($cleanIds)) {
            $ins = $pdo->prepare('INSERT INTO responsavel_rateio_membros (compartilhado_id, membro_id) VALUES (?, ?)');
            foreach ($cleanIds as $mid) {
                $ins->execute([$compId, $mid]);
            }
        }
    }

    /**
     * @return array
     */
    public static function getRegras()
    {
        $pdo = Database::connect();
        $sql = 'SELECT r.*, resp.nome AS responsavel_nome, resp.cor_hex AS responsavel_cor
                FROM regras_responsavel r
                INNER JOIN responsaveis resp ON resp.id = r.responsavel_id
                ORDER BY r.padrao ASC';
        return $pdo->query($sql)->fetchAll();
    }

    /**
     * @param string $descricao
     * @param array $regras
     * @return int|null
     */
    public static function matchResponsavelByRules($descricao, array $regras)
    {
        foreach ($regras as $regra) {
            $padrao = isset($regra['padrao']) ? trim((string) $regra['padrao']) : '';
            if ($padrao !== '' && mb_stripos((string) $descricao, $padrao, 0, 'UTF-8') !== false) {
                return (int) $regra['responsavel_id'];
            }
        }
        return null;
    }

    /**
     * Lista meses disponíveis nas faturas cadastradas (YYYY-MM) em ordem decrescente.
     *
     * @return array
     */
    public static function getAvailableMonths()
    {
        $pdo = Database::connect();
        $rows = $pdo->query('SELECT DISTINCT mes_referencia FROM faturas ORDER BY mes_referencia DESC')->fetchAll();
        $months = [];
        foreach ($rows as $r) {
            $months[] = $r['mes_referencia'];
        }
        return $months;
    }

    /**
     * Salva uma fatura e seus lançamentos em uma transação MySQL.
     *
     * @param array $faturaData
     * @param array $itens
     * @return array{ok:bool, fatura_id?:int, count?:int, message?:string}
     */
    public static function saveFatura(array $faturaData, array $itens)
    {
        $pdo = Database::connect();

        // Verifica duplicidade pelo hash antes
        $check = $pdo->prepare('SELECT id, mes_referencia FROM faturas WHERE arquivo_hash = ? LIMIT 1');
        $check->execute([$faturaData['arquivo_hash']]);
        $existing = $check->fetch();
        if ($existing) {
            return [
                'ok' => false,
                'message' => 'Esta fatura já foi importada anteriormente (Fatura #' . $existing['id'] . ' - ' . $existing['mes_referencia'] . '). Se quiser reimportar, exclua a fatura antiga na aba Faturas.',
            ];
        }

        $pdo->beginTransaction();
        try {
            $stmtFat = $pdo->prepare(
                'INSERT INTO faturas (banco_id, mes_referencia, data_vencimento, valor_total_pdf, arquivo_nome, arquivo_hash)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmtFat->execute([
                (int) $faturaData['banco_id'],
                $faturaData['mes_referencia'],
                !empty($faturaData['data_vencimento']) ? $faturaData['data_vencimento'] : null,
                isset($faturaData['valor_total_pdf']) && $faturaData['valor_total_pdf'] !== '' ? (float) $faturaData['valor_total_pdf'] : null,
                $faturaData['arquivo_nome'],
                $faturaData['arquivo_hash'],
            ]);

            $faturaId = (int) $pdo->lastInsertId();

            $stmtItem = $pdo->prepare(
                'INSERT INTO lancamentos (fatura_id, data_compra, descricao, parcela_atual, total_parcelas, valor, tipo, responsavel_id, observacao)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            $inserted = 0;
            foreach ($itens as $item) {
                $desc = trim((string) (isset($item['descricao']) ? $item['descricao'] : ''));
                if ($desc === '') {
                    continue;
                }
                $dataCompra = !empty($item['data_compra']) ? $item['data_compra'] : null;
                $parcelaAtual = !empty($item['parcela_atual']) ? (int) $item['parcela_atual'] : null;
                $totalParcelas = !empty($item['total_parcelas']) ? (int) $item['total_parcelas'] : null;
                $valor = isset($item['valor']) ? (float) $item['valor'] : 0.0;
                $tipo = isset($item['tipo']) && in_array($item['tipo'], ['compra', 'estorno', 'pagamento'], true) ? $item['tipo'] : 'compra';
                $respId = !empty($item['responsavel_id']) ? (int) $item['responsavel_id'] : null;
                $obs = isset($item['observacao']) && trim((string) $item['observacao']) !== '' ? trim((string) $item['observacao']) : null;

                $stmtItem->execute([
                    $faturaId,
                    $dataCompra,
                    mb_substr($desc, 0, 255, 'UTF-8'),
                    $parcelaAtual,
                    $totalParcelas,
                    $valor,
                    $tipo,
                    $respId,
                    $obs,
                ]);
                $inserted++;
            }

            $pdo->commit();

            return [
                'ok' => true,
                'fatura_id' => $faturaId,
                'count' => $inserted,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'ok' => false,
                'message' => 'Erro ao gravar no MySQL: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Insere um lançamento manual agrupando-o numa fatura "Lançamentos Manuais" por banco e mês.
     *
     * @param array $data
     * @return array{ok:bool, id?:int, fatura_id?:int, message?:string}
     */
    public static function addManualLancamento(array $data)
    {
        $pdo = Database::connect();

        $bancoId = isset($data['banco_id']) ? (int) $data['banco_id'] : 0;
        $mesRef = isset($data['mes_referencia']) ? trim((string) $data['mes_referencia']) : '';
        $desc = isset($data['descricao']) ? trim((string) $data['descricao']) : '';
        $rawValor = isset($data['valor']) ? str_replace(',', '.', trim((string) $data['valor'])) : '';
        $valorNum = is_numeric($rawValor) ? (float) $rawValor : 0.0;
        $tipo = isset($data['tipo']) && in_array($data['tipo'], ['compra', 'estorno', 'pagamento'], true) ? $data['tipo'] : 'compra';

        if ($bancoId <= 0) {
            return ['ok' => false, 'message' => 'Selecione um banco válido.'];
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $mesRef)) {
            return ['ok' => false, 'message' => 'Informe um mês de referência válido (AAAA-MM).'];
        }
        if ($desc === '') {
            return ['ok' => false, 'message' => 'Informe a descrição do lançamento.'];
        }
        if (abs($valorNum) < 0.01) {
            return ['ok' => false, 'message' => 'Informe um valor maior que zero.'];
        }

        $valor = ParserUtils::normalizeSign($valorNum, $tipo);
        $dataCompra = isset($data['data_compra']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $data['data_compra']))
            ? trim((string) $data['data_compra'])
            : ($mesRef . '-01');
        $parcelaAtual = !empty($data['parcela_atual']) && (int) $data['parcela_atual'] > 0 ? (int) $data['parcela_atual'] : null;
        $totalParcelas = !empty($data['total_parcelas']) && (int) $data['total_parcelas'] > 0 ? (int) $data['total_parcelas'] : null;
        $respId = !empty($data['responsavel_id']) && (int) $data['responsavel_id'] > 0 ? (int) $data['responsavel_id'] : null;

        $manualHash = hash('sha256', 'manual:' . $bancoId . ':' . $mesRef);

        $pdo->beginTransaction();
        try {
            $stmtFind = $pdo->prepare('SELECT id FROM faturas WHERE arquivo_hash = ? LIMIT 1');
            $stmtFind->execute([$manualHash]);
            $faturaId = $stmtFind->fetchColumn();

            if (!$faturaId) {
                $stmtFat = $pdo->prepare(
                    'INSERT INTO faturas (banco_id, mes_referencia, data_vencimento, valor_total_pdf, arquivo_nome, arquivo_hash)
                     VALUES (?, ?, NULL, NULL, ?, ?)'
                );
                $stmtFat->execute([
                    $bancoId,
                    $mesRef,
                    'Lançamentos Manuais (' . $mesRef . ')',
                    $manualHash,
                ]);
                $faturaId = (int) $pdo->lastInsertId();
            } else {
                $faturaId = (int) $faturaId;
            }

            $stmtItem = $pdo->prepare(
                'INSERT INTO lancamentos (fatura_id, data_compra, descricao, parcela_atual, total_parcelas, valor, tipo, responsavel_id, observacao)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)'
            );
            $stmtItem->execute([
                $faturaId,
                $dataCompra,
                mb_substr($desc, 0, 255, 'UTF-8'),
                $parcelaAtual,
                $totalParcelas,
                $valor,
                $tipo,
                $respId,
            ]);
            $lancId = (int) $pdo->lastInsertId();

            $pdo->commit();

            return [
                'ok' => true,
                'id' => $lancId,
                'fatura_id' => $faturaId,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return [
                'ok' => false,
                'message' => 'Erro ao salvar lançamento manual: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Busca lançamentos e calcula totais do mês (e detalhamento por banco).
     *
     * @param string $mesReferencia
     * @param int|null $bancoId
     * @return array
     */
    public static function getMonthlyDashboard($mesReferencia, $bancoId = null)
    {
        $pdo = Database::connect();
        $responsaveis = self::getResponsaveis();
        $bancos = self::getBancos();

        $sql = 'SELECT l.*, f.mes_referencia, f.banco_id, b.nome AS banco_nome, b.slug AS banco_slug, b.cor_hex AS banco_cor,
                       r.nome AS responsavel_nome, r.tipo AS responsavel_tipo, r.cor_hex AS responsavel_cor
                FROM lancamentos l
                INNER JOIN faturas f ON f.id = l.fatura_id
                INNER JOIN bancos b ON b.id = f.banco_id
                LEFT JOIN responsaveis r ON r.id = l.responsavel_id
                WHERE f.mes_referencia = ?';
        $params = [$mesReferencia];

        if ($bancoId !== null && $bancoId > 0) {
            $sql .= ' AND f.banco_id = ?';
            $params[] = (int) $bancoId;
        }

        $sql .= ' ORDER BY l.data_compra DESC, l.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        // Sempre calcula a matriz por banco usando todas as faturas do mês selecionado
        if ($bancoId !== null && $bancoId > 0) {
            $stmtAll = $pdo->prepare(
                'SELECT l.*, f.mes_referencia, f.banco_id, b.nome AS banco_nome, b.slug AS banco_slug, b.cor_hex AS banco_cor,
                        r.nome AS responsavel_nome, r.tipo AS responsavel_tipo, r.cor_hex AS responsavel_cor
                 FROM lancamentos l
                 INNER JOIN faturas f ON f.id = l.fatura_id
                 INNER JOIN bancos b ON b.id = f.banco_id
                 LEFT JOIN responsaveis r ON r.id = l.responsavel_id
                 WHERE f.mes_referencia = ?'
            );
            $stmtAll->execute([$mesReferencia]);
            $allMonthRows = $stmtAll->fetchAll();
        } else {
            $allMonthRows = $rows;
        }

        $summary = self::computeDashboardFromRows($rows, $responsaveis, $bancos);
        $monthBreakdown = self::computeDashboardFromRows($allMonthRows, $responsaveis, $bancos);

        return [
            'rows' => $rows,
            'responsaveis' => $responsaveis,
            'bancos' => $bancos,
            'summary' => $summary,
            'by_bank' => $monthBreakdown['by_bank'],
        ];
    }

    /**
     * Calcula totais líquidos por responsável (somando compras e estornos; ignorando pagamentos de fatura),
     * dividindo itens compartilhados igualmente entre todos os responsáveis individuais.
     *
     * @param array $rows
     * @param array $responsaveis
     * @param array $bancos
     * @return array
     */
    public static function computeDashboardFromRows(array $rows, array $responsaveis, array $bancos)
    {
        $individuals = [];
        $sharedIds = [];
        $respById = [];

        foreach ($responsaveis as $r) {
            $rid = (int) $r['id'];
            $respById[$rid] = $r;
            if ($r['tipo'] === 'compartilhado') {
                $sharedIds[$rid] = $r;
            } else {
                $individuals[$rid] = [
                    'id' => $rid,
                    'nome' => $r['nome'],
                    'cor_hex' => $r['cor_hex'],
                    'direto' => 0.0,
                    'rateio' => 0.0,
                    'total' => 0.0,
                    'qtd' => 0,
                ];
            }
        }

        $allIndividualIds = array_keys($individuals);
        $sharedTargets = [];
        foreach ($sharedIds as $srid => $sr) {
            $targets = [];
            if (!empty($sr['membros_ids']) && is_array($sr['membros_ids'])) {
                foreach ($sr['membros_ids'] as $mid) {
                    $tid = (int) $mid;
                    if (isset($individuals[$tid]) && !in_array($tid, $targets, true)) {
                        $targets[] = $tid;
                    }
                }
            }
            $sharedTargets[$srid] = !empty($targets) ? $targets : $allIndividualIds;
        }
        $totalDespesas = 0.0;
        $totalPagamentos = 0.0;
        $totalCompartilhado = 0.0;
        $totalPendente = 0.0;
        $qtdPendente = 0;

        $byBank = [];
        foreach ($bancos as $b) {
            $bid = (int) $b['id'];
            $byBank[$bid] = [
                'id' => $bid,
                'slug' => $b['slug'],
                'nome' => $b['nome'],
                'cor_hex' => $b['cor_hex'],
                'total' => 0.0,
                'pendente' => 0.0,
                'compartilhado' => 0.0,
                'por_pessoa' => [],
            ];
            foreach ($individuals as $rid => $ind) {
                $byBank[$bid]['por_pessoa'][$rid] = 0.0;
            }
        }

        foreach ($rows as $row) {
            $valor = (float) $row['valor'];
            $tipo = isset($row['tipo']) ? $row['tipo'] : 'compra';

            if ($tipo === 'pagamento') {
                $totalPagamentos += abs($valor);
                continue;
            }

            $totalDespesas += $valor;
            $bid = isset($row['banco_id']) ? (int) $row['banco_id'] : 0;
            if (isset($byBank[$bid])) {
                $byBank[$bid]['total'] += $valor;
            }

            $rid = !empty($row['responsavel_id']) ? (int) $row['responsavel_id'] : null;
            if ($rid === null || !isset($respById[$rid])) {
                $totalPendente += $valor;
                $qtdPendente++;
                if (isset($byBank[$bid])) {
                    $byBank[$bid]['pendente'] += $valor;
                }
                continue;
            }

            if (isset($sharedIds[$rid])) {
                $totalCompartilhado += $valor;
                if (isset($byBank[$bid])) {
                    $byBank[$bid]['compartilhado'] += $valor;
                }
                $targets = isset($sharedTargets[$rid]) ? $sharedTargets[$rid] : $allIndividualIds;
                $targetCount = count($targets);
                if ($targetCount > 0) {
                    $share = $valor / $targetCount;
                    foreach ($targets as $indId) {
                        $individuals[$indId]['rateio'] += $share;
                        $individuals[$indId]['total'] += $share;
                        if (isset($byBank[$bid])) {
                            $byBank[$bid]['por_pessoa'][$indId] += $share;
                        }
                    }
                }
            } elseif (isset($individuals[$rid])) {
                $individuals[$rid]['direto'] += $valor;
                $individuals[$rid]['total'] += $valor;
                $individuals[$rid]['qtd']++;
                if (isset($byBank[$bid])) {
                    $byBank[$bid]['por_pessoa'][$rid] += $valor;
                }
            }
        }

        return [
            'total_despesas' => round($totalDespesas, 2),
            'total_pagamentos' => round($totalPagamentos, 2),
            'total_compartilhado' => round($totalCompartilhado, 2),
            'total_pendente' => round($totalPendente, 2),
            'qtd_pendente' => $qtdPendente,
            'individuals' => $individuals,
            'by_bank' => $byBank,
        ];
    }

    /**
     * Aplica todas as regras cadastradas aos lançamentos que ainda estão sem responsável.
     *
     * @return int Número de lançamentos atualizados
     */
    public static function applyRulesToPending()
    {
        $pdo = Database::connect();
        $regras = self::getRegras();
        if (empty($regras)) {
            return 0;
        }

        $pending = $pdo->query('SELECT id, descricao FROM lancamentos WHERE responsavel_id IS NULL')->fetchAll();
        $stmt = $pdo->prepare('UPDATE lancamentos SET responsavel_id = ? WHERE id = ?');
        $updated = 0;

        foreach ($pending as $row) {
            $respId = self::matchResponsavelByRules($row['descricao'], $regras);
            if ($respId !== null) {
                $stmt->execute([$respId, (int) $row['id']]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Lista todas as faturas importadas com contagem de itens e soma de despesas.
     *
     * @return array
     */
    public static function listFaturas()
    {
        $pdo = Database::connect();
        $sql = "SELECT f.*, b.nome AS banco_nome, b.slug AS banco_slug, b.cor_hex AS banco_cor,
                       COUNT(l.id) AS qtd_itens,
                       COALESCE(SUM(CASE WHEN l.tipo <> 'pagamento' THEN l.valor ELSE 0 END), 0) AS total_lancado,
                       COALESCE(SUM(CASE WHEN l.tipo <> 'pagamento' AND l.responsavel_id IS NULL THEN 1 ELSE 0 END), 0) AS qtd_pendentes
                FROM faturas f
                INNER JOIN bancos b ON b.id = f.banco_id
                LEFT JOIN lancamentos l ON l.fatura_id = f.id
                GROUP BY f.id
                ORDER BY f.mes_referencia DESC, f.id DESC";
        return $pdo->query($sql)->fetchAll();
    }

    /**
     * Exclui uma fatura (e seus lançamentos via ON DELETE CASCADE).
     *
     * @param int $faturaId
     * @return bool
     */
    public static function deleteFatura($faturaId)
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare('DELETE FROM faturas WHERE id = ?');
        return $stmt->execute([(int) $faturaId]);
    }

    /**
     * Busca o salário base, acréscimos e renda total do mês.
     *
     * @param string $mesReferencia
     * @return array
     */
    public static function getSalarySummary($mesReferencia)
    {
        $pdo = Database::connect();

        $stmtSal = $pdo->prepare('SELECT * FROM salarios_mensais WHERE mes_referencia = ? LIMIT 1');
        $stmtSal->execute([$mesReferencia]);
        $salRow = $stmtSal->fetch();

        $stmtExt = $pdo->prepare('SELECT * FROM salario_acrescimos WHERE mes_referencia = ? ORDER BY id DESC');
        $stmtExt->execute([$mesReferencia]);
        $acrescimos = $stmtExt->fetchAll();

        $ultimoSalario = $pdo->query('SELECT mes_referencia, valor_salario, observacao FROM salarios_mensais ORDER BY mes_referencia DESC LIMIT 1')->fetch();

        $salarioBase = $salRow ? (float) $salRow['valor_salario'] : 0.0;
        $totalAcrescimos = 0.0;
        foreach ($acrescimos as $a) {
            $totalAcrescimos += (float) $a['valor'];
        }

        return [
            'mes_referencia' => $mesReferencia,
            'salario_base' => round($salarioBase, 2),
            'observacao' => $salRow ? (string) $salRow['observacao'] : '',
            'acrescimos' => $acrescimos,
            'total_acrescimos' => round($totalAcrescimos, 2),
            'renda_total' => round($salarioBase + $totalAcrescimos, 2),
            'has_record' => (bool) $salRow,
            'ultimo_salario' => $ultimoSalario ? $ultimoSalario : null,
        ];
    }

    /**
     * Salva ou atualiza o salário base de um mês (YYYY-MM).
     *
     * @param string $mesReferencia
     * @param mixed $valorSalario
     * @param string $observacao
     * @return array{ok:bool, message?:string}
     */
    public static function saveMonthlySalary($mesReferencia, $valorSalario, $observacao = '')
    {
        $mesRef = trim((string) $mesReferencia);
        if (!preg_match('/^\d{4}-\d{2}$/', $mesRef)) {
            return ['ok' => false, 'message' => 'Informe um mês de referência válido (AAAA-MM).'];
        }

        $cleanVal = str_replace(',', '.', trim((string) $valorSalario));
        if (!is_numeric($cleanVal) || (float) $cleanVal < 0) {
            return ['ok' => false, 'message' => 'Informe um valor de salário válido (maior ou igual a zero).'];
        }

        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'INSERT INTO salarios_mensais (mes_referencia, valor_salario, observacao)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE valor_salario = VALUES(valor_salario), observacao = VALUES(observacao)'
        );
        $obsTrim = trim((string) $observacao);
        $stmt->execute([
            $mesRef,
            round((float) $cleanVal, 2),
            $obsTrim !== '' ? mb_substr($obsTrim, 0, 255, 'UTF-8') : null,
        ]);

        return ['ok' => true];
    }

    /**
     * Adiciona um acréscimo ao salário do mês (13º, renda extra, bônus, férias, outros).
     *
     * @param string $mesReferencia
     * @param string $tipo
     * @param string $descricao
     * @param mixed $valor
     * @return array{ok:bool, id?:int, message?:string}
     */
    public static function addSalaryExtra($mesReferencia, $tipo, $descricao, $valor)
    {
        $mesRef = trim((string) $mesReferencia);
        if (!preg_match('/^\d{4}-\d{2}$/', $mesRef)) {
            return ['ok' => false, 'message' => 'Informe um mês de referência válido (AAAA-MM).'];
        }

        $allowedTipos = ['decimo_terceiro', 'renda_extra', 'bonus', 'ferias', 'outros'];
        $tipoClean = in_array($tipo, $allowedTipos, true) ? $tipo : 'renda_extra';

        $descClean = trim((string) $descricao);
        if ($descClean === '') {
            return ['ok' => false, 'message' => 'Informe a descrição do acréscimo.'];
        }

        $cleanVal = str_replace(',', '.', trim((string) $valor));
        if (!is_numeric($cleanVal) || (float) $cleanVal < 0.01) {
            return ['ok' => false, 'message' => 'Informe um valor maior que zero para o acréscimo.'];
        }

        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'INSERT INTO salario_acrescimos (mes_referencia, tipo, descricao, valor) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $mesRef,
            $tipoClean,
            mb_substr($descClean, 0, 120, 'UTF-8'),
            round((float) $cleanVal, 2),
        ]);

        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /**
     * Exclui um acréscimo salarial pelo ID.
     *
     * @param int $id
     * @return bool
     */
    public static function deleteSalaryExtra($id)
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare('DELETE FROM salario_acrescimos WHERE id = ?');
        return $stmt->execute([(int) $id]);
    }

    /**
     * Calcula quanto da renda (salário + acréscimos) a fatura consome no mês.
     *
     * @param float $salarioBase
     * @param array $acrescimos
     * @param float $valorFatura
     * @return array{salario_base:float, total_acrescimos:float, renda_total:float, valor_fatura:float, saldo_restante:float, saldo_so_salario:float, pct_renda_total:float, pct_so_salario:float}
     */
    public static function computeSalaryImpact($salarioBase, array $acrescimos, $valorFatura)
    {
        $sal = round(max(0.0, (float) $salarioBase), 2);
        $totalAcresc = 0.0;
        foreach ($acrescimos as $a) {
            if (is_array($a) && isset($a['valor'])) {
                $totalAcresc += (float) $a['valor'];
            } elseif (is_numeric($a)) {
                $totalAcresc += (float) $a;
            }
        }
        $totalAcresc = round($totalAcresc, 2);
        $rendaTotal = round($sal + $totalAcresc, 2);
        $fatura = round((float) $valorFatura, 2);

        $saldoRestante = round($rendaTotal - $fatura, 2);
        $saldoSoSalario = round($sal - $fatura, 2);

        $pctRendaTotal = ($rendaTotal > 0.0) ? round(($fatura / $rendaTotal) * 100, 1) : 0.0;
        $pctSoSalario = ($sal > 0.0) ? round(($fatura / $sal) * 100, 1) : 0.0;

        return [
            'salario_base' => $sal,
            'total_acrescimos' => $totalAcresc,
            'renda_total' => $rendaTotal,
            'valor_fatura' => $fatura,
            'saldo_restante' => $saldoRestante,
            'saldo_so_salario' => $saldoSoSalario,
            'pct_renda_total' => $pctRendaTotal,
            'pct_so_salario' => $pctSoSalario,
        ];
    }
}
