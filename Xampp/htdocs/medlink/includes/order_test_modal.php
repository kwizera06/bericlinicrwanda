<!-- Shared Order Test Modal for Inpatients (Lab & Imaging) -->
<div id="adm-test-order-modal" style="display:none;position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.55);align-items:center;justify-content:center;backdrop-filter:blur(2px);">
  <div style="background:white;border-radius:12px;width:720px;max-width:96vw;max-height:92vh;display:flex;flex-direction:column;box-shadow:0 20px 25px -5px rgba(0,0,0,0.1),0 10px 10px -5px rgba(0,0,0,0.04);overflow:hidden;animation:admFadeIn 0.15s ease-out;">
    
    <!-- Header -->
    <div style="padding:16px 20px;background:#f8fafc;border-bottom:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;">
      <div>
        <h3 style="font-size:16px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
          <span id="adm-ot-icon" style="color:#2563eb;"><i class="fas fa-flask"></i></span>
          <span id="adm-ot-title">Request Diagnostic Test</span>
        </h3>
        <p id="adm-ot-patient-info" style="font-size:12px;color:#64748b;margin:3px 0 0;"></p>
      </div>
      <button type="button" onclick="admCloseTestModal()" style="border:none;background:none;font-size:22px;color:#94a3b8;cursor:pointer;line-height:1;padding:4px;" hover="color:#0f172a">&times;</button>
    </div>

    <!-- Body -->
    <div style="padding:18px 20px;overflow-y:auto;flex:1;">
      
      <!-- Type Switch & Priority & Date -->
      <div style="display:flex;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;">
        <!-- Order Type Tabs -->
        <div style="display:inline-flex;background:#f1f5f9;border-radius:8px;padding:3px;gap:2px;">
          <button type="button" id="adm-ot-tab-lab" onclick="admSetTestType('lab')" style="padding:6px 14px;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;background:#2563eb;color:white;transition:all 0.15s;">
            <i class="fas fa-flask"></i> Laboratory
          </button>
          <button type="button" id="adm-ot-tab-imaging" onclick="admSetTestType('imaging')" style="padding:6px 14px;border:none;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;background:transparent;color:#475569;transition:all 0.15s;">
            <i class="fas fa-x-ray"></i> Imaging / Radiology
          </button>
        </div>

        <div style="display:flex;gap:10px;align-items:center;">
          <!-- Priority -->
          <div>
            <label style="font-size:11px;font-weight:600;color:#64748b;display:block;margin-bottom:2px;">Priority</label>
            <select id="adm-ot-priority" style="padding:5px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;color:#334155;background:white;">
              <option value="routine">Routine</option>
              <option value="urgent">Urgent</option>
              <option value="stat">STAT (Emergency)</option>
            </select>
          </div>
          <!-- Order Date -->
          <div>
            <label style="font-size:11px;font-weight:600;color:#64748b;display:block;margin-bottom:2px;">Date</label>
            <input type="date" id="adm-ot-date" value="<?= date('Y-m-d') ?>" style="padding:5px 8px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;color:#334155;background:white;">
          </div>
        </div>
      </div>

      <!-- Search Box with Autocomplete -->
      <div style="position:relative;margin-bottom:16px;">
        <label id="adm-ot-search-label" style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px;">Search Laboratory Test</label>
        <div style="position:relative;">
          <i class="fas fa-search" style="position:absolute;left:10px;top:10px;color:#94a3b8;font-size:13px;"></i>
          <input type="text" id="adm-ot-search-input" placeholder="Type test name, code or category..." autocomplete="off" oninput="admOnTestSearchInput()" onfocus="admOnTestSearchFocus()" style="width:100%;padding:8px 12px 8px 32px;border:1px solid #93c5fd;border-radius:6px;font-size:13px;box-sizing:border-box;outline:none;" />
          <span id="adm-ot-search-spinner" style="display:none;position:absolute;right:10px;top:10px;color:#94a3b8;font-size:13px;"><i class="fas fa-spinner fa-spin"></i></span>
        </div>
        <!-- Dropdown Results -->
        <div id="adm-ot-search-results" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:10010;background:white;border:1px solid #cbd5e1;border-radius:8px;box-shadow:0 10px 15px -3px rgba(0,0,0,0.1);max-height:220px;overflow-y:auto;margin-top:4px;"></div>
      </div>

      <!-- Selected Tests List -->
      <div style="margin-bottom:16px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
          <span style="font-size:12px;font-weight:600;color:#334155;">Selected Tests (<span id="adm-ot-count">0</span>)</span>
          <span id="adm-ot-total-est" style="font-size:12px;font-weight:700;color:#16a34a;">0 RWF</span>
        </div>
        <div id="adm-ot-selected-container" style="border:1px solid #e2e8f0;border-radius:8px;min-height:90px;max-height:180px;overflow-y:auto;background:#fafafa;padding:6px;">
          <div id="adm-ot-empty-msg" style="text-align:center;padding:24px 10px;color:#94a3b8;font-size:12px;">
            <i class="fas fa-clipboard-list" style="font-size:24px;display:block;margin-bottom:6px;color:#cbd5e1;"></i>
            No tests added yet. Use search above to select tests.
          </div>
          <div id="adm-ot-selected-list" style="display:flex;flex-direction:column;gap:6px;"></div>
        </div>
      </div>

      <!-- Clinical Notes / Indication -->
      <div style="margin-bottom:4px;">
        <label style="display:block;font-size:12px;font-weight:600;color:#334155;margin-bottom:4px;">Clinical Indication / Reason for Request</label>
        <textarea id="adm-ot-notes" placeholder="Enter clinical reason, suspected diagnosis, or instructions..." rows="2" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:12px;box-sizing:border-box;resize:vertical;"></textarea>
      </div>

    </div>

    <!-- Footer -->
    <div style="padding:12px 20px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;gap:10px;align-items:center;">
      <button type="button" onclick="admCloseTestModal()" style="padding:8px 16px;border:1px solid #cbd5e1;background:white;color:#475569;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;">Cancel</button>
      <button type="button" id="adm-ot-submit-btn" onclick="admSubmitTestOrder()" style="padding:8px 18px;border:none;background:#2563eb;color:white;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;display:flex;align-items:center;gap:6px;">
        <i class="fas fa-paper-plane"></i> Submit Request
      </button>
    </div>

  </div>
