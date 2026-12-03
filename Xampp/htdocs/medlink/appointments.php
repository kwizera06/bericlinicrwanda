<?php
// public/appointments.php
require_once __DIR__ . '/includes/header.php';

// Get sub-module parameter
$subModule = isset($_GET['sub']) ? $_GET['sub'] : 'scheduling';

// Page title mapping
$subModuleTitles = [
    'online-booking' => 'Online Booking',
    'scheduling' => 'Appointment Scheduling',
    'queue' => 'Queue Management',
    'reminder' => 'Appointment Reminders',
    'telemedicine' => 'Telemedicine'
];

$currentTitle = isset($subModuleTitles[$subModule]) ? $subModuleTitles[$subModule] : 'Appointments';
?>

<!-- Page Header -->
<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 16px;">
    <div>
        <h2 style="font-size: 24px; font-weight: 600; color: var(--gray-900);"><?php echo $currentTitle; ?></h2>
        <p style="color: var(--gray-500); font-size: 14px; margin-top: 4px;">
            <?php 
            $descriptions = [
                'online-booking' => 'Manage online appointment bookings from website and mobile app',
                'scheduling' => 'Schedule and manage doctor appointments',
                'queue' => 'Real-time queue management and patient flow',
                'reminder' => 'Send appointment reminders via SMS, WhatsApp, Email',
                'telemedicine' => 'Virtual consultations and online appointments'
            ];
            echo isset($descriptions[$subModule]) ? $descriptions[$subModule] : 'Manage appointments';
            ?>
        </p>
    </div>
    <div style="display: flex; gap: 12px; flex-wrap: wrap;">
        <button onclick="window.location.href='appointments.php?module=appointment&sub=scheduling'" style="padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-plus"></i> New Appointment
        </button>
        <button onclick="window.location.href='appointments.php?module=appointment&sub=queue'" style="padding: 10px 20px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer; display: flex; align-items: center; gap: 8px;">
            <i class="fas fa-list-ol"></i> View Queue
        </button>
    </div>
</div>

<!-- Sub-Module Content -->
<?php if ($subModule == 'online-booking'): ?>

<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 20px;">
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-total" style="font-size: 22px; font-weight: 700; color: var(--primary-color);">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Total Online</div>
        </div>
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-today" style="font-size: 22px; font-weight: 700; color: var(--success-color);">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Today</div>
        </div>
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-pending" style="font-size: 22px; font-weight: 700; color: var(--warning-color);">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Needs Confirmation</div>
        </div>
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-confirmed" style="font-size: 22px; font-weight: 700; color: #0ea5e9;">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Confirmed</div>
        </div>
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-completed" style="font-size: 22px; font-weight: 700; color: #10b981;">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Completed</div>
        </div>
        <div style="padding: 14px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div id="ob-noshow" style="font-size: 22px; font-weight: 700; color: #ef4444;">0</div>
            <div style="font-size: 12px; color: var(--gray-500);">Cancelled / No-Show</div>
        </div>
    </div>

    <div style="display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; padding: 14px; background: var(--gray-50); border-radius: 8px;">
        <input id="ob-search" type="text" placeholder="Search booking ref, patient, phone..." style="flex: 1; min-width: 200px; padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
        <select id="ob-status" style="padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
            <option value="">All Statuses</option>
            <option value="requested">Requested</option>
            <option value="pending_confirmation">Pending Confirmation</option>
            <option value="confirmed">Confirmed</option>
            <option value="rescheduled">Rescheduled</option>
            <option value="checked_in">Checked In</option>
            <option value="completed">Completed</option>
            <option value="cancelled">Cancelled</option>
            <option value="no_show">No-Show</option>
        </select>
        <select id="ob-mode" style="padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
            <option value="">All Modes</option>
            <option value="in_person">In-Person</option>
            <option value="virtual">Virtual</option>
        </select>
        <input id="ob-date" type="date" style="padding: 9px 12px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
        <button onclick="obLoad()" style="padding: 9px 18px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-search"></i> Filter
        </button>
    </div>

    <div style="overflow-x: auto;">
        <table style="width:100%; border-collapse:collapse; font-size:13.5px;">
            <thead>
                <tr style="background:var(--gray-50); text-align:left; border-bottom:1px solid var(--gray-200);">
                    <th style="padding:10px;">Ref / Mode</th>
                    <th style="padding:10px;">Patient</th>
                    <th style="padding:10px;">Doctor / Dept</th>
                    <th style="padding:10px;">Date &amp; Time</th>
                    <th style="padding:10px;">Insurance / Fee</th>
                    <th style="padding:10px;">Status</th>
                    <th style="padding:10px;">Actions</th>
                </tr>
            </thead>
            <tbody id="ob-tbody"><tr><td colspan="7" style="padding:24px;text-align:center;color:var(--gray-500);">Loading online bookings...</td></tr></tbody>
        </table>
    </div>
