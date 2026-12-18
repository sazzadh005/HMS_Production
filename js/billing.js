let page = 1, services = [], methods = [], rows = [];
// "250.50" -> 25050 (whole cents, no floating point); null when it is not a valid amount
function toCents(text) {
  const s = String(text === undefined || text === null ? '' : text).trim();
  if (!/^\d{1,8}(\.\d{1,2})?$/.test(s)) { return null; }
  const p = s.split('.');
  return parseInt(p[0], 10) * 100 + (p[1] ? parseInt((p[1] + '0').substring(0, 2), 10) : 0);
}
function centsText(c) { return Math.floor(c / 100) + '.' + String(c % 100).padStart(2, '0'); }

(async function () {
  if (!await boot(['billing.view'])) { return; }
  $('newBtn').hidden = !can('billing.create');
  if (canAny(['billing.create', 'billing.edit'])) { services = (await getJSON('api/billing.php?action=catalog')).services || []; }
  methods = (await getJSON('api/billing.php?action=methods')).methods || [];
  const picker = patientPicker('pSearch', 'pId', 'pResults', 'api/billing.php?action=patient_search&q=');
  $('pResults').addEventListener('click', function () { $('invFormErr').innerHTML = ''; });

  async function loadSummary() {
    const s = await getJSON('api/billing.php?action=summary'); if (!s.ok) { return; }
    $('sumCards').innerHTML = [['Collected today', money(s.collected_today)], ['Collected this month', money(s.collected_month)], ['Outstanding balance', money(s.outstanding)], ['Unpaid invoices', s.unpaid_count]].map(function (c) {
      return '<div class="card stat"><div class="ico">' + svg('card') + '</div><div><strong>' + esc(c[1]) + '</strong><span>' + c[0] + '</span></div></div>';
    }).join('');
  }
  async function load() {
    const f = { q: $('fQ').value, status: $('fStatus').value, from: $('fFrom').value, to: $('fTo').value };
    const d = await getJSON('api/billing.php?action=list&' + qs(Object.assign({ page: page }, f)));
    if (!d.ok) { $('listBody').innerHTML = '<tr><td colspan="8" class="empty">' + esc(answerText(d)) + '</td></tr>'; return; }
    page = d.page; rows = d.invoices; App.currency = d.currency;
    $('listBody').innerHTML = rows.length ? rows.map(function (r) {
      const open = r.status === 'Unpaid' || r.status === 'Partially Paid', untouched = r.status === 'Unpaid' && parseFloat(r.paid_amount) === 0;
      const acts = ['<button class="btn ghost sm" data-view="' + r.id + '">View</button>'];
      if (can('payments.create') && open) { acts.push('<button class="btn good sm" data-pay="' + r.id + '">Receive payment</button>'); }
      if (can('billing.edit') && untouched) { acts.push('<button class="btn ghost sm" data-edit="' + r.id + '">Edit</button>'); }
      if (can('billing.cancel') && untouched) { acts.push('<button class="btn danger sm" data-cancel="' + r.id + '">Cancel</button>'); }
      return '<tr><td class="nowrap"><b>' + esc(r.invoice_no) + '</b></td><td class="nowrap">' + formatDate(r.created_at) + '</td><td><b>' + esc(r.first_name + ' ' + r.last_name) + '</b><div class="small muted">P-' + r.patient_id + '</div></td><td class="right nowrap">' + money(r.total_amount) + '</td><td class="right nowrap">' + money(r.paid_amount) +
        '</td><td class="right nowrap"><b>' + money(r.balance) + '</b></td><td>' + badge(r.status) + '</td><td><div class="row-actions">' + acts.join('') + '</div></td></tr>';
    }).join('') : '<tr><td colspan="8" class="empty">No invoices found.</td></tr>';
    renderPager('pager', 'pagerText', d, 10, function (n) { page = n; load(); });
    if (can('billing.export')) { $('exportBox').innerHTML = exportButtons('api/billing.php?action=export', f); }
  }
  async function refresh() { await loadSummary(); await load(); }

  // ---------- invoice form ----------
  function addRow(item) {
    const tr = document.createElement('tr'); tr.className = 'item-row';
    tr.innerHTML = '<td><select class="svc"><option value="">Custom item</option>' + services.map(function (s) { return '<option value="' + s.id + '" data-price="' + esc(s.unit_price) + '" data-name="' + esc(s.name) + '">' + esc(s.name) + ' (' + money(s.unit_price) + ')</option>'; }).join('') + '</select></td>' +
      '<td><input class="desc" maxlength="200" placeholder="Description"></td><td><input class="qty" type="number" min="1" max="999" value="1"></td><td><input class="price" inputmode="decimal" placeholder="0.00"></td><td class="right line nowrap">0.00</td><td><button type="button" class="x rm" aria-label="Remove item">&times;</button></td>';
    $('itemsBody').appendChild(tr);
    if (item) { tr.querySelector('.svc').value = item.service_id || ''; tr.querySelector('.desc').value = item.description; tr.querySelector('.qty').value = item.quantity; tr.querySelector('.price').value = item.unit_price; tr.querySelector('.price').readOnly = !!item.service_id; }
    return tr;
  }
  function recalc() {
    let sub = 0;
    document.querySelectorAll('#itemsBody .item-row').forEach(function (tr) {
      const price = toCents(tr.querySelector('.price').value), qty = parseInt(tr.querySelector('.qty').value, 10);
      const line = price !== null && qty > 0 ? price * qty : 0; sub += line; tr.querySelector('.line').textContent = centsText(line);
    });
    let disc = $('invDiscount').value.trim() === '' ? 0 : toCents($('invDiscount').value); if (disc === null) { disc = 0; }
    $('tSub').textContent = money(sub / 100); $('tDisc').textContent = money(disc / 100); $('tTotal').textContent = money(Math.max(0, sub - disc) / 100);
  }
  $('itemsBody').addEventListener('input', recalc);
  $('itemsBody').addEventListener('change', function (e) {
    const sel = e.target.closest('.svc'); if (!sel) { return; }
    const tr = sel.closest('tr'), opt = sel.options[sel.selectedIndex], price = tr.querySelector('.price');
    if (sel.value) { price.value = opt.dataset.price; price.readOnly = true; tr.querySelector('.desc').placeholder = opt.dataset.name; } else { price.readOnly = false; tr.querySelector('.desc').placeholder = 'Description'; }
    recalc();
  });
  $('itemsBody').addEventListener('click', function (e) { if (e.target.closest('.rm') && document.querySelectorAll('#itemsBody .item-row').length > 1) { e.target.closest('tr').remove(); recalc(); } });
  $('addItem').addEventListener('click', function () { addRow(); });
  $('invDiscount').addEventListener('input', recalc);
  $('invDiscount').disabled = !can('billing.discount');

  async function openInvoice(id) {
    $('invForm').reset(); $('invFormErr').innerHTML = ''; $('itemsBody').innerHTML = ''; picker.clear(); $('invId').value = id || '';
    $('invDlgTitle').textContent = id ? 'Edit invoice' : 'New invoice'; $('invPatientField').hidden = !!id;
    $('invDue').value = '';
    if (id) {
      const d = await getJSON('api/billing.php?action=get&id=' + id); if (!d.ok) { handleFailure(d); return; }
      d.items.forEach(addRow); $('invDue').value = d.invoice.due_date || ''; $('invNotes').value = d.invoice.notes || '';
      $('invDiscount').value = parseFloat(d.invoice.discount_amount) > 0 ? d.invoice.discount_amount : '';
    } else { addRow(); }
    recalc(); openDialog('invDlg');
  }
  $('invForm').addEventListener('submit', async function (e) {
    e.preventDefault(); $('invFormErr').innerHTML = '';
    const id = $('invId').value;
    if (!id && !$('pId').value) { showErrors(['Choose a patient from the search results.'], 'invFormErr'); return; }
    const items = Array.prototype.map.call(document.querySelectorAll('#itemsBody .item-row'), function (tr) {
      const sel = tr.querySelector('.svc'); const name = sel.value ? sel.options[sel.selectedIndex].dataset.name : '';
      return { service_id: sel.value, description: tr.querySelector('.desc').value.trim() || name, quantity: tr.querySelector('.qty').value, unit_price: tr.querySelector('.price').value };
    });
    const a = await postForm('api/billing.php', { action: 'save', id: id, patient_id: $('pId').value, items: JSON.stringify(items), discount_amount: $('invDiscount').value, due_date: $('invDue').value, notes: $('invNotes').value });
    if (!a.ok) { showErrors(a.errors || [a.error], 'invFormErr'); return; }
    closeDialog('invDlg'); toast(a.message); refresh(); if (!id) { viewInvoice(a.id); }
  });
  $('newBtn').addEventListener('click', function () { openInvoice(null); });

  // ---------- invoice view, payments, receipts ----------
  let viewData = null;
  async function viewInvoice(id, focusPay) {
    const d = await getJSON('api/billing.php?action=get&id=' + id); if (!d.ok) { handleFailure(d); return; }
    viewData = d; const i = d.invoice; App.currency = d.currency;
    const open = (i.status === 'Unpaid' || i.status === 'Partially Paid') && parseFloat(i.balance) > 0;
    let html = '<div class="rx-print"><div class="rx-head"><h2>' + esc(d.hospital) + '</h2><div class="muted">Invoice ' + esc(i.invoice_no) + ' &middot; ' + formatDate(i.created_at) + ' &middot; due ' + formatDate(i.due_date) + '</div></div>' +
      '<p><b>Patient:</b> ' + esc(i.first_name + ' ' + i.last_name) + ' (P-' + i.patient_id + ') &middot; ' + esc(i.phone || '') + ' &nbsp; ' + badge(i.status) + '</p>' +
      (i.status === 'Cancelled' ? '<p class="small" style="color:var(--bad)">Cancelled: ' + esc(i.cancel_reason || '') + '</p>' : '') +
      '<div class="table-wrap"><table style="min-width:0;margin-top:8px"><thead><tr><th>Description</th><th class="right">Qty</th><th class="right">Unit price</th><th class="right">Total</th></tr></thead><tbody>' +
      d.items.map(function (x) { return '<tr><td>' + esc(x.description) + '</td><td class="right">' + x.quantity + '</td><td class="right nowrap">' + money(x.unit_price) + '</td><td class="right nowrap">' + money(x.line_total) + '</td></tr>'; }).join('') + '</tbody></table></div>' +
      '<ul class="list-plain" style="max-width:320px;margin-left:auto"><li><span>Subtotal</span><b>' + money(i.subtotal) + '</b></li>' + (parseFloat(i.discount_amount) > 0 ? '<li><span>Discount</span><b>- ' + money(i.discount_amount) + '</b></li>' : '') +
      '<li><span><b>Total</b></span><b>' + money(i.total_amount) + '</b></li><li><span>Paid</span><b>' + money(i.paid_amount) + '</b></li><li><span><b>Balance due</b></span><b>' + money(i.balance) + '</b></li></ul>' + (i.notes ? '<p class="small muted">Notes: ' + esc(i.notes) + '</p>' : '') + '</div>';
    html += '<h3 style="margin:12px 0 4px">Payments</h3><div class="table-wrap"><table style="min-width:0"><thead><tr><th>Receipt</th><th>Date</th><th>Method</th><th class="right">Amount</th><th>Received by</th><th>Status</th><th class="no-print"></th></tr></thead><tbody>' +
      (d.payments.length ? d.payments.map(function (p) {
        return '<tr><td class="nowrap">' + esc(p.receipt_no) + '</td><td class="nowrap">' + formatDateTime(p.received_at) + '</td><td>' + esc(p.method) + (p.reference ? '<div class="small muted">' + esc(p.reference) + '</div>' : '') + '</td><td class="right nowrap">' + money(p.amount) + '</td><td>' + esc(p.received_by) + '</td><td>' +
          (p.status === 'Voided' ? '<span class="badge b-bad">Voided</span><div class="small muted">' + esc(p.void_reason || '') + '</div>' : '<span class="badge b-ok">Received</span>') + '</td><td class="no-print"><div class="row-actions">' +
          (p.status === 'Completed' ? '<button class="btn ghost sm" data-receipt="' + p.id + '">Receipt</button>' : '') + (p.status === 'Completed' && can('payments.void') ? '<button class="btn danger sm" data-void="' + p.id + '">Void</button>' : '') + '</div></td></tr>';
      }).join('') : '<tr><td colspan="7" class="empty">No payments yet.</td></tr>') + '</tbody></table></div>';
    if (open && can('payments.create')) {
      const active = methods.filter(function (m) { return m.is_active == 1 && m.is_implemented == 1; });
      html += '<form id="payForm" class="card no-print" style="margin-top:12px;background:#F7FAFB"><div id="payErr"></div><h3 style="margin-bottom:6px">Receive payment</h3><div class="form-grid"><div class="field"><label class="req" for="payAmount">Amount received</label><input id="payAmount" inputmode="decimal" required value="' + esc(i.balance) + '"></div>' +
        '<div class="field"><label for="payMethod">Method</label><select id="payMethod">' + active.map(function (m) { return '<option value="' + m.id + '" data-ref="' + m.requires_reference + '">' + esc(m.name) + '</option>'; }).join('') + '</select></div>' +
        '<div class="field" id="payRefWrap" hidden><label class="req" for="payRef">Reference</label><input id="payRef" maxlength="80"></div><div class="field"><label for="payNote">Note</label><input id="payNote" maxlength="255"></div></div><button class="btn good" type="submit">Receive payment</button></form>';
    }
    $('viewTitle').textContent = 'Invoice ' + i.invoice_no; $('viewBody').innerHTML = html;
    if ($('payMethod')) { const f = function () { $('payRefWrap').hidden = $('payMethod').options[$('payMethod').selectedIndex].dataset.ref !== '1'; }; $('payMethod').addEventListener('change', f); f(); }
    openDialog('viewDlg'); if (focusPay && $('payAmount')) { $('payAmount').focus(); $('payAmount').select(); }
  }
  $('viewBody').addEventListener('submit', async function (e) {
    if (e.target.id !== 'payForm') { return; }
    e.preventDefault(); $('payErr').innerHTML = '';
    const a = await postForm('api/billing.php', { action: 'pay', invoice_id: viewData.invoice.id, amount: $('payAmount').value, method_id: $('payMethod').value, reference: $('payRef') ? $('payRef').value : '', note: $('payNote').value });
    if (!a.ok) { showErrors([answerText(a)], 'payErr'); return; }
    toast(a.message); await viewInvoice(viewData.invoice.id); refresh();
  });
  $('viewBody').addEventListener('click', async function (e) {
    const v = e.target.closest('[data-void]'), r = e.target.closest('[data-receipt]');
    if (v) {
      const c = await confirmDialog({ title: 'Void this payment?', message: 'The payment stays in the records as voided and the invoice balance goes back up.', reasonLabel: 'Reason', reasonRequired: true, confirmText: 'Void payment', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/billing.php', { action: 'void_payment', id: v.dataset.void, reason: c.reason });
      if (a.ok) { toast(a.message); await viewInvoice(viewData.invoice.id); refresh(); } else { handleFailure(a); }
    }
    if (r) {
      const p = viewData.payments.filter(function (x) { return x.id == r.dataset.receipt; })[0], i = viewData.invoice;
      $('rcptBody').innerHTML = '<div class="rx-print"><div class="rx-head"><h2>' + esc(viewData.hospital) + '</h2><div class="muted">Payment receipt ' + esc(p.receipt_no) + '</div></div><ul class="list-plain"><li><span>Date</span><b>' + formatDateTime(p.received_at) + '</b></li><li><span>Patient</span><b>' + esc(i.first_name + ' ' + i.last_name) + ' (P-' + i.patient_id + ')</b></li><li><span>Invoice</span><b>' + esc(i.invoice_no) + '</b></li>' +
        '<li><span>Payment method</span><b>' + esc(p.method) + '</b></li>' + (p.reference ? '<li><span>Reference</span><b>' + esc(p.reference) + '</b></li>' : '') + '<li><span><b>Amount received</b></span><b>' + money(p.amount) + '</b></li><li><span>Invoice balance after all payments</span><b>' + money(i.balance) + '</b></li><li><span>Received by</span><b>' + esc(p.received_by) + '</b></li></ul><p class="small muted" style="margin-top:8px">Thank you.</p></div>';
      openDialog('rcptDlg');
    }
  });
  $('printInv').addEventListener('click', function () { document.body.classList.add('printing'); window.print(); document.body.classList.remove('printing'); });
  $('printRcpt').addEventListener('click', function () { $('viewDlg').classList.add('no-print'); document.body.classList.add('printing'); window.print(); document.body.classList.remove('printing'); $('viewDlg').classList.remove('no-print'); });

  $('listBody').addEventListener('click', async function (e) {
    const b = e.target.closest('button'); if (!b) { return; }
    if (b.dataset.view) { viewInvoice(b.dataset.view); }
    if (b.dataset.pay) { viewInvoice(b.dataset.pay, true); }
    if (b.dataset.edit) { openInvoice(b.dataset.edit); }
    if (b.dataset.cancel) {
      const c = await confirmDialog({ title: 'Cancel this invoice?', message: 'A cancelled invoice cannot be paid or edited.', reasonLabel: 'Reason', reasonRequired: true, confirmText: 'Cancel invoice', danger: true }); if (!c.ok) { return; }
      const a = await postForm('api/billing.php', { action: 'cancel', id: b.dataset.cancel, reason: c.reason });
      if (a.ok) { toast(a.message); refresh(); } else { handleFailure(a); }
    }
  });
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); page = 1; load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); page = 1; load(); });
  refresh();
})();