</div>

<script>
window.admTestState = {
  visitId: 0,
  patientId: 0,
  assignmentId: 0,
  patientName: '',
  bedInfo: '',
  orderType: 'lab', // 'lab' | 'imaging'
  selectedTests: [], // [{id, name, code, speciality, price, body_part, notes}]
  searchCache: {lab: [], imaging: []},
  searchTimer: null
};

function admOrderTestModal(visitId, patientId, patientName, assignId, bedInfo){
  const st = window.admTestState;
  st.visitId = parseInt(visitId) || 0;
  st.patientId = parseInt(patientId) || 0;
  st.assignmentId = parseInt(assignId) || 0;
  st.patientName = patientName || '';
  st.bedInfo = bedInfo || '';
  st.orderType = 'lab';
  st.selectedTests = [];

  const m = document.getElementById('adm-test-order-modal');
  if(!m) return;

  document.getElementById('adm-ot-patient-info').innerHTML = 
    `Patient: <strong style="color:#0f172a;">${wEscModal(st.patientName)}</strong>` +
    (st.bedInfo ? ` &nbsp;|&nbsp; Location: <span style="color:#475569;">${wEscModal(st.bedInfo)}</span>` : '') +
    (st.visitId ? ` &nbsp;|&nbsp; Visit ID: #${st.visitId}` : '');

  document.getElementById('adm-ot-priority').value = 'routine';
  document.getElementById('adm-ot-date').value = new Date().toISOString().split('T')[0];
  document.getElementById('adm-ot-notes').value = '';
  document.getElementById('adm-ot-search-input').value = '';
  document.getElementById('adm-ot-search-results').style.display = 'none';

  admSetTestType('lab');
  admRenderSelectedTests();
  m.style.display = 'flex';
}