</div>
<script>
const obApi = 'api.php?endpoint=appointments/portal-staff';
function obEsc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}
async function obLoad(){
    const q = new URLSearchParams({
        action:'online_bookings',
        search:document.getElementById('ob-search').value,
        status:document.getElementById('ob-status').value,
        mode:document.getElementById('ob-mode').value,
        date:document.getElementById('ob-date').value
    });
    const r = await fetch(obApi + '&' + q.toString());
    const j = await r.json();
    if(!j.success) return;
    const s = j.data.stats || {};
    document.getElementById('ob-total').textContent = s.total || 0;
    document.getElementById('ob-today').textContent = s.today || 0;
    document.getElementById('ob-pending').textContent = s.pending || 0;
    document.getElementById('ob-confirmed').textContent = s.confirmed || 0;
    document.getElementById('ob-completed').textContent = s.completed || 0;
    document.getElementById('ob-noshow').textContent = (Number(s.cancelled||0) + Number(s.no_show||0));
    const rows = j.data.rows || [];
    const tb = document.getElementById('ob-tbody');
    if(!rows.length){ tb.innerHTML='<tr><td colspan="7" style="padding:24px;text-align:center;color:var(--gray-500);">No online bookings match your filter.</td></tr>'; return; }
    tb.innerHTML = rows.map(a => {
        const badge = a.mode === 'virtual' ? '<span style="background:#ede9fe;color:#5b21b6;padding:2px 7px;border-radius:10px;font-size:11px;font-weight:600;">Virtual</span>' : '<span style="background:#e0f2fe;color:#0369a1;padding:2px 7px;border-radius:10px;font-size:11px;font-weight:600;">In-Person</span>';
        let btns = '';
        if(['requested','pending_confirmation','rescheduled'].includes(a.workflow_status)){
            btns += `<button onclick="obSet(${a.id},'confirmed')" style="padding:4px 8px;background:#10b981;color:#fff;border:0;border-radius:5px;cursor:pointer;font-size:12px;">Confirm</button> `;
        }
        if(['confirmed','requested','rescheduled'].includes(a.workflow_status)){
            btns += `<button onclick="obSet(${a.id},'checked_in')" style="padding:4px 8px;background:#2563eb;color:#fff;border:0;border-radius:5px;cursor:pointer;font-size:12px;">Check In</button> `;
        }
        if(a.workflow_status === 'checked_in'){
            btns += `<button onclick="obSet(${a.id},'completed')" style="padding:4px 8px;background:#059669;color:#fff;border:0;border-radius:5px;cursor:pointer;font-size:12px;">Complete</button> `;
        }
        if(a.status === 'scheduled'){
            btns += `<button onclick="obSet(${a.id},'no_show')" style="padding:4px 8px;background:#f59e0b;color:#fff;border:0;border-radius:5px;cursor:pointer;font-size:12px;">No-Show</button> `;
            btns += `<button onclick="obCancel(${a.id})" style="padding:4px 8px;background:#ef4444;color:#fff;border:0;border-radius:5px;cursor:pointer;font-size:12px;">Cancel</button>`;
        }
        return `<tr style="border-bottom:1px solid var(--gray-100);">
            <td style="padding:10px;"><strong>${obEsc(a.booking_ref||'#'+a.id)}</strong><br>${badge}</td>
            <td style="padding:10px;"><strong>${obEsc(a.patient_name)}</strong><br><small style="color:var(--gray-500);">${obEsc(a.patient_no)} · ${obEsc(a.phone)}</small></td>
            <td style="padding:10px;">Dr. ${obEsc(a.doctor_name)}<br><small style="color:var(--gray-500);">${obEsc(a.department_name||'')}</small></td>
            <td style="padding:10px;">${obEsc(a.appointment_date)}<br><strong>${obEsc((a.appointment_time||'').slice(0,5))}</strong></td>
            <td style="padding:10px;">${obEsc(a.insurance_name||'Self-Pay')}<br><small>${Number(a.consultation_fee||0).toLocaleString()} RWF (${obEsc(a.payment_status)})</small></td>
            <td style="padding:10px;"><span style="padding:3px 9px;border-radius:12px;background:#f3f4f6;font-size:12px;font-weight:600;text-transform:capitalize;">${obEsc((a.workflow_status||'').replace(/_/g,' '))}</span></td>
            <td style="padding:10px;white-space:nowrap;">${btns}</td>
        </tr>`;
    }).join('');
}
async function obSet(id, wf){
    const r = await fetch(obApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'set_status',appointment_id:id,workflow_status:wf})});
    const j = await r.json(); alert(j.message); if(j.success) obLoad();
}
async function obCancel(id){
    const notes = prompt('Reason for cancellation:'); if(notes === null) return;
    const r = await fetch(obApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'set_status',appointment_id:id,workflow_status:'cancelled',notes})});
    const j = await r.json(); alert(j.message); if(j.success) obLoad();
}
obLoad();
</script>

<?php elseif ($subModule == 'scheduling'): ?>

