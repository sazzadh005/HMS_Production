function iconFor(label) {
  const l = label.toLowerCase();
  if (l.indexOf('lab') !== -1 || l.indexOf('urgent') !== -1) { return 'flask'; }
  if (l.indexOf('appointment') !== -1) { return 'cal'; }
  if (l.indexOf('prescription') !== -1) { return 'rx'; }
  if (l.indexOf('collected') !== -1 || l.indexOf('outstanding') !== -1) { return 'card'; }
  if (l.indexOf('password') !== -1) { return 'lock'; }
  if (l.indexOf('access') !== -1 || l.indexOf('pending') !== -1) { return 'inbox'; }
  if (l.indexOf('department') !== -1) { return 'build'; }
  if (l.indexOf('user') !== -1) { return 'shield'; }
  return 'users';
}
(async function () {
  if (!await boot(['dashboard.view'])) { return; }
  const quick = [];
  if (can('patients.create')) { quick.push('<a class="btn" href="patients.html#new">+ New patient</a>'); }
  if (can('appointments.create')) { quick.push('<a class="btn ghost" href="appointments.html#new">+ New appointment</a>'); }
  $('headActions').innerHTML = quick.join('');
  $('pageSub').textContent = 'Welcome, ' + nameParts(App.me.name).first + '. You are in the ' + App.me.portal_name + '.';
  const d = await getJSON('api/dashboard.php');
  if (!d.ok) { showMessage(answerText(d), 'err'); return; }
  $('stats').innerHTML = d.stats.map(function (s) {
    const label = s.link ? '<a href="' + esc(s.link) + '">' + esc(s.label) + '</a>' : esc(s.label);
    return '<div class="card stat"><div class="ico">' + svg(iconFor(s.label)) + '</div><div><strong>' + esc(s.display || s.value) + '</strong><span>' + label + '</span>' + (s.note ? '<small>' + esc(s.note) + '</small>' : '') + '</div></div>';
  }).join('');
  if (!d.stats.length) { $('welcomeCard').hidden = false; $('stats').hidden = true; }
  if (d.upcoming) {
    $('upcomingCard').hidden = false;
    $('upcomingBody').innerHTML = d.upcoming.length ? d.upcoming.map(function (a, i) {
      return '<tr><td><div class="person">' + avatar(a.first_name + ' ' + a.last_name, i) + '<div><b>' + (can('patients.view') ? '<a href="patient-view.html?id=' + a.patient_id + '">' : '') + esc(a.first_name + ' ' + a.last_name) + (can('patients.view') ? '</a>' : '') + '</b><span class="sub">P-' + a.patient_id + '</span></div></div></td><td>' + esc(a.doctor) +
        '</td><td class="nowrap">' + formatDate(a.appointment_date) + '<br><span class="small muted">' + formatTime(a.appointment_time) + '</span></td><td>' + badge(a.status) + '</td></tr>';
    }).join('') : '<tr><td colspan="4" class="empty">No upcoming appointments.</td></tr>';
  }
  if (d.status_counts) {
    $('statusCard').hidden = false;
    $('statusList').innerHTML = Object.keys(d.status_counts).map(function (s) {
      return '<li><span>' + badge(s) + '</span><b><a href="patients.html?status=' + encodeURIComponent(s) + '">' + d.status_counts[s] + '</a></b></li>';
    }).join('');
  }
  if (d.recent_activity) {
    $('activityCard').hidden = false;
    $('activityList').innerHTML = d.recent_activity.map(function (a) {
      return '<li><span><b>' + esc(a.action.replace(/_/g, ' ')) + '</b><br><span class="small muted">' + esc(a.full_name || 'system') + ' &middot; ' + formatDateTime(a.created_at) + '</span></span></li>';
    }).join('');
  }
})();