function admCloseTestModal(){
  const m = document.getElementById('adm-test-order-modal');
  if(m) m.style.display = 'none';
  const dd = document.getElementById('adm-ot-search-results');
  if(dd) dd.style.display = 'none';
}

function admSetTestType(type){
  const st = window.admTestState;
  st.orderType = type;
  
  const tabLab = document.getElementById('adm-ot-tab-lab');
  const tabImg = document.getElementById('adm-ot-tab-imaging');
  const icon = document.getElementById('adm-ot-icon');
  const sLabel = document.getElementById('adm-ot-search-label');
  const sInput = document.getElementById('adm-ot-search-input');

  if(type === 'imaging'){
    tabImg.style.background = '#7c3aed';
    tabImg.style.color = 'white';
    tabLab.style.background = 'transparent';
    tabLab.style.color = '#475569';
    icon.innerHTML = '<i class="fas fa-x-ray"></i>';
    icon.style.color = '#7c3aed';
    sLabel.textContent = 'Search Imaging / Radiology Examination';
    sInput.placeholder = 'Search X-Ray, Ultrasound, CT Scan, MRI, ECG...';
  } else {
    tabLab.style.background = '#2563eb';
    tabLab.style.color = 'white';
    tabImg.style.background = 'transparent';
    tabImg.style.color = '#475569';
    icon.innerHTML = '<i class="fas fa-flask"></i>';
    icon.style.color = '#2563eb';
    sLabel.textContent = 'Search Laboratory Test';
    sInput.placeholder = 'Type test name (e.g. CBC, Malaria, Blood sugar, Urine...)...';
  }

  sInput.value = '';
  document.getElementById('adm-ot-search-results').style.display = 'none';
}

function admOnTestSearchFocus(){
  const q = document.getElementById('adm-ot-search-input').value.trim();
  admFetchTestSearchResults(q);
}

function admOnTestSearchInput(){
  clearTimeout(window.admTestState.searchTimer);
  window.admTestState.searchTimer = setTimeout(() => {
    const q = document.getElementById('adm-ot-search-input').value.trim();
    admFetchTestSearchResults(q);
  }, 220);
}

async function admFetchTestSearchResults(query){
  const st = window.admTestState;
  const dd = document.getElementById('adm-ot-search-results');
  const spinner = document.getElementById('adm-ot-search-spinner');
  
  spinner.style.display = 'inline-block';
  const apiBase = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php');
  const url = `${apiBase}?endpoint=ward/ward-management&action=orderable_tests&type=${encodeURIComponent(st.orderType)}&visit_id=${st.visitId}&search=${encodeURIComponent(query)}`;

  try {
    const res = await fetch(url);
    const j = await res.json();
    spinner.style.display = 'none';

    if(!j.success || !j.data || !j.data.length){
      dd.innerHTML = '<div style="padding:12px;text-align:center;color:#94a3b8;font-size:12px;">No matching tests found.</div>';
      dd.style.display = 'block';
      return;
    }

    const items = j.data;
    dd.innerHTML = items.map(item => {
      const already = st.selectedTests.some(x => x.id === item.id);
      const prc = parseFloat(item.price || 0);
      return `
        <div onclick="admSelectTestItem(${item.id}, '${wEscModal(item.name).replace(/'/g,"\\'")}', '${wEscModal(item.code||'').replace(/'/g,"\\'")}', '${wEscModal(item.speciality||'').replace(/'/g,"\\'")}', ${prc})"
             style="padding:8px 12px;border-bottom:1px solid #f1f5f9;cursor:${already?'default':'pointer'};display:flex;justify-content:space-between;align-items:center;background:${already?'#f8fafc':'white'};opacity:${already?0.6:1};"
             onmouseover="if(!${already}) this.style.background='#f1f5f9'" onmouseout="if(!${already}) this.style.background='white'">
          <div>
            <div style="font-size:13px;font-weight:600;color:#1e293b;">${wEscModal(item.name)}</div>
            <div style="font-size:11px;color:#64748b;">${wEscModal(item.speciality||'')} ${item.code ? ' · Code: '+wEscModal(item.code) : ''}</div>
          </div>
          <div style="text-align:right;">
            <span style="font-size:12px;font-weight:700;color:#16a34a;">${prc.toLocaleString()} RWF</span>
            ${already ? '<div style="font-size:10px;color:#2563eb;font-weight:600;">Added</div>' : ''}
          </div>
        </div>
      `;
    }).join('');
    dd.style.display = 'block';
  } catch(e) {
    spinner.style.display = 'none';
    dd.innerHTML = '<div style="padding:12px;text-align:center;color:#dc2626;font-size:12px;">Error loading tests</div>';
    dd.style.display = 'block';
  }
}