<!-- ============================================
APPOINTMENT SCHEDULING - EMPTY DATA
============================================ -->
<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 24px;">
    <!-- Left Column - Schedule Form -->
    <div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
        <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900); margin-bottom: 20px;">
            <i class="fas fa-calendar-plus" style="color: var(--primary-color);"></i> Schedule Appointment
        </h3>
        <form id="ap-form">
            <div style="display: grid; gap: 16px;">
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Patient <span style="color: var(--danger-color);">*</span>
                    </label>
                    <input id="ap-psearch" type="text" placeholder="Type name, patient no or phone to search..." autocomplete="off" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; margin-bottom: 6px;">
                    <select id="ap-patient" required style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                        <option value="">Search, then select patient</option>
                    </select>
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Doctor <span style="color: var(--danger-color);">*</span>
                    </label>
                    <select id="ap-doctor" required style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                        <option value="">Select Doctor</option>
                    </select>
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">Department</label>
                    <select id="ap-dept" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; background: white;">
                        <option value="">Select Department</option>
                    </select>
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Date <span style="color: var(--danger-color);">*</span>
                    </label>
                    <input id="ap-date" type="date" required min="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d'); ?>" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Time <span style="color: var(--danger-color);">*</span>
                    </label>
                    <input id="ap-time" type="time" step="300" required value="09:00" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Reason <span style="color: var(--danger-color);">*</span>
                    </label>
                    <input id="ap-reason" type="text" required placeholder="e.g. Review of lab results" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px;">
                </div>
                <div>
                    <label style="display: block; font-size: 13px; font-weight: 500; color: var(--gray-700); margin-bottom: 4px;">
                        Notes
                    </label>
                    <textarea id="ap-notes" rows="2" placeholder="Enter any special notes or requirements" style="width: 100%; padding: 10px 14px; border: 1px solid var(--gray-200); border-radius: 8px; font-size: 14px; resize: vertical;"></textarea>
                </div>
                <div id="ap-msg" style="display:none; font-size: 13px; padding: 8px 12px; border-radius: 8px;"></div>
                <div style="display: flex; gap: 12px; margin-top: 8px;">
                    <button type="submit" style="flex: 1; padding: 12px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 600; cursor: pointer;">
                        <i class="fas fa-check"></i> Schedule Appointment
                    </button>
                    <button type="reset" style="padding: 12px 24px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                        <i class="fas fa-undo"></i> Reset
                    </button>
                </div>
            </div>
        </form>
        <script>
        (function(){
          const base = (window.appBasePath ?? (location.pathname.substring(0, location.pathname.lastIndexOf('/')) || '')),
                api = ep => location.origin + base + '/api.php?endpoint=' + ep,
                $ = id => document.getElementById(id),
                opt = (v, t) => { const o = document.createElement('option'); o.value = v; o.textContent = t; return o; };
          const fill = (sel, rows, label) => rows.forEach(r => sel.appendChild(opt(r.id, label(r))));
          fetch(api('appointments&action=doctors')).then(r => r.json()).then(j => fill($('ap-doctor'), j.data || [], d => d.name));
          fetch(api('hr/departments')).then(r => r.json()).then(j => fill($('ap-dept'), j.data || [], d => d.name));
          let t;
          $('ap-psearch').addEventListener('input', e => {
            clearTimeout(t);
            t = setTimeout(async () => {
              const q = e.target.value.trim(), sel = $('ap-patient');
              sel.innerHTML = '';
              if (q.length < 2) { sel.appendChild(opt('', 'Search, then select patient')); return; }
              const j = await (await fetch(api('patients/patients&limit=20&search=' + encodeURIComponent(q)))).json();
              const rows = (j.data && j.data.patients) || [];
              sel.appendChild(opt('', rows.length ? 'Select patient (' + rows.length + ' found)' : 'No patient found'));
              fill(sel, rows, p => p.first_name + ' ' + p.last_name + ' · ' + p.patient_no + (p.phone ? ' · ' + p.phone : ''));
              if (rows.length === 1) sel.value = rows[0].id;
            }, 300);
          });
          $('ap-form').addEventListener('submit', async e => {
            e.preventDefault();
            const m = $('ap-msg'), show = (ok, txt) => { m.style.display = 'block'; m.style.background = ok ? '#d1fae5' : '#fee2e2'; m.style.color = ok ? '#047857' : '#b91c1c'; m.textContent = txt; };
            try {
              const j = await (await fetch(api('appointments'), { method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify({
                patient_id: $('ap-patient').value, doctor_id: $('ap-doctor').value, department_id: $('ap-dept').value,
                appointment_date: $('ap-date').value, appointment_time: $('ap-time').value,
                reason: $('ap-reason').value.trim(), instructions: $('ap-notes').value.trim() }) })).json();
              show(j.success, j.message);
              if (j.success) e.target.reset();
            } catch (x) { show(false, '
    </div>

    <!-- Right Column - Empty Schedule -->
    <div>
        <!-- Today's Schedule - Empty -->
        <div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow); margin-bottom: 24px;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
                <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900);">
                    <i class="fas fa-calendar-day" style="color: var(--success-color);"></i> Today's Schedule
                </h3>
                <span style="font-size: 14px; color: var(--gray-500);"><?php echo date('l, F j, Y'); ?></span>
            </div>
            <div style="text-align: center; padding: 40px 20px;">
                <div style="font-size: 48px; color: var(--gray-300); margin-bottom: 12px;">
                    <i class="fas fa-calendar"></i>
                </div>
                <p style="color: var(--gray-500);">No appointments scheduled for today</p>
                <p style="font-size: 12px; color: var(--gray-400);">Schedule an appointment to get started</p>
            </div>
        </div>

        <!-- Double Booking Prevention - Empty -->
        <div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
            <h3 style="font-size: 16px; font-weight: 600; color: var(--gray-900); margin-bottom: 16px;">
                <i class="fas fa-ban" style="color: var(--danger-color);"></i> Double Booking Prevention
            </h3>
            <div style="text-align: center; padding: 20px;">
                <p style="color: var(--gray-500); font-size: 13px;">No bookings scheduled. All time slots are available.</p>
            </div>
        </div>
    </div>
</div>

<?php elseif ($subModule == 'queue'): ?>

<!-- ============================================
QUEUE MANAGEMENT - EMPTY DATA
============================================ -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px;">
        <div>
            <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900);">Queue Management</h3>
            <p style="color: var(--gray-500); font-size: 14px;">Real-time patient queue and flow management</p>
        </div>
        <div style="display: flex; gap: 12px;">
            <button style="padding: 10px 20px; background: var(--success-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-user-plus"></i> Call Next
            </button>
            <button style="padding: 10px 20px; background: white; color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-sync"></i> Refresh
            </button>
        </div>
    </div>

    <!-- Queue Stats - Empty -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 28px; font-weight: 700; color: var(--primary-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Waiting</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 28px; font-weight: 700; color: var(--success-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">In Progress</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 28px; font-weight: 700; color: var(--warning-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Missed</div>
        </div>
        <div style="padding: 16px; background: var(--gray-50); border-radius: 8px; text-align: center;">
            <div style="font-size: 28px; font-weight: 700; color: var(--success-color);">0</div>
            <div style="font-size: 13px; color: var(--gray-500);">Completed Today</div>
        </div>
    </div>

    <!-- Empty Queue -->
    <div style="text-align: center; padding: 60px 20px;">
        <div style="font-size: 64px; color: var(--gray-300); margin-bottom: 16px;">
            <i class="fas fa-list-ol"></i>
        </div>
        <h3 style="font-size: 20px; font-weight: 600; color: var(--gray-600); margin-bottom: 8px;">Queue is Empty</h3>
        <p style="color: var(--gray-400); margin-bottom: 20px;">No patients currently in the queue.</p>
        <button onclick="window.location.href='appointments.php?module=appointment&sub=scheduling'" style="padding: 12px 24px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer;">
            <i class="fas fa-plus"></i> Schedule Appointment
        </button>
    </div>
</div>

<?php elseif ($subModule == 'reminder'): ?>

<!-- ============================================
APPOINTMENT REMINDERS - EMPTY DATA
============================================ -->
<div style="background: white; border-radius: var(--radius); padding: 24px; box-shadow: var(--shadow);">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; flex-wrap: wrap; gap: 12px;">
        <div>
            <h3 style="font-size: 18px; font-weight: 600; color: var(--gray-900);">Clinical Appointment &amp; Schedule Reminders</h3>
            <p style="color: var(--gray-500); font-size: 14px; margin-top: 4px;">Automated multi-channel alerts for Doctors (Email alerts <strong>1 day / 24h</strong>, <strong>10 hours</strong>, and <strong>5 hours</strong> before consultation) and Patients (SMS, WhatsApp, Email).</p>
        </div>
        <div style="display: flex; gap: 8px;">
            <button onclick="remLoad()" style="padding: 10px 16px; background: var(--gray-100); color: var(--gray-700); border: 1px solid var(--gray-200); border-radius: 8px; font-weight: 500; cursor: pointer;">
                <i class="fas fa-sync"></i> Refresh
            </button>
            <button onclick="remSendNow()" style="padding: 10px 20px; background: var(--primary-color); color: white; border: none; border-radius: 8px; font-weight: 500; cursor: pointer; display: flex; align-items: center; gap: 8px;">
                <i class="fas fa-paper-plane"></i> Dispatch Due Reminders Now
            </button>
        </div>
    </div>

    <!-- Summary Stats Bar -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 20px;">
        <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 14px;">
            <div style="font-size: 12px; color: #1e40af; font-weight: 600; text-transform: uppercase;">Doctor 1-Day (24h) Alert</div>
            <div style="font-size: 20px; font-weight: 700; color: #1e3a8a; margin-top: 4px;" id="stat-doc-24h">0</div>
            <div style="font-size: 11px; color: #3b82f6;">Automated email to doctor</div>
        </div>
        <div style="background: #fdf4ff; border: 1px solid #f5d0fe; border-radius: 8px; padding: 14px;">
            <div style="font-size: 12px; color: #86198f; font-weight: 600; text-transform: uppercase;">Doctor 10-Hour Alert</div>
            <div style="font-size: 20px; font-weight: 700; color: #701a75; margin-top: 4px;" id="stat-doc-10h">0</div>
            <div style="font-size: 11px; color: #a21caf;">Upcoming schedule reminder</div>
        </div>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 14px;">
            <div style="font-size: 12px; color: #991b1b; font-weight: 600; text-transform: uppercase;">Doctor 5-Hour Alert</div>
            <div style="font-size: 20px; font-weight: 700; color: #7f1d1d; margin-top: 4px;" id="stat-doc-5h">0</div>
            <div style="font-size: 11px; color: #dc2626;">Immediate preparation alert</div>
        </div>
        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px;">
            <div style="font-size: 12px; color: #166534; font-weight: 600; text-transform: uppercase;">Patient Reminders</div>
            <div style="font-size: 20px; font-weight: 700; color: #14532d; margin-top: 4px;" id="stat-patient-rem">0</div>
            <div style="font-size: 11px; color: #16a34a;">SMS &amp; WhatsApp reminders</div>
        </div>
    </div>

    <div style="display: grid; grid-template-columns: 1.1fr 0.9fr; gap: 20px;">
        <div>
            <h4 style="font-size:14px;font-weight:600;margin-bottom:12px;color:var(--gray-800);display:flex;align-items:center;gap:6px;">
                <i class="fas fa-calendar-check" style="color:var(--primary-color);"></i> Upcoming Consultations &amp; Alert Status
            </h4>
            <div id="rem-upcoming" style="max-height:500px;overflow:auto;font-size:13px;padding-right:4px;">Loading queue...</div>
        </div>
        <div>
            <h4 style="font-size:14px;font-weight:600;margin-bottom:12px;color:var(--gray-800);display:flex;align-items:center;gap:6px;">
                <i class="fas fa-history" style="color:var(--primary-color);"></i> Recent Sent Notifications Log
            </h4>
            <div id="rem-logs" style="max-height:500px;overflow:auto;font-size:13px;padding-right:4px;">Loading logs...</div>
        </div>
    </div>
</div>
<script>
const remApi = 'api.php?endpoint=appointments/portal-staff';
async function remLoad(){
    try {
        const r = await fetch(remApi + '&action=reminders_queue');
        const j = await r.json(); if(!j.success) return;
        const up = j.data.upcoming || [], logs = j.data.logs || [];
        
        let cDoc24 = 0, cDoc10 = 0, cDoc5 = 0, cPat = 0;
        up.forEach(a => {
            if (a.reminder_doc_24h_sent == 1) cDoc24++;
            if (a.reminder_doc_10h_sent == 1) cDoc10++;
            if (a.reminder_doc_5h_sent == 1) cDoc5++;
            if (a.reminder_24h_sent == 1 || a.reminder_2h_sent == 1) cPat++;
        });
        document.getElementById('stat-doc-24h').textContent = cDoc24 + ' Sent';
        document.getElementById('stat-doc-10h').textContent = cDoc10 + ' Sent';
        document.getElementById('stat-doc-5h').textContent = cDoc5 + ' Sent';
        document.getElementById('stat-patient-rem').textContent = cPat + ' Sent';

        document.getElementById('rem-upcoming').innerHTML = up.length ? up.map(a => {
            const isVirt = a.mode === 'virtual';
            const badgeType = isVirt ? '<span style="background:#e0f2fe;color:#0369a1;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;">Virtual Video</span>' : '<span style="background:#f1f5f9;color:#475569;padding:2px 6px;border-radius:4px;font-size:11px;font-weight:600;">In-Person</span>';
            const mins = parseInt(a.diff_minutes || 0);
            let timeRemainingText = '';
            if (mins > 60) {
                const hrs = Math.floor(mins / 60);
                timeRemainingText = `In ~${hrs} hr${hrs > 1 ? 's' : ''}`;
            } else if (mins > 0) {
                timeRemainingText = `In ${mins} mins`;
            } else {
                timeRemainingText = `<span style="color:#ef4444;font-weight:600;">Due now</span>`;
            }

            return `
            <div style="padding:14px;border:1px solid var(--gray-200);border-radius:8px;margin-bottom:10px;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,0.04);">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:6px;">
                    <div>
                        <strong style="color:var(--gray-900);">${a.patient_name}</strong> 
                        <span style="color:var(--gray-500);font-size:12px;">(${a.phone || 'No phone'})</span>
                        <div style="margin-top:2px;">${badgeType} <span style="font-family:monospace;font-size:11px;color:var(--gray-600);">${a.booking_ref||'#'+a.id}</span></div>
                    </div>
                    <div style="text-align:right;">
                        <span style="font-weight:600;font-size:12px;color:var(--primary-color);">${a.appointment_date} ${String(a.appointment_time).slice(0,5)}</span><br>
                        <small style="color:var(--gray-500);font-size:11px;">${timeRemainingText}</small>
                    </div>
                </div>

                <div style="margin-top:8px;padding-top:8px;border-top:1px dashed var(--gray-200);display:flex;flex-direction:column;gap:4px;">
                    <div style="font-size:12px;color:var(--gray-700);">
                        <strong>Doctor:</strong> Dr. ${a.doctor_name || 'Unassigned'} 
                        <span style="color:var(--gray-400);font-size:11px;">(${a.doctor_email || 'No email'})</span>
                    </div>
                    <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:4px;font-size:11px;">
                        <span style="color:var(--gray-600);"><strong>Doctor Email Alerts:</strong></span>
                        <span style="color:${a.reminder_doc_24h_sent==1?'#16a34a':'#ea580c'};font-weight:500;">
                            1-Day: ${a.reminder_doc_24h_sent==1?'✅ Sent':'⏳ Pending'}
                        </span>
                        <span style="color:${a.reminder_doc_10h_sent==1?'#16a34a':'#ea580c'};font-weight:500;">
                            10h: ${a.reminder_doc_10h_sent==1?'✅ Sent':'⏳ Pending'}
                        </span>
                        <span style="color:${a.reminder_doc_5h_sent==1?'#16a34a':'#ea580c'};font-weight:500;">
                            5h: ${a.reminder_doc_5h_sent==1?'✅ Sent':'⏳ Pending'}
                        </span>
                    </div>
                    <div style="display:flex;gap:12px;flex-wrap:wrap;font-size:11px;color:var(--gray-500);">
                        <span>Patient SMS/WhatsApp:</span>
                        <span>24h: ${a.reminder_24h_sent==1?'✅ Sent':'⏳ Pending'}</span>
                        <span>2h: ${a.reminder_2h_sent==1?'✅ Sent':'⏳ Pending'}</span>
                    </div>
                </div>
            </div>`;
        }).join('') : '<p style="color:var(--gray-500);padding:14px;background:#f8fafc;border-radius:8px;">No upcoming scheduled appointments found.</p>';

        document.getElementById('rem-logs').innerHTML = logs.length ? logs.map(l => {
            const ch = String(l.channel).toLowerCase();
            const chBadge = ch === 'email' ? '<span style="background:#e0e7ff;color:#4338ca;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:600;">EMAIL</span>' :
                            ch === 'whatsapp' ? '<span style="background:#dcfce7;color:#15803d;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:600;">WHATSAPP</span>' :
                            ch === 'sms' ? '<span style="background:#fef3c7;color:#b45309;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:600;">SMS</span>' :
                            '<span style="background:#f1f5f9;color:#475569;padding:2px 6px;border-radius:4px;font-size:10px;font-weight:600;">PORTAL</span>';
            const recipient = l.doctor_name ? `👨‍⚕️ Dr. ${l.doctor_name}` : (l.patient_name ? `👤 ${l.patient_name}` : '');
            return `
            <div style="padding:12px;border:1px solid var(--gray-200);border-radius:8px;margin-bottom:8px;background:#fff;">
                <div style="display:flex;justify-content:space-between;align-items:center;">
                    <div>${chBadge} <strong style="font-size:12px;color:var(--gray-900);margin-left:4px;">${l.subject}</strong></div>
                    <span style="font-size:11px;color:var(--gray-400);">${l.created_at}</span>
                </div>
                ${recipient ? `<div style="font-size:12px;color:var(--gray-700);margin-top:4px;font-weight:500;">Recipient: ${recipient}</div>` : ''}
                <div style="color:var(--gray-600);font-size:11px;margin-top:4px;white-space:pre-line;line-height:1.4;background:#f8fafc;padding:6px 8px;border-radius:4px;max-height:80px;overflow:hidden;text-overflow:ellipsis;">${l.body}</div>
            </div>`;
        }).join('') : '<p style="color:var(--gray-500);padding:14px;background:#f8fafc;border-radius:8px;">No notification logs recorded yet.</p>';
    } catch(err) {
        console.error('remLoad error', err);
    }
}
async function remSendNow(){
    try {
        const btn = event?.currentTarget;
        if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Dispatching...'; }
        const r = await fetch(remApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'send_reminders'})});
        const j = await r.json();
        alert(j.message || 'Reminders dispatched successfully');
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fas fa-paper-plane"></i> Dispatch Due Reminders Now'; }
        remLoad();
    } catch(e) {
        alert('Error dispatching reminders: ' + e.message);
    }
}
remLoad();
</script>

<?php elseif ($subModule == 'telemedicine'): ?>

<!-- Top Quick Navigation Pills -->
<div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:16px;">
    <a href="dashboard.php" style="display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:10px;background:#fff;color:#1e293b;border:1px solid #e2e8f0;font-size:12.5px;font-weight:600;text-decoration:none;"><i class="fas fa-th-large" style="color:#475569;"></i> Doctor dashboard</a>
    <a href="appointments.php?module=appointment&sub=telemedicine" style="display:inline-flex;align-items:center;gap:8px;padding:9px 18px;border-radius:10px;background:#1a6fcb;color:#fff;font-size:12.5px;font-weight:600;text-decoration:none;box-shadow:0 2px 8px rgba(26,111,203,0.22);"><i class="fas fa-video"></i> Virtual queue</a>
    <a href="appointments.php?module=appointment&sub=scheduling" style="display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:10px;background:#fff;color:#1e293b;border:1px solid #e2e8f0;font-size:12.5px;font-weight:600;text-decoration:none;"><i class="fas fa-calendar-alt" style="color:#475569;"></i> All appointments</a>
    <a href="department.php?module=consultation&sub=diagnosis" style="display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:10px;background:#fff;color:#1e293b;border:1px solid #e2e8f0;font-size:12.5px;font-weight:600;text-decoration:none;"><i class="fas fa-heartbeat" style="color:#475569;"></i> Consultation and diagnosis</a>
    <a href="appointments.php?module=appointment&sub=reminder" style="display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:10px;background:#fff;color:#1e293b;border:1px solid #e2e8f0;font-size:12.5px;font-weight:600;text-decoration:none;"><i class="fas fa-bell" style="color:#475569;"></i> Reminders</a>
</div>

<div style="display:grid;grid-template-columns:360px 1fr;gap:20px;align-items:start;">
    <!-- LEFT: VIRTUAL QUEUE -->
    <div style="background:#fff;border:1px solid #e5edf7;border-radius:16px;padding:20px;box-shadow:0 6px 20px rgba(15,41,66,0.04);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;">
            <div style="display:flex;align-items:center;gap:8px;">
                <h3 style="margin:0;font-size:16px;font-weight:700;color:#0f172a;">Virtual queue</h3>
                <span id="tm-total" style="display:inline-flex;align-items:center;justify-content:center;min-width:22px;height:22px;padding:0 7px;border-radius:999px;background:#e0ecff;color:#1d4ed8;font-size:11.5px;font-weight:700;">0</span>
            </div>
            <button onclick="tmLoad()" style="padding:6px 12px;border:1px solid #cbd5e1;background:#fff;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;color:#334155;">Refresh</button>
        </div>

        <div style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
            <span style="padding:4px 10px;border-radius:999px;background:#ede9fe;color:#6d28d9;font-size:11.5px;font-weight:600;">Waiting <strong id="tm-wait">0</strong></span>
            <span style="padding:4px 10px;border-radius:999px;background:#dcfce7;color:#15803d;font-size:11.5px;font-weight:600;">Done <strong id="tm-done">0</strong></span>
        </div>

        <div style="position:relative;margin-bottom:14px;">
            <i class="fas fa-search" style="position:absolute;left:11px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:12px;"></i>
            <input id="tm-search" type="search" placeholder="Search patient or booking ref..." oninput="tmRenderQueue()" style="width:100%;padding:8px 10px 8px 32px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;outline:none;">
        </div>

        <div id="tm-list" style="max-height:600px;overflow-y:auto;">Loading...</div>
    </div>

    <!-- RIGHT: CONSULTATION ROOM -->
    <div style="background:#fff;border:1px solid #e5edf7;border-radius:16px;padding:22px 24px;box-shadow:0 6px 20px rgba(15,41,66,0.04);" id="tm-room">
        <div style="text-align:center;padding:70px 20px;color:#64748b;">
            <div style="width:64px;height:64px;border-radius:16px;background:#eff6ff;color:#1a6fcb;display:inline-flex;align-items:center;justify-content:center;font-size:26px;margin-bottom:14px;">
                <i class="fas fa-video"></i>
            </div>
            <h3 style="margin:0 0 6px;font-size:17px;font-weight:700;color:#0f172a;">Select a virtual consultation</h3>
            <p style="margin:0;font-size:13.5px;max-width:440px;margin:0 auto;line-height:1.55;">Choose a patient from the queue on the left to join their video call, review medical history, document clinical notes, and issue a signed e-prescription.</p>
        </div>
    </div>
</div>
<script>
const tmApi = 'api.php?endpoint=appointments/portal-staff';
let tmCurrentId = 0, tmMeds = [], tmRows = [];
function tmEsc(s){return String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}
function tmFmtDate(dStr){
    if(!dStr) return '';
    const p = String(dStr).split('-'); if(p.length!==3) return dStr;
    const m = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][parseInt(p[1],10)-1] || p[1];
    return parseInt(p[2],10) + ' ' + m;
}

function tmRenderQueue(){
    const q = (document.getElementById('tm-search')?.value || '').trim().toLowerCase();
    const list = tmRows.filter(v => !q || String(v.patient_name||'').toLowerCase().includes(q) || String(v.booking_ref||'').toLowerCase().includes(q));
    document.getElementById('tm-list').innerHTML = list.length ? list.map(v => {
        const active = tmCurrentId == v.id;
        const stColor = v.status==='waiting' ? '#6d28d9' : (v.status==='completed' ? '#15803d' : '#1d4ed8');
        const stBg    = v.status==='waiting' ? '#ede9fe' : (v.status==='completed' ? '#dcfce7' : '#dbeafe');
        const payBg   = v.payment_status==='paid' ? '#dcfce7' : '#fef3c7';
        const payCol  = v.payment_status==='paid' ? '#15803d' : '#b45309';
        return `
        <div onclick="tmOpen(${v.id})" style="display:flex;align-items:center;gap:12px;padding:12px 14px;border:1px solid ${active?'#1a6fcb':'#e5edf7'};border-radius:12px;margin-bottom:10px;cursor:pointer;background:${active?'#f0f7ff':'#fff'};transition:all .15s;">
            <div style="min-width:54px;height:52px;display:flex;flex-direction:column;align-items:center;justify-content:center;background:#1a6fcb;color:#fff;border-radius:10px;flex-shrink:0;padding:4px 6px;">
                <div style="font-size:10px;font-weight:600;opacity:0.9;">${tmEsc(tmFmtDate(v.appointment_date))}</div>
                <div style="font-size:15px;font-weight:800;line-height:1.15;">${tmEsc(String(v.appointment_time||'').slice(0,5))}</div>
            </div>
            <div style="flex:1;min-width:0;">
                <div style="font-weight:700;font-size:14px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${tmEsc(v.patient_name)}</div>
                <div style="font-size:11.5px;color:#64748b;margin:2px 0 5px;">${tmEsc(v.booking_ref||'VC-'+v.id)} &middot; ${tmEsc(String(v.channel||'video').toUpperCase())}</div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <span style="padding:2px 8px;border-radius:999px;background:${stBg};color:${stColor};font-size:10.5px;font-weight:600;text-transform:capitalize;">${tmEsc(v.status)}</span>
                    <span style="padding:2px 8px;border-radius:999px;background:${payBg};color:${payCol};font-size:10.5px;font-weight:600;text-transform:capitalize;">${tmEsc(v.payment_status||'unpaid')}</span>
                </div>
            </div>
        </div>`;
    }).join('') : '<p style="color:#94a3b8;font-size:13px;text-align:center;padding:24px 0;">No virtual consultations found.</p>';
}

async function tmLoad(){
    const r = await fetch(tmApi + '&action=virtual_list');
    const j = await r.json(); if(!j.success) return;
    const s = j.data.stats || {};
    tmRows = j.data.rows || [];
    document.getElementById('tm-total').textContent = s.total || 0;
    document.getElementById('tm-wait').textContent = s.waiting || 0;
    const doneEl = document.getElementById('tm-done');
    if(doneEl) doneEl.textContent = tmRows.filter(x => x.status === 'completed').length;
    tmRenderQueue();
}

async function tmOpen(id){
    tmCurrentId = id; tmRenderQueue();
    const [r, mr] = await Promise.all([
        fetch(tmApi + '&action=virtual_room&id=' + id),
        tmMeds.length ? Promise.resolve(null) : fetch(tmApi + '&action=medicines')
    ]);
    if(mr){ const mj = await mr.json(); if(mj.success) tmMeds = mj.data || []; }
    const j = await r.json(); if(!j.success) return alert(j.message);
    const c = j.data.consultation, msgs = j.data.messages || [], visits = j.data.visits || [], prevC = j.data.previous_consultations || [], prevRx = j.data.previous_prescriptions || [];
    const medOpts = '<option value="">Select medicine...</option>' + tmMeds.map(m => `<option value="${m.id}">${tmEsc(m.name)} (Stock: ${Number(m.stock_qty)})</option>`).join('');
    const initials = (String(c.first_name||'')[0]||'') + (String(c.last_name||'')[0]||'');

    document.getElementById('tm-room').innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;border-bottom:1px solid #e9ecf1;padding-bottom:16px;margin-bottom:18px;">
            <div style="display:flex;align-items:center;gap:14px;">
                <div style="width:48px;height:48px;border-radius:12px;background:#1a6fcb;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:17px;flex-shrink:0;">${tmEsc(initials.toUpperCase())}</div>
                <div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                        <h3 style="margin:0;font-size:17px;font-weight:700;color:#0f172a;">${tmEsc(c.first_name)} ${tmEsc(c.last_name)}</h3>
                        <span style="padding:3px 9px;border-radius:999px;background:#ede9fe;color:#6d28d9;font-size:11px;font-weight:600;">Virtual - ${tmEsc(String(c.channel||'video'))}</span>
                        <span style="padding:3px 9px;border-radius:999px;background:${c.allergies?'#fee2e2':'#f1f5f9'};color:${c.allergies?'#b91c1c':'#64748b'};font-size:11px;font-weight:600;">Allergies: ${tmEsc(c.allergies || 'None recorded')}</span>
                    </div>
                    <div style="font-size:12.5px;color:#64748b;margin-top:4px;">${tmEsc(c.patient_no)} &middot; ${tmEsc(c.booking_ref)} &middot; ${tmEsc(tmFmtDate(c.appointment_date))} ${tmEsc(String(c.appointment_time||'').slice(0,5))}</div>
                </div>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <a href="${tmEsc(c.meeting_url)}" target="_blank" style="display:inline-flex;align-items:center;gap:7px;padding:9px 18px;background:#1a6fcb;color:#fff;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;"><i class="fas fa-video"></i> Join video/audio room</a>
                <a href="consultation.php?visit_id=${c.visit_id}&patient_id=${c.patient_id}&department_id=${c.department_id||85}" style="display:inline-flex;align-items:center;gap:7px;padding:9px 16px;background:#fff;color:#1e293b;border:1px solid #cbd5e1;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;"><i class="fas fa-stethoscope"></i> Full clinical form</a>
            </div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:18px;">
            <div style="background:#f8fafc;padding:14px 16px;border-radius:12px;font-size:12.5px;max-height:190px;overflow:auto;border:1px solid #e5edf7;">
                <div style="font-weight:700;color:#0f172a;margin-bottom:8px;"><i class="fas fa-history" style="color:#1a6fcb;margin-right:5px;"></i> Medical history &amp; previous records</div>
                <div style="margin-bottom:4px;color:#334155;"><strong>Prior Visits:</strong> ${visits.map(v=>v.visit_date+' ('+v.status+')').join(', ') || 'None'}</div>
                <div style="margin-bottom:4px;color:#334155;"><strong>Prior Diagnoses:</strong> ${prevC.map(x=>x.diagnosis).filter(Boolean).join('; ') || 'None'}</div>
                <div style="margin-bottom:8px;color:#334155;"><strong>Prior Prescriptions:</strong> ${prevRx.map(x=>x.prescription_no+' ['+x.status+']').join(', ') || 'None'}</div>
                <a href="consultation.php?visit_id=${c.visit_id}&patient_id=${c.patient_id}&department_id=${c.department_id||85}" style="color:#1a6fcb;font-weight:600;text-decoration:none;">Open comprehensive EMR file &rarr;</a>
            </div>
            <div style="background:#f8fafc;padding:14px 16px;border-radius:12px;display:flex;flex-direction:column;height:190px;border:1px solid #e5edf7;">
                <div style="font-size:12.5px;font-weight:700;margin-bottom:8px;color:#0f172a;"><i class="fas fa-comments" style="color:#1a6fcb;margin-right:5px;"></i> Secure patient chat &amp; documents</div>
                <div id="tm-msgs" style="flex:1;overflow:auto;font-size:12.5px;margin-bottom:8px;color:#334155;">
                    ${msgs.map(m => `<div style="margin-bottom:5px;padding:5px 8px;background:#fff;border-radius:8px;border:1px solid #e2e8f0;"><strong>${tmEsc(m.sender_name)}:</strong> ${tmEsc(m.message||'')}${m.attachment_path?` <a href="${tmEsc(m.attachment_path)}" target="_blank" style="color:#1a6fcb;font-weight:600;">[📄 ${tmEsc(m.attachment_name)}]</a>`:''}</div>`).join('') || '<span style="color:#94a3b8;">No messages yet.</span>'}
                </div>
                <div style="display:flex;gap:6px;">
                    <input id="tm-chat-in" placeholder="Type message to patient..." style="flex:1;padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;outline:none;" onkeydown="if(event.key==='Enter') tmSendChat(${c.id})">
                    <button onclick="tmSendChat(${c.id})" style="padding:7px 14px;background:#1a6fcb;color:#fff;border:0;border-radius:8px;cursor:pointer;font-size:12.5px;font-weight:600;">Send</button>
                </div>
            </div>
        </div>

        <div style="border-top:1px solid #e9ecf1;padding-top:16px;margin-bottom:18px;">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
                <h4 style="font-size:15px;font-weight:700;margin:0;color:#0f172a;">Clinical consultation &amp; EMR documentation</h4>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;font-size:13px;">
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">1. Chief complaints &amp; symptoms</label>
                    <textarea id="tm-cc" rows="2" placeholder="Patient's presenting complaints and symptoms..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">${tmEsc(c.chief_complaint||'')}</textarea>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">2. Past medical history</label>
                    <textarea id="tm-hist" rows="2" placeholder="Relevant past medical/surgical history..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">${tmEsc(c.history||'')}</textarea>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">3. Physical examination / tele-observations</label>
                    <textarea id="tm-notes" rows="2" placeholder="Clinical assessment, observations, and exam findings..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">${tmEsc(c.clinical_notes||'')}</textarea>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">4. Differential diagnosis</label>
                    <textarea id="tm-diff" rows="2" placeholder="Differential diagnoses considered..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">${tmEsc(c.differential_diagnosis||'')}</textarea>
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">5. Final diagnosis &amp; ICD-10</label>
                    <input id="tm-dx" value="${tmEsc(c.diagnosis||'')}" placeholder="e.g. Acute Bronchitis (J20.9)" style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">
                </div>
                <div>
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">6. Clinical recommendation</label>
                    <select id="tm-rec" style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;background:#fff;outline:none;">
                        <option value="none">Recommendation: None</option>
                        <option value="lab" ${c.recommendation==='lab'?'selected':''}>Recommend Laboratory Investigation</option>
                        <option value="imaging" ${c.recommendation==='imaging'?'selected':''}>Recommend Radiology / Imaging</option>
                        <option value="in_person" ${c.recommendation==='in_person'?'selected':''}>Recommend In-Person Clinic Visit</option>
                        <option value="emergency" ${c.recommendation==='emergency'?'selected':''}>Urgent Emergency Assessment</option>
                        <option value="referral" ${c.recommendation==='referral'?'selected':''}>Specialist Department Referral</option>
                    </select>
                </div>
                <div style="grid-column:1/-1;">
                    <label style="display:block;font-size:11.5px;font-weight:600;color:#475569;margin-bottom:4px;">7. Management &amp; treatment plan</label>
                    <textarea id="tm-plan" rows="2" placeholder="Treatment plan, advice, and instructions for patient..." style="width:100%;padding:9px 11px;border:1px solid #cbd5e1;border-radius:8px;font-size:13px;outline:none;">${tmEsc(c.treatment_plan||'')}</textarea>
                </div>
                <div style="grid-column:1/-1;display:flex;justify-content:space-between;align-items:center;background:#f8fafc;padding:12px 16px;border-radius:10px;border:1px solid #e5edf7;flex-wrap:wrap;gap:10px;">
                    <div style="display:flex;align-items:center;gap:10px;">
                        <label style="font-size:12px;font-weight:600;color:#334155;"><i class="fas fa-calendar-check" style="color:#1a6fcb;"></i> Follow-up date:</label>
                        <input id="tm-fudate" type="date" value="${tmEsc(c.follow_up_date||'')}" style="padding:7px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
                    </div>
                    <div style="display:flex;gap:8px;">
                        <button onclick="tmSaveClinical(${c.id},'in_progress')" style="padding:9px 18px;background:#fff;color:#1e293b;border:1px solid #cbd5e1;border-radius:8px;cursor:pointer;font-weight:600;font-size:13px;">Save draft</button>
                        <button onclick="tmSaveClinical(${c.id},'completed')" style="padding:9px 20px;background:#059669;color:#fff;border:0;border-radius:8px;cursor:pointer;font-weight:600;font-size:13px;">Complete consultation</button>
                    </div>
                </div>
            </div>
        </div>

        <div style="border-top:1px solid #e9ecf1;padding-top:16px;">
            <h4 style="font-size:14.5px;font-weight:700;color:#0f172a;margin:0 0 10px;"><i class="fas fa-prescription" style="color:#0f766e;"></i> Issue signed e-prescription</h4>
            <div style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr 0.8fr;gap:8px;margin-bottom:10px;">
                <select id="rx-item" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;background:#fff;">${medOpts}</select>
                <input id="rx-dosage" placeholder="Dosage (500mg)" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
                <input id="rx-freq" placeholder="Freq (2x/day)" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
                <input id="rx-dur" placeholder="Duration (5 days)" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
                <input id="rx-qty" type="number" value="10" min="1" placeholder="Qty" style="padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;font-size:12.5px;">
            </div>
            <button onclick="tmPrescribe(${c.id})" style="padding:9px 18px;background:#0f766e;color:#fff;border:0;border-radius:8px;cursor:pointer;font-weight:600;font-size:13px;">
                <i class="fas fa-signature"></i> Authorize &amp; sign e-prescription
            </button>
        </div>
    `;
}

async function tmSendChat(vcId){
    const inp = document.getElementById('tm-chat-in'); const msg = inp.value.trim(); if(!msg) return;
    await fetch(tmApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'virtual_chat',virtual_consultation_id:vcId,message:msg})});
    tmOpen(vcId);
}
async function tmSaveClinical(vcId, status){
    const payload = {
        action:'virtual_save_clinical', virtual_consultation_id:vcId, status,
        chief_complaint:document.getElementById('tm-cc')?.value || '',
        history:document.getElementById('tm-hist')?.value || '',
        examination:document.getElementById('tm-notes')?.value || '',
        clinical_notes:document.getElementById('tm-notes')?.value || '',
        differential_diagnosis:document.getElementById('tm-diff')?.value || '',
        diagnosis:document.getElementById('tm-dx')?.value || '',
        icd_code:document.getElementById('tm-dx')?.value || '',
        treatment_plan:document.getElementById('tm-plan')?.value || '',
        recommendation:document.getElementById('tm-rec')?.value || 'none',
        follow_up_date:document.getElementById('tm-fudate')?.value || ''
    };
    const r = await fetch(tmApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});
    const j = await r.json(); alert(j.message); tmOpen(vcId);
}
async function tmPrescribe(vcId, overrideReason=''){
    const itemId = document.getElementById('rx-item').value;
    if(!itemId) return alert('Select a medicine first.');
    const payload = {
        action:'virtual_prescribe', virtual_consultation_id:vcId,
        diagnosis:document.getElementById('tm-dx').value,
        allergy_override_reason: overrideReason,
        items:[{
            item_id: Number(itemId),
            dosage: document.getElementById('rx-dosage').value || '1 tab',
            frequency: document.getElementById('rx-freq').value || 'Twice daily',
            duration: document.getElementById('rx-dur').value || '5 days',
            quantity: Number(document.getElementById('rx-qty').value || 10)
        }]
    };
    const r = await fetch(tmApi, {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});
    const j = await r.json();
    if(j.code === 'allergy_conflict'){
        const reason = prompt(j.message + '\n\nEnter written clinical override reason to proceed:');
        if(reason) return tmPrescribe(vcId, reason);
        return;
    }
    alert(j.message);
    if(j.success) tmOpen(vcId);
}
tmLoad();
</script>

<?php endif; ?>

<?php
require_once __DIR__ . '/includes/footer.php';
?>