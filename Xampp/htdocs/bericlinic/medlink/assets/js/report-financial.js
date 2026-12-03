// report-financial.js — Financial Report: By Department / By Insurance (uses reports/general stats)
const finAPI = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=reports/general';
const finRows = {dept: [], ins: []};
const finSortState = {};
let finInv = [], finCur = null;
const fFmt = n => Number(n || 0).toLocaleString('en-US', {maximumFractionDigits: 0});
const fEsc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

function finTiles(id, rows, uniquePatients) {
  const sum = k => rows.reduce((a, r) => a + (+r[k] || 0), 0);
  document.getElementById(id).innerHTML =
    `<div>Patient count:<b>${fFmt(uniquePatients)}</b></div><div>Patient contribution:<b>${fFmt(sum('pat'))}</b></div>` +
    `<div>Insurance contribution:<b>${fFmt(sum('ins'))}</b></div><div>Total revenue:<b>${fFmt(sum('total'))}</b></div>`;
}

function finDraw(kind) {
  const tbl = document.getElementById(kind === 'dept' ? 'fin-dept-tbl' : 'fin-ins-tbl');
  tbl.tBodies[0].innerHTML = finRows[kind].map((r, i) =>
    `<tr><td><button type="button" title="Details" onclick="finDetail('${kind}',${i})" style="width:20px;height:20px;border-radius:50%;border:1px solid var(--gray-300);background:white;color:var(--primary-color);font-weight:700;font-size:11px;cursor:pointer;margin-right:6px;">?</button>${fEsc(r.name)}</td><td>${fFmt(r.patients)}</td><td>${fFmt(r.pat)}</td><td>${fFmt(r.ins)}</td><td>${fFmt(r.total)}</td></tr>`).join('')
    || '<tr><td colspan="5" style="text-align:center;color:var(--gray-400);">No data</td></tr>';
}

function finSort(kind, col) {
  const key = ['name', 'patients', 'pat', 'ins', 'total'][col];
  const asc = finSortState[kind + col] = !finSortState[kind + col];
  finRows[kind].sort((a, b) => (col ? a[key] - b[key] : String(a[key]).localeCompare(b[key])) * (asc ? 1 : -1));
  finDraw(kind);
}

function finFilter(tblId, q) {
  q = q.toLowerCase();
  document.querySelectorAll('#' + tblId + ' tbody tr').forEach(tr => tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none');
}

async function finLoad() {
  const p = new URLSearchParams({date_from: document.getElementById('fin-from').value, date_to: document.getElementById('fin-to').value, page: 1, limit: 1});
  try {
    const j = await (await fetch(finAPI + '&' + p)).json();
    if (!j.success) throw new Error(j.message);
    const s = j.data.stats;
    finInv = s.fin_rows || [];
    finRows.dept = (s.by_department || []).sort((a, b) => b.total - a.total);
    finRows.ins = (s.by_payer || []).sort((a, b) => b.total - a.total);
    finTiles('fin-dept-tiles', finRows.dept, s.unique_patients);
    finTiles('fin-ins-tiles', finRows.ins, s.unique_patients);
    finDraw('dept'); finDraw('ins');
  } catch (e) {
    document.querySelectorAll('.fin-card tbody').forEach(t => t.innerHTML = '<tr><td colspan="5" style="color:var(--danger-color);text-align:center;">' + fEsc(e.message) + '</td></tr>');
  }
}
finLoad();

// "?" modal: the invoices behind one Department / Insurance row
function finDetail(kind, i) {
  const row = finRows[kind][i];
  const list = finInv.filter(x => x[kind === 'dept' ? 'dept' : 'payer'] === row.name);
  const sum = k => list.reduce((a, x) => a + (+x[k] || 0), 0);
  const from = document.getElementById('fin-from').value, to = document.getElementById('fin-to').value;
  finCur = (kind === 'dept' ? 'Department: ' : 'Insurance: ') + row.name;
  document.getElementById('fin-modal-title').textContent = finCur;
  document.getElementById('fin-modal-sub').textContent = `${from} to ${to} · ${list.length} invoices · ${row.patients} patients`;
  const th = ['#', 'Invoice', 'Date', 'Visit No.', 'Patient No.', 'Patient', 'Department', 'Insurance', 'Package', 'Cover %', 'Copay %', 'Total', 'Patient pays', 'Insurance pays', 'Paid', 'Balance', 'Status'];
  const num = ['Total', 'Patient pays', 'Insurance pays', 'Paid', 'Balance'];
  document.getElementById('fin-detail-area').innerHTML =
    `<table id="fin-detail-table" style="width:100%;border-collapse:collapse;font-size:12px;"><thead><tr>` +
    th.map(h => `<th style="padding:7px 8px;border:1px solid var(--gray-200);background:var(--gray-50);text-align:${num.includes(h) ? 'right' : 'left'};white-space:nowrap;">${h}</th>`).join('') + `</tr></thead><tbody>` +
    list.map((x, n) => '<tr>' + [n + 1, x.invoice_no, x.date, x.visit_no, x.patient_no, x.patient, x.dept, x.payer, x.package, 100 - x.copay + '%', x.copay + '%',
      fFmt(x.total), fFmt(x.pat), fFmt(x.ins), fFmt(x.paid), fFmt(x.balance), x.status]
      .map((v, c) => `<td style="padding:6px 8px;border:1px solid var(--gray-100);text-align:${c >= 11 && c <= 15 ? 'right' : 'left'};">${fEsc(v)}</td>`).join('') + '</tr>').join('') +
    `</tbody><tfoot><tr style="font-weight:700;background:var(--gray-50);"><td colspan="11" style="padding:7px 8px;border:1px solid var(--gray-200);">TOTAL</td>` +
    [sum('total'), sum('pat'), sum('ins'), sum('paid'), sum('balance')].map(v => `<td style="padding:7px 8px;border:1px solid var(--gray-200);text-align:right;">${fFmt(v)}</td>`).join('') +
    `<td style="border:1px solid var(--gray-200);"></td></tr></tfoot></table>`;
  document.getElementById('fin-modal').style.display = 'flex';
}
const finCloseModal = () => document.getElementById('fin-modal').style.display = 'none';
const finXlsx = () => rptExportXlsx('fin-detail-table', 'Financial - ' + finCur);
const finPdf = () => rptExportPdf('fin-detail-area', 'Financial Report - ' + finCur, 'Financial - ' + finCur);
