(function () {
  function showToast(msg) {
    let el = document.getElementById('app-toast');
    if (!el) {
      el = document.createElement('div');
      el.id = 'app-toast';
      el.className = 'toast';
      document.body.appendChild(el);
    }
    el.textContent = msg;
    el.classList.add('show');
    clearTimeout(el._timer);
    el._timer = setTimeout(function () {
      el.classList.remove('show');
    }, 2400);
  }

  function formatBRL(val) {
    const num = Number(val) || 0;
    return 'R$ ' + num.toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  // Atualiza os cards e a matriz por banco com os dados recalculados pelo servidor
  function updateDashboardSummary(summary) {
    if (!summary) return;
    const totalEl = document.getElementById('stat-total-despesas');
    if (totalEl) totalEl.textContent = formatBRL(summary.total_despesas);

    const pendEl = document.getElementById('stat-pendente');
    if (pendEl) pendEl.textContent = formatBRL(summary.total_pendente);

    const pendSub = document.getElementById('stat-pendente-sub');
    if (pendSub) pendSub.textContent = (summary.qtd_pendente || 0) + ' lançamento(s) sem responsável';

    const compEl = document.getElementById('stat-compartilhado');
    if (compEl) compEl.textContent = formatBRL(summary.total_compartilhado);

    if (summary.individuals) {
      Object.keys(summary.individuals).forEach(function (rid) {
        const ind = summary.individuals[rid];
        const cardVal = document.getElementById('stat-resp-' + rid);
        const cardSub = document.getElementById('stat-resp-sub-' + rid);
        if (cardVal) cardVal.textContent = formatBRL(ind.total);
        if (cardSub) {
          cardSub.textContent = 'Direto: ' + formatBRL(ind.direto) + ' + Rateio: ' + formatBRL(ind.rateio);
        }
      });
    }

    if (summary.by_bank) {
      Object.keys(summary.by_bank).forEach(function (bid) {
        const bank = summary.by_bank[bid];
        const bTotal = document.getElementById('bank-total-' + bid);
        const bPend = document.getElementById('bank-pend-' + bid);
        if (bTotal) bTotal.textContent = formatBRL(bank.total);
        if (bPend) bPend.textContent = formatBRL(bank.pendente);
        if (bank.por_pessoa) {
          Object.keys(bank.por_pessoa).forEach(function (rid) {
            const cell = document.getElementById('bank-' + bid + '-resp-' + rid);
            if (cell) cell.textContent = formatBRL(bank.por_pessoa[rid]);
          });
        }
      });
    }
  }

  // 1-clique para atribuir responsável no painel
  document.addEventListener('click', function (ev) {
    const pill = ev.target.closest('.js-assign-pill');
    if (pill) {
      const itemId = pill.getAttribute('data-item-id');
      const respId = pill.getAttribute('data-resp-id');
      const respTipo = pill.getAttribute('data-resp-tipo') || '';
      const color = pill.getAttribute('data-color') || '#2563eb';
      const mes = pill.getAttribute('data-mes') || '';
      const bancoId = pill.getAttribute('data-banco-filter') || '';

      const isAlreadyActive = pill.classList.contains('active');
      const nextRespId = isAlreadyActive ? '' : respId;

      fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'assign_responsible',
          id: Number(itemId),
          responsavel_id: nextRespId === '' ? null : Number(nextRespId),
          mes: mes,
          banco_id: bancoId ? Number(bancoId) : null
        })
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data.ok) {
            alert(data.message || 'Erro ao atualizar responsável.');
            return;
          }
          const row = pill.closest('tr');
          if (row) {
            row.querySelectorAll('.js-assign-pill').forEach(function (btn) {
              btn.classList.remove('active');
              btn.style.backgroundColor = '';
              btn.style.borderColor = '';
            });
            if (nextRespId !== '') {
              pill.classList.add('active');
              pill.style.backgroundColor = color;
              pill.style.borderColor = color;
              row.classList.remove('is-pending');
              row.setAttribute('data-pending', '0');
              row.setAttribute('data-resp-id', String(nextRespId));
              row.setAttribute('data-resp-tipo', respTipo);
            } else {
              row.classList.add('is-pending');
              row.setAttribute('data-pending', '1');
              row.setAttribute('data-resp-id', '');
              row.setAttribute('data-resp-tipo', '');
            }
          }
          updateDashboardSummary(data.summary);
          applyTableFilters();
          showToast(nextRespId !== '' ? 'Responsável atualizado!' : 'Marcado como pendente.');
        })
        .catch(function () {
          alert('Falha de comunicação com api.php');
        });
      return;
    }

    // Criar regra rápida a partir de um lançamento
    const ruleBtn = ev.target.closest('.js-make-rule');
    if (ruleBtn) {
      const desc = ruleBtn.getAttribute('data-desc') || '';
      const row = ruleBtn.closest('tr');
      const activePill = row ? row.querySelector('.js-assign-pill.active') : null;
      if (!activePill) {
        alert('Selecione primeiro quem é o responsável nesta linha (Eu, Mãe ou Dividido), depois clique em "Regra".');
        return;
      }
      const respId = activePill.getAttribute('data-resp-id');
      const respName = activePill.textContent.trim();
      const padrao = prompt('Texto/palavra-chave para identificar "' + respName + '" nas próximas faturas:', desc);
      if (!padrao || !padrao.trim()) return;

      fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'add_rule',
          padrao: padrao.trim(),
          responsavel_id: Number(respId)
        })
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data.ok) {
            alert(data.message || 'Erro ao criar regra.');
            return;
          }
          showToast('Regra salva: "' + padrao.trim() + '" → ' + respName);
        })
        .catch(function () {
          alert('Falha ao salvar regra.');
        });
      return;
    }

    // Excluir lançamento individual
    const delBtn = ev.target.closest('.js-delete-item');
    if (delBtn) {
      if (!confirm('Remover este lançamento do banco de dados?')) return;
      const itemId = delBtn.getAttribute('data-item-id');
      const mes = delBtn.getAttribute('data-mes') || '';
      const bancoId = delBtn.getAttribute('data-banco-filter') || '';

      fetch('api.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          action: 'delete_item',
          id: Number(itemId),
          mes: mes,
          banco_id: bancoId ? Number(bancoId) : null
        })
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data.ok) {
            alert(data.message || 'Erro ao remover.');
            return;
          }
          const row = delBtn.closest('tr');
          if (row) row.remove();
          updateDashboardSummary(data.summary);
          applyTableFilters();
          showToast('Lançamento removido.');
        });
    }
  });

  function syncExportLink() {
    const exportBtn = document.getElementById('btn-export-excel');
    if (!exportBtn) return;
    const exportUrl = new URL(exportBtn.getAttribute('href'), window.location.href);
    const respSelect = document.getElementById('filter-responsavel');
    const sortSelect = document.getElementById('filter-sort');
    const searchInput = document.getElementById('filter-search');

    const respVal = respSelect ? respSelect.value : '';
    const sortVal = sortSelect ? sortSelect.value : '';
    const qVal = searchInput ? searchInput.value.trim() : '';

    if (respVal !== '') exportUrl.searchParams.set('resp', respVal);
    else exportUrl.searchParams.delete('resp');

    if (sortVal !== '') exportUrl.searchParams.set('sort', sortVal);
    else exportUrl.searchParams.delete('sort');

    if (qVal !== '') exportUrl.searchParams.set('q', qVal);
    else exportUrl.searchParams.delete('q');

    exportBtn.setAttribute('href', 'exportar.php?' + exportUrl.searchParams.toString());
  }

  // Busca instantânea + filtro por responsável + "Somente pendentes" na tabela do painel
  function applyTableFilters() {
    const searchInput = document.getElementById('filter-search');
    const pendingToggle = document.getElementById('filter-only-pending');
    const respSelect = document.getElementById('filter-responsavel');
    const table = document.getElementById('lancamentos-table');

    const query = searchInput ? searchInput.value.trim().toLowerCase() : '';
    const onlyPending = pendingToggle ? pendingToggle.checked : false;
    const respFilter = respSelect ? respSelect.value : '';

    const topFilterResp = document.getElementById('top-filter-resp');
    if (topFilterResp) topFilterResp.value = respFilter;

    document.querySelectorAll('.stat-card[data-quick-resp]').forEach(function (card) {
      const quickVal = card.getAttribute('data-quick-resp') || '';
      if (respFilter !== '' && quickVal === respFilter) {
        card.classList.add('is-filter-active');
      } else {
        card.classList.remove('is-filter-active');
      }
    });

    if (window.history && window.history.replaceState) {
      const url = new URL(window.location.href);
      if (respFilter !== '') {
        url.searchParams.set('resp', respFilter);
      } else {
        url.searchParams.delete('resp');
      }
      window.history.replaceState(null, '', url.toString());
    }

    if (!table) return;

    const rows = table.querySelectorAll('tbody tr[data-desc]');
    let totalRows = 0;
    let visibleRows = 0;
    let visibleSum = 0;

    rows.forEach(function (tr) {
      totalRows++;
      const desc = (tr.getAttribute('data-desc') || '').toLowerCase();
      const isPending = tr.getAttribute('data-pending') === '1';
      const rowRespId = tr.getAttribute('data-resp-id') || '';
      const rowRespTipo = tr.getAttribute('data-resp-tipo') || '';
      const rowTipo = tr.getAttribute('data-tipo') || 'compra';
      const rowValor = parseFloat(tr.getAttribute('data-valor')) || 0;

      const matchesText = query === '' || desc.indexOf(query) !== -1;
      const matchesPend = !onlyPending || isPending;
      let matchesResp = true;
      if (respFilter === 'pending') {
        matchesResp = isPending;
      } else if (respFilter === 'pagamento') {
        matchesResp = rowTipo === 'pagamento';
      } else if (respFilter === 'shared') {
        matchesResp = rowRespTipo === 'compartilhado';
      } else if (respFilter !== '') {
        matchesResp = rowRespId === respFilter;
      }

      const visible = matchesText && matchesPend && matchesResp;
      tr.style.display = visible ? '' : 'none';

      if (visible) {
        visibleRows++;
        if (respFilter === 'pagamento' || rowTipo !== 'pagamento') {
          visibleSum += rowValor;
        }
      } else {
        const cb = tr.querySelector('.js-row-check');
        if (cb) cb.checked = false;
      }
    });

    const totalCountEl = document.getElementById('lancamentos-total-count');
    if (totalCountEl) totalCountEl.textContent = String(totalRows);

    const filterMetaEl = document.getElementById('lancamentos-filter-meta');
    if (filterMetaEl) {
      if (query !== '' || onlyPending || respFilter !== '') {
        filterMetaEl.textContent = 'Mostrando ' + visibleRows + ' de ' + totalRows + ' · Subtotal: ' + formatBRL(visibleSum);
      } else {
        filterMetaEl.textContent = '';
      }
    }

    const emptyRow = document.getElementById('filter-empty-row');
    if (emptyRow) {
      emptyRow.style.display = (totalRows > 0 && visibleRows === 0) ? '' : 'none';
    }

    const selectAllEl = document.getElementById('js-select-all');
    if (selectAllEl) selectAllEl.checked = false;
    updateBulkBar();
    syncExportLink();
  }

  const searchInput = document.getElementById('filter-search');
  if (searchInput) searchInput.addEventListener('input', applyTableFilters);

  const respSelectEl = document.getElementById('filter-responsavel');
  if (respSelectEl) {
    respSelectEl.addEventListener('change', function () {
      const pendingEl = document.getElementById('filter-only-pending');
      if (pendingEl) {
        pendingEl.checked = (respSelectEl.value === 'pending');
      }
      applyTableFilters();
    });
  }

  const pendingToggle = document.getElementById('filter-only-pending');
  if (pendingToggle) {
    pendingToggle.addEventListener('change', function () {
      if (respSelectEl) {
        if (pendingToggle.checked) {
          respSelectEl.value = 'pending';
        } else if (respSelectEl.value === 'pending') {
          respSelectEl.value = '';
        }
      }
      applyTableFilters();
    });
  }

  document.addEventListener('click', function (ev) {
    const card = ev.target.closest('.stat-card[data-quick-resp]');
    if (!card || !respSelectEl) return;
    const targetResp = card.getAttribute('data-quick-resp') || '';
    respSelectEl.value = (respSelectEl.value === targetResp) ? '' : targetResp;
    if (pendingToggle) {
      pendingToggle.checked = (respSelectEl.value === 'pending');
    }
    applyTableFilters();
  });

  function applyTableSort() {
    const sortSelect = document.getElementById('filter-sort');
    const sortVal = sortSelect ? sortSelect.value : '';

    const topFilterSort = document.getElementById('top-filter-sort');
    if (topFilterSort) topFilterSort.value = sortVal;

    const sortTh = document.getElementById('sort-valor-th');
    const sortIndicator = document.getElementById('sort-valor-indicator');
    if (sortIndicator) {
      if (sortVal === 'valor_desc') {
        sortIndicator.textContent = '↓';
      } else if (sortVal === 'valor_asc') {
        sortIndicator.textContent = '↑';
      } else {
        sortIndicator.textContent = '↕';
      }
    }
    if (sortTh) {
      if (sortVal === 'valor_desc' || sortVal === 'valor_asc') {
        sortTh.classList.add('is-sorted');
      } else {
        sortTh.classList.remove('is-sorted');
      }
    }

    if (window.history && window.history.replaceState) {
      const url = new URL(window.location.href);
      if (sortVal !== '') {
        url.searchParams.set('sort', sortVal);
      } else {
        url.searchParams.delete('sort');
      }
      window.history.replaceState(null, '', url.toString());
    }

    const table = document.getElementById('lancamentos-table');
    if (!table) return;
    const tbody = table.querySelector('tbody');
    if (!tbody) return;

    const rows = Array.from(tbody.querySelectorAll('tr[data-desc]'));
    rows.sort(function (a, b) {
      const origA = parseInt(a.getAttribute('data-orig-index'), 10) || 0;
      const origB = parseInt(b.getAttribute('data-orig-index'), 10) || 0;

      if (sortVal === 'valor_desc' || sortVal === 'valor_asc') {
        const valA = parseFloat(a.getAttribute('data-valor')) || 0;
        const valB = parseFloat(b.getAttribute('data-valor')) || 0;
        if (valA !== valB) {
          return sortVal === 'valor_desc' ? (valB - valA) : (valA - valB);
        }
      }
      return origA - origB;
    });

    rows.forEach(function (tr) {
      tbody.appendChild(tr);
    });

    const emptyRow = document.getElementById('filter-empty-row');
    if (emptyRow) {
      tbody.appendChild(emptyRow);
    }
    syncExportLink();
  }

  const sortSelectEl = document.getElementById('filter-sort');
  if (sortSelectEl) {
    sortSelectEl.addEventListener('change', applyTableSort);
  }

  const sortValorTh = document.getElementById('sort-valor-th');
  if (sortValorTh) {
    sortValorTh.addEventListener('click', function () {
      if (!sortSelectEl) return;
      if (sortSelectEl.value === '') {
        sortSelectEl.value = 'valor_desc';
      } else if (sortSelectEl.value === 'valor_desc') {
        sortSelectEl.value = 'valor_asc';
      } else {
        sortSelectEl.value = '';
      }
      applyTableSort();
    });
  }

  if (document.getElementById('lancamentos-table')) {
    applyTableSort();
    applyTableFilters();
  }

  // Seleção em lote no painel
  function updateBulkBar() {
    const checkboxes = document.querySelectorAll('.js-row-check:checked');
    const bar = document.getElementById('bulk-bar');
    const countEl = document.getElementById('bulk-count');
    if (!bar) return;
    if (checkboxes.length > 0) {
      bar.classList.add('visible');
      if (countEl) countEl.textContent = checkboxes.length + ' selecionado(s)';
    } else {
      bar.classList.remove('visible');
    }
  }

  const selectAll = document.getElementById('js-select-all');
  if (selectAll) {
    selectAll.addEventListener('change', function () {
      document.querySelectorAll('.js-row-check').forEach(function (cb) {
        const tr = cb.closest('tr');
        if (tr && tr.style.display !== 'none') {
          cb.checked = selectAll.checked;
        }
      });
      updateBulkBar();
    });
  }

  document.addEventListener('change', function (ev) {
    if (ev.target.classList.contains('js-row-check')) {
      updateBulkBar();
    }
  });

  document.addEventListener('click', function (ev) {
    const bulkBtn = ev.target.closest('.js-bulk-assign');
    if (!bulkBtn) return;
    const respId = bulkBtn.getAttribute('data-resp-id');
    const mes = bulkBtn.getAttribute('data-mes') || '';
    const bancoId = bulkBtn.getAttribute('data-banco-filter') || '';
    const ids = [];
    document.querySelectorAll('.js-row-check:checked').forEach(function (cb) {
      ids.push(Number(cb.value));
    });
    if (ids.length === 0) return;

    fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action: 'bulk_assign',
        ids: ids,
        responsavel_id: respId === '' ? null : Number(respId),
        mes: mes,
        banco_id: bancoId ? Number(bancoId) : null
      })
    })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (!data.ok) {
          alert(data.message || 'Erro na atribuição em lote.');
          return;
        }
        window.location.reload();
      });
  });

  // Alternar formulário rápido de lançamento manual no painel
  const toggleManualBtn = document.getElementById('btn-toggle-manual');
  const cancelManualBtn = document.getElementById('btn-cancel-manual');
  const manualEntryCard = document.getElementById('manual-entry-card');
  if (toggleManualBtn && manualEntryCard) {
    toggleManualBtn.addEventListener('click', function () {
      const isHidden = manualEntryCard.style.display === 'none' || manualEntryCard.style.display === '';
      manualEntryCard.style.display = isHidden ? 'block' : 'none';
      if (isHidden) {
        const descInput = document.getElementById('manual_desc');
        if (descInput) descInput.focus();
      }
    });
  }
  if (cancelManualBtn && manualEntryCard) {
    cancelManualBtn.addEventListener('click', function () {
      manualEntryCard.style.display = 'none';
    });
  }

  // Tela de importação: recálculo em tempo real dos itens na prévia + adicionar linha
  const previewTable = document.getElementById('preview-table');
  if (previewTable) {
    function recalcPreview() {
      let sumCompras = 0;
      let countChecked = 0;
      previewTable.querySelectorAll('tbody tr').forEach(function (tr) {
        const chk = tr.querySelector('.js-item-include');
        const valInput = tr.querySelector('.js-item-valor');
        const tipoSelect = tr.querySelector('.js-item-tipo');
        if (chk && chk.checked && valInput) {
          countChecked++;
          const val = parseFloat(valInput.value) || 0;
          const tipo = tipoSelect ? tipoSelect.value : 'compra';
          if (tipo === 'estorno') {
            sumCompras -= Math.abs(val);
          } else if (tipo !== 'pagamento') {
            sumCompras += Math.abs(val);
          }
        }
      });
      const sumEl = document.getElementById('preview-sum');
      const countEl = document.getElementById('preview-count');
      if (sumEl) sumEl.textContent = formatBRL(sumCompras);
      if (countEl) countEl.textContent = countChecked;
    }

    previewTable.addEventListener('input', recalcPreview);
    previewTable.addEventListener('change', recalcPreview);

    const checkAllPreview = document.getElementById('preview-check-all');
    if (checkAllPreview) {
      checkAllPreview.addEventListener('change', function () {
        previewTable.querySelectorAll('.js-item-include').forEach(function (cb) {
          cb.checked = checkAllPreview.checked;
        });
        recalcPreview();
      });
    }

    const addRowBtn = document.getElementById('btn-add-preview-row');
    if (addRowBtn) {
      addRowBtn.addEventListener('click', function () {
        const tbody = previewTable.querySelector('tbody');
        const nextIdx = Number(previewTable.getAttribute('data-next-index') || tbody.children.length);
        previewTable.setAttribute('data-next-index', nextIdx + 1);
        const respOptions = document.getElementById('resp-options-template');
        const optionsHtml = respOptions ? respOptions.innerHTML : '<option value="">-- Pendente --</option>';

        const tr = document.createElement('tr');
        tr.innerHTML =
          '<td><input type="checkbox" class="js-item-include" name="items[' + nextIdx + '][incluir]" value="1" checked></td>' +
          '<td><input type="date" name="items[' + nextIdx + '][data_compra]" value=""></td>' +
          '<td><input type="text" name="items[' + nextIdx + '][descricao]" value="" placeholder="Descrição da compra" style="width:100%;min-width:220px;"></td>' +
          '<td style="white-space:nowrap;">' +
            '<input type="number" name="items[' + nextIdx + '][parcela_atual]" min="1" placeholder="P" style="width:58px;"> / ' +
            '<input type="number" name="items[' + nextIdx + '][total_parcelas]" min="1" placeholder="Tot" style="width:58px;">' +
          '</td>' +
          '<td><select name="items[' + nextIdx + '][tipo]" class="js-item-tipo">' +
            '<option value="compra" selected>Compra</option>' +
            '<option value="estorno">Estorno</option>' +
            '<option value="pagamento">Pagamento</option>' +
          '</select></td>' +
          '<td><input type="number" step="0.01" class="js-item-valor" name="items[' + nextIdx + '][valor]" value="0.00" style="width:110px;"></td>' +
          '<td><select name="items[' + nextIdx + '][responsavel_id]">' + optionsHtml + '</select></td>';
        tbody.appendChild(tr);
        recalcPreview();
      });
    }

    recalcPreview();
  }
})();