function admSelectTestItem(id, name, code, speciality, price){
  const st = window.admTestState;
  if(st.selectedTests.some(x => x.id === id)) return;
  st.selectedTests.push({
    id: id,
    name: name,
    code: code,
    speciality: speciality,
    price: price,
    orderType: st.orderType,
    body_part: '',
    notes: ''
  });
  document.getElementById('adm-ot-search-results').style.display = 'none';
  document.getElementById('adm-ot-search-input').value = '';
  admRenderSelectedTests();
}

function admRemoveTestItem(id){
  const st = window.admTestState;
  st.selectedTests = st.selectedTests.filter(x => x.id !== id);
  admRenderSelectedTests();
}

function admUpdateItemBodyPart(id, val){
  const it = window.admTestState.selectedTests.find(x => x.id === id);
  if(it) it.body_part = val;
}

function admRenderSelectedTests(){
  const st = window.admTestState;
  const listEl = document.getElementById('adm-ot-selected-list');
  const emptyEl = document.getElementById('adm-ot-empty-msg');
  const countEl = document.getElementById('adm-ot-count');
  const totalEl = document.getElementById('adm-ot-total-est');

  countEl.textContent = st.selectedTests.length;
  let total = 0;

  if(!st.selectedTests.length){
    emptyEl.style.display = 'block';
    listEl.innerHTML = '';
    totalEl.textContent = '0 RWF';
    return;
  }

  emptyEl.style.display = 'none';
  listEl.innerHTML = st.selectedTests.map(t => {
    total += parseFloat(t.price || 0);
    const isImg = t.orderType === 'imaging';
    return `
      <div style="background:white;border:1px solid #e2e8f0;border-radius:6px;padding:8px 10px;display:flex;align-items:center;justify-content:space-between;gap:8px;">
        <div style="flex:1;">
          <div style="display:flex;align-items:center;gap:6px;">
            <span style="font-size:11px;padding:2px 6px;border-radius:4px;font-weight:600;background:${isImg?'#ede9fe':'#dbeafe'};color:${isImg?'#6d28d9':'#1e40af'};">
              <i class="fas ${isImg?'fa-x-ray':'fa-flask'}"></i> ${isImg?'Imaging':'Lab'}
            </span>
            <span style="font-size:13px;font-weight:600;color:#0f172a;">${wEscModal(t.name)}</span>
          </div>
          ${isImg ? `
            <div style="margin-top:6px;display:flex;align-items:center;gap:6px;">
              <span style="font-size:11px;color:#64748b;">Region / Body part:</span>
              <input type="text" placeholder="e.g. Chest, Abdomen, Knee..." value="${wEscModal(t.body_part||'')}" oninput="admUpdateItemBodyPart(${t.id}, this.value)" style="padding:2px 6px;border:1px solid #cbd5e1;border-radius:4px;font-size:11px;width:180px;">
            </div>
          ` : ''}
        </div>
        <div style="display:flex;align-items:center;gap:12px;">
          <span style="font-size:12px;font-weight:700;color:#16a34a;">${parseFloat(t.price||0).toLocaleString()} RWF</span>
          <button type="button" onclick="admRemoveTestItem(${t.id})" style="border:none;background:#fee2e2;color:#dc2626;width:24px;height:24px;border-radius:4px;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:12px;" title="Remove test">&times;</button>
        </div>
      </div>
    `;
  }).join('');

  totalEl.textContent = total.toLocaleString() + ' RWF';
}

