(async function () {
  if (!await boot(['reports.view'])) { return; }
  const titles = { patients_by_department: 'Patients by department', patients_by_status: 'Patients by status', appointments_by_status: 'Appointments by status', collections_by_method: 'Collections by payment method' };
  async function load() {
    const f = { from: $('fFrom').value, to: $('fTo').value };
    const d = await getJSON('api/reports.php?' + qs(f));
    if (!d.ok) { handleFailure(d); return; }
    $('reportHead').hidden = false;
    $('reportHead').innerHTML = '<div class="rx-head"><h2>' + esc(d.hospital) + ' - Summary report</h2><div class="muted small">Generated ' + esc(d.generated) + ' by ' + esc(d.generated_by) + (d.from || d.to ? ' &middot; Period: ' + esc(d.from || 'start') + ' to ' + esc(d.to || 'today') : '') + '</div></div>';
    $('reportGrid').innerHTML = Object.keys(d.reports).map(function (k) {
      const rows = d.reports[k]; const isMoney = k === 'collections_by_method'; const fmt = function (v) { return isMoney ? money(v) : v; };
      const sum = rows.reduce(function (a, r) { return a + parseFloat(r.total); }, 0);
      return '<div class="card flush"><div class="card-head"><h2>' + titles[k] + '</h2><span class="muted small no-print">Total ' + fmt(isMoney ? sum.toFixed(2) : sum) + '</span></div><div class="table-wrap"><table style="min-width:0"><thead><tr><th>Group</th><th class="right">Total</th></tr></thead><tbody>' +
        (rows.length ? rows.map(function (r) { return '<tr><td>' + esc(r.label) + '</td><td class="right"><b>' + fmt(r.total) + '</b></td></tr>'; }).join('') : '<tr><td colspan="2" class="empty">No data</td></tr>') + '</tbody></table></div>' +
        (can('reports.export') && rows.length ? '<div class="pager no-print">' + exportButtons('api/reports.php?action=export&table=' + k, f) + '</div>' : '') + '</div>';
    }).join('');
  }
  $('filterForm').addEventListener('submit', function (e) { e.preventDefault(); load(); });
  $('resetBtn').addEventListener('click', function () { $('filterForm').reset(); load(); });
  $('printBtn').addEventListener('click', function () { window.print(); });
  load();
})();