async function admSubmitTestOrder(){
  const st = window.admTestState;
  if(!st.selectedTests.length){
    alert('Please select at least one test or imaging examination to request.');
    return;
  }

  const btn = document.getElementById('adm-ot-submit-btn');
  btn.disabled = true;
  btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';

  const priority = document.getElementById('adm-ot-priority').value || 'routine';
  const orderDate = document.getElementById('adm-ot-date').value || '';
  const notes = document.getElementById('adm-ot-notes').value.trim();

  // Split selected tests by order type if user added both lab and imaging
  const labTests = st.selectedTests.filter(x => x.orderType === 'lab');
  const imgTests = st.selectedTests.filter(x => x.orderType === 'imaging');

  const payloads = [];
  if(labTests.length){
    payloads.push({
      visit_id: st.visitId,
      patient_id: st.patientId,
      assignment_id: st.assignmentId,
      order_type: 'lab',
      priority: priority,
      order_date: orderDate,
      notes: notes,
      tests: labTests.map(t => ({
        service_id: t.id,
        test_name: t.name,
        priority: priority,
        notes: t.notes || ''
      }))
    });
  }
  if(imgTests.length){
    payloads.push({
      visit_id: st.visitId,
      patient_id: st.patientId,
      assignment_id: st.assignmentId,
      order_type: 'imaging',
      priority: priority,
      order_date: orderDate,
      notes: notes,
      tests: imgTests.map(t => ({
        service_id: t.id,
        test_name: t.name,
        priority: priority,
        body_part: t.body_part || '',
        notes: t.notes || ''
      }))
    });
  }

  const apiBase = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php');
  try {
    for(const p of payloads){
      const res = await fetch(`${apiBase}?endpoint=ward/ward-management&action=order_test`, {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(p)
      });
      const j = await res.json();
      if(!j.success){
        throw new Error(j.message || 'Failed to submit test order');
      }
    }

    admCloseTestModal();
    alert('✓ Diagnostic test request successfully submitted!\nOrders have been sent to Laboratory/Radiology and billed to the admission invoice.');

    // Auto-refresh whichever screen called this
    if(typeof admLoadList === 'function') admLoadList();
    if(typeof actLoad === 'function' && window.actState && window.actState.visitId === st.visitId) actLoad();
    if(typeof nsLoadRecent === 'function') nsLoadRecent();
    if(typeof nsLoadSampleOrders === 'function') nsLoadSampleOrders();
    if(typeof nsViewVisit === 'function' && document.getElementById('ns-view-modal')?.style.display === 'flex'){
      nsViewVisit(st.visitId, st.patientName, st.bedInfo);
    }
  } catch(err) {
    alert('Error: ' + err.message);
  } finally {
    btn.disabled = false;
    btn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Request';
  }
}

// Close dropdown when clicking outside
document.addEventListener('click', function(e){
  const dd = document.getElementById('adm-ot-search-results');
  const input = document.getElementById('adm-ot-search-input');
  if(dd && e.target !== dd && !dd.contains(e.target) && e.target !== input){
    dd.style.display = 'none';
  }
});

function wEscModal(s){
  return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}
</script>
