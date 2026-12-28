// Hospital Settings JavaScript
const hsAPI = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=settings/hospital';

function hsPreviewLogo(input){
  if(input.files && input.files[0]){
    const reader = new FileReader();
    reader.onload = function(e){
      window._hsLogoSrc = e.target.result;
      document.getElementById('hs-logo-preview').innerHTML = '<img src="'+e.target.result+'" style="width:100%;height:100%;object-fit:contain;">';
      hsUpdatePreview();
    };
    reader.readAsDataURL(input.files[0]);
  }
}

function hsPreviewWmImage(input){
  if(input.files && input.files[0]){
    const reader = new FileReader();
    reader.onload = function(e){
      document.getElementById('hs-wm-image-preview').innerHTML = '<img src="'+e.target.result+'" style="width:100%;height:100%;object-fit:contain;">';
      hsUpdatePreview();
    };
    reader.readAsDataURL(input.files[0]);
  }
}

function hsPreviewDocLogo(input){
  if(input.files && input.files[0]){
    const reader = new FileReader();
    reader.onload = function(e){
      window._hsDocLogoSrc = e.target.result;
      document.getElementById('hs-doc-logo-preview').innerHTML = '<img src="'+e.target.result+'" style="width:100%;height:100%;object-fit:contain;">';
      hsUpdatePreview();
    };
    reader.readAsDataURL(input.files[0]);
  }
}

function hsToggleWatermarkType(){
  const type = document.getElementById('hs-watermark-type').value;
  const textField = document.getElementById('hs-wm-text-field');
  const colorField = document.getElementById('hs-wm-color-field');
  const imageField = document.getElementById('hs-wm-image-field');
  const fontSizeField = document.getElementById('hs-wm-fontsize-field');
  if(type === 'image'){
    textField.style.display = 'none';
    colorField.style.display = 'none';
    fontSizeField.style.display = 'none';
    imageField.style.display = 'block';
  } else {
    textField.style.display = 'block';
    colorField.style.display = 'block';
    fontSizeField.style.display = 'block';
    imageField.style.display = 'none';
  }
  hsUpdatePreview();
}

async function hsSaveInfo(){
  const data = {
    section: 'hospital_info',
    hospital_name: document.getElementById('hs-name').value.trim(),
    email: document.getElementById('hs-email').value.trim(),
    phone: document.getElementById('hs-phone').value.trim(),
    po_box: document.getElementById('hs-pobox').value.trim(),
    address: document.getElementById('hs-address').value.trim(),
    facility_category: document.getElementById('hs-facility-category').value,
    website_url: document.getElementById('hs-website-url').value.trim()
  };
  if(!data.hospital_name) return alert('Hospital name is required.');
  if(!data.facility_category) return alert('Please select a facility category.');

  // Handle logo upload
  const logoInput = document.getElementById('hs-logo');
  if(logoInput.files && logoInput.files[0]){
    const reader = new FileReader();
    reader.onload = async function(e){
      data.logo = e.target.result;
      await hsSaveData(data);
    };
    reader.readAsDataURL(logoInput.files[0]);
  } else {
    await hsSaveData(data);
  }
}

async function hsSaveDoc(){
  const data = {
    section: 'document_settings',
    header_left: document.getElementById('hs-header-left').value.trim(),
    header_right: document.getElementById('hs-header-right').value.trim(),
    header_line_color: document.getElementById('hs-header-line-color').value,
    header_line_size: document.getElementById('hs-header-line-size').value,
    header_text_color: document.getElementById('hs-header-text-color').value,
    header_font_size: document.getElementById('hs-header-font-size').value,
    footer_left: document.getElementById('hs-footer-left').value.trim(),
    footer_right: document.getElementById('hs-footer-right').value.trim(),
    footer_line_color: document.getElementById('hs-footer-line-color').value,
    footer_line_size: document.getElementById('hs-footer-line-size').value,
    footer_text_color: document.getElementById('hs-footer-text-color').value,
    footer_font_size: document.getElementById('hs-footer-font-size').value,
    watermark_type: document.getElementById('hs-watermark-type').value,
    watermark_text: document.getElementById('hs-watermark-text').value.trim(),
    watermark_color: document.getElementById('hs-watermark-color').value,
    watermark_size: document.getElementById('hs-watermark-size').value,
    watermark_opacity: document.getElementById('hs-watermark-opacity').value,
    watermark_rotation: document.getElementById('hs-watermark-rotation').value,
    watermark_enabled: document.getElementById('hs-watermark-enabled').value
  };

  // Handle watermark image
  const wmImageInput = document.getElementById('hs-watermark-image');
  const docLogoInput = document.getElementById('hs-doc-logo');
  
  let pending = 0;
  let ready = () => { pending--; if(pending<=0){ hsSaveData(data); hsUpdatePreview(); } };
  
  if(docLogoInput.files && docLogoInput.files[0]){
    pending++;
    const r = new FileReader();
    r.onload = function(e){ data.doc_logo = e.target.result; window._hsDocLogoSrc = e.target.result; ready(); };
    r.readAsDataURL(docLogoInput.files[0]);
  }
  if(wmImageInput.files && wmImageInput.files[0]){
    pending++;
    const r = new FileReader();
    r.onload = function(e){ data.watermark_image = e.target.result; ready(); };
    r.readAsDataURL(wmImageInput.files[0]);
  }
  if(pending === 0){
    await hsSaveData(data);
    hsUpdatePreview();
  }
}

async function hsSaveData(data){
  try{
    const r = await fetch(hsAPI, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data)});
    const j = await r.json();
    if(j.success) alert('✓ ' + j.message);
    else alert('Error: ' + j.message);
  }catch(e){
    alert('Failed: ' + e.message);
  }
}

async function hsLoadSettings(){
  try{
    const r = await fetch(hsAPI);
    const j = await r.json();
    if(!j.success) return;
    const d = j.data || {};

    hsZoneLoad(d.hospital_zones);

    // Hospital Info
    if(d.hospital_name) document.getElementById('hs-name').value = d.hospital_name;
    if(d.email) document.getElementById('hs-email').value = d.email;
    if(d.phone) document.getElementById('hs-phone').value = d.phone;
    if(d.po_box) document.getElementById('hs-pobox').value = d.po_box;
    if(d.address) document.getElementById('hs-address').value = d.address;
    if(d.facility_category) document.getElementById('hs-facility-category').value = d.facility_category;
    if(d.website_url) document.getElementById('hs-website-url').value = d.website_url;
    hsZoneLoad(d.hospital_zones);
    if(d.logo) {
      window._hsLogoSrc = d.logo;
      document.getElementById('hs-logo-preview').innerHTML = '<img src="'+d.logo+'" style="width:100%;height:100%;object-fit:contain;">';
    }

    // Document Settings
    if(d.header_left) document.getElementById('hs-header-left').value = d.header_left;
    if(d.header_right) document.getElementById('hs-header-right').value = d.header_right;
    if(d.doc_logo){
      window._hsDocLogoSrc = d.doc_logo;
      document.getElementById('hs-doc-logo-preview').innerHTML = '<img src="'+d.doc_logo+'" style="width:100%;height:100%;object-fit:contain;">';
    }
    if(d.header_right) document.getElementById('hs-header-right').value = d.header_right;
    if(d.header_line_color) document.getElementById('hs-header-line-color').value = d.header_line_color;
    if(d.header_line_size) document.getElementById('hs-header-line-size').value = d.header_line_size;
    if(d.header_text_color) document.getElementById('hs-header-text-color').value = d.header_text_color;
    if(d.header_font_size) document.getElementById('hs-header-font-size').value = d.header_font_size;
    if(d.footer_left) document.getElementById('hs-footer-left').value = d.footer_left;
    if(d.footer_right) document.getElementById('hs-footer-right').value = d.footer_right;
    if(d.footer_line_color) document.getElementById('hs-footer-line-color').value = d.footer_line_color;
    if(d.footer_line_size) document.getElementById('hs-footer-line-size').value = d.footer_line_size;
    if(d.footer_text_color) document.getElementById('hs-footer-text-color').value = d.footer_text_color;
    if(d.footer_font_size) document.getElementById('hs-footer-font-size').value = d.footer_font_size;
    if(d.watermark_text) document.getElementById('hs-watermark-text').value = d.watermark_text;
    if(d.watermark_color) document.getElementById('hs-watermark-color').value = d.watermark_color;
    if(d.watermark_size) document.getElementById('hs-watermark-size').value = d.watermark_size;
    if(d.watermark_opacity) document.getElementById('hs-watermark-opacity').value = d.watermark_opacity;
    if(d.watermark_rotation) document.getElementById('hs-watermark-rotation').value = d.watermark_rotation;
    if(d.watermark_enabled !== undefined) document.getElementById('hs-watermark-enabled').value = d.watermark_enabled;
    if(d.watermark_type) document.getElementById('hs-watermark-type').value = d.watermark_type;
    if(d.watermark_image) document.getElementById('hs-wm-image-preview').innerHTML = '<img src="'+d.watermark_image+'" style="width:100%;height:100%;object-fit:contain;">';
    hsToggleWatermarkType();

    // Delay preview update to ensure all DOM elements (logo img) are ready
    setTimeout(hsUpdatePreview, 100);
  }catch(e){ console.error('Failed to load settings:', e); }
}

function hsUpdatePreview(){
  const hLineColor = document.getElementById('hs-header-line-color').value;
  const hLineSize = document.getElementById('hs-header-line-size').value;
  const hTextColor = document.getElementById('hs-header-text-color').value;
  const hFontSize = document.getElementById('hs-header-font-size').value;
  const fLineColor = document.getElementById('hs-footer-line-color').value;
  const fLineSize = document.getElementById('hs-footer-line-size').value;
  const fTextColor = document.getElementById('hs-footer-text-color').value;
  const fFontSize = document.getElementById('hs-footer-font-size').value;

  // Header
  const hdr = document.getElementById('hs-prev-header');
  hdr.style.borderBottom = hLineSize+'px solid '+hLineColor;
  const hLeft = document.getElementById('hs-prev-header-left');
  hLeft.textContent = document.getElementById('hs-header-left').value || document.getElementById('hs-name').value || 'Hospital Name';
  hLeft.style.color = hTextColor;
  hLeft.style.fontSize = hFontSize+'px';
  const hRight = document.getElementById('hs-prev-header-right');
  hRight.textContent = document.getElementById('hs-header-right').value || 'Date: '+new Date().toISOString().split('T')[0]+' | Ref: DOC-001';
  hRight.style.color = hTextColor;
  hRight.style.fontSize = hFontSize+'px';

  // Logo in header preview
  const logoPreview = document.getElementById('hs-prev-logo');
  if(window._hsDocLogoSrc){
    logoPreview.src = window._hsDocLogoSrc;
    logoPreview.style.display = 'block';
  } else if(window._hsLogoSrc){
    logoPreview.src = window._hsLogoSrc;
    logoPreview.style.display = 'block';
  } else {
    logoPreview.style.display = 'none';
  }

  // Footer
  const ftr = document.getElementById('hs-prev-footer');
  ftr.style.borderTop = fLineSize+'px solid '+fLineColor;
  const fLeft = document.getElementById('hs-prev-footer-left');
  fLeft.textContent = document.getElementById('hs-footer-left').value || 'Address';
  fLeft.style.color = fTextColor;
  fLeft.style.fontSize = fFontSize+'px';
  const fRight = document.getElementById('hs-prev-footer-right');
  fRight.textContent = document.getElementById('hs-footer-right').value || 'Contact & Email';
  fRight.style.color = fTextColor;
  fRight.style.fontSize = fFontSize+'px';

  // Watermark
  const wm = document.getElementById('hs-prev-watermark');
  const wmEnabled = document.getElementById('hs-watermark-enabled').value === '1';
  const wmType = document.getElementById('hs-watermark-type').value;
  wm.style.display = wmEnabled ? 'block' : 'none';
  const wmOpacity = (parseInt(document.getElementById('hs-watermark-opacity').value)||15) / 100;
  const rotation = document.getElementById('hs-watermark-rotation').value || -30;
  wm.style.opacity = wmOpacity;
  wm.style.transform = 'translate(-50%,-50%) rotate('+rotation+'deg)';

  if(wmType === 'image'){
    // Show image watermark
    const imgEl = document.querySelector('#hs-wm-image-preview img');
    if(imgEl){
      wm.innerHTML = '<img src="'+imgEl.src+'" style="width:200px;height:auto;">';
    } else {
      wm.innerHTML = '<i class="fas fa-image" style="font-size:80px;color:#d1d5db;"></i>';
    }
    wm.style.fontSize = '';
    wm.style.color = '';
  } else {
    // Show text watermark
    wm.innerHTML = '';
    wm.textContent = document.getElementById('hs-watermark-text').value || 'WATERMARK';
    const wmColor = document.getElementById('hs-watermark-color').value;
    wm.style.color = wmColor;
    wm.style.fontSize = (document.getElementById('hs-watermark-size').value||60)+'px';
  }
}

// Live preview on input change
document.addEventListener('input', function(e){
  const id = e.target.id || '';
  if(id.startsWith('hs-header-') || id.startsWith('hs-footer-') || id.startsWith('hs-watermark-')){
    hsUpdatePreview();
  }
});
document.addEventListener('change', function(e){
  const id = e.target.id || '';
  if(id.startsWith('hs-header-') || id.startsWith('hs-footer-') || id.startsWith('hs-watermark-')){
    hsUpdatePreview();
  }
});


// ==================== HOSPITAL ZONING ====================
const hsLocAPI = (typeof _apiBase !== 'undefined' ? _apiBase : 'api.php') + '?endpoint=patients/locations';
const hsSel = 'width:100%;padding:8px 10px;border:1px solid var(--gray-200);border-radius:6px;font-size:13px;background:white;';
function hsEsc(s){ return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

async function hsLoc(type, parentId){
  const r = await fetch(hsLocAPI + '&type=' + type + (parentId ? '&parent_id=' + parentId : ''));
  const j = await r.json();
  return j.success ? j.data : [];
}
function hsFill(sel, items, placeholder, value){
  sel.innerHTML = '<option value="">' + placeholder + '</option>' + items.map(i => '<option value="' + i.id + '">' + hsEsc(i.name) + '</option>').join('');
  sel.value = value ? String(value) : '';
  sel.disabled = !items.length;
}

async function hsZoneAdd(z){
  z = z || {};
  const box = document.getElementById('hs-zone-rows');
  const row = document.createElement('div');
  row.className = 'hs-zone-row';
  row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr 1fr 40px;gap:10px;margin-bottom:8px;align-items:center;';
  row.innerHTML = '<select class="hs-z-prov" style="' + hsSel + '"></select><select class="hs-z-dist" style="' + hsSel + '"></select><select class="hs-z-sect" style="' + hsSel + '"></select>' +
    '<button type="button" class="hs-z-del" title="Remove" style="background:none;border:none;color:var(--danger-color);cursor:pointer;font-size:15px;"><i class="fas fa-trash"></i></button>';
  box.appendChild(row);
  const [pv, ds, sc] = row.querySelectorAll('select');
  hsFill(pv, await hsLoc('provinces'), 'Province', z.province_id);
  hsFill(ds, z.province_id ? await hsLoc('districts', z.province_id) : [], 'District', z.district_id);
  hsFill(sc, z.district_id ? await hsLoc('sectors', z.district_id) : [], 'Sector', z.sector_id);
  pv.onchange = async () => { hsFill(ds, pv.value ? await hsLoc('districts', pv.value) : [], 'District'); hsFill(sc, [], 'Sector'); };
  ds.onchange = async () => { hsFill(sc, ds.value ? await hsLoc('sectors', ds.value) : [], 'Sector'); };
  row.querySelector('.hs-z-del').onclick = () => row.remove();
}

async function hsZoneSave(){
  const zones = [];
  for (const row of document.querySelectorAll('.hs-zone-row')) {
    const [pv, ds, sc] = row.querySelectorAll('select');
    if (!pv.value && !ds.value && !sc.value) continue; // blank row
    if (!pv.value || !ds.value || !sc.value) return alert('Each zone needs a province, a district and a sector.');
    const txt = s => s.options[s.selectedIndex].text;
    zones.push({province_id:+pv.value, province:txt(pv), district_id:+ds.value, district:txt(ds), sector_id:+sc.value, sector:txt(sc)});
  }
  if (new Set(zones.map(z => z.sector_id)).size !== zones.length) return alert('The same sector is listed twice.');
  await hsSaveData({section: 'hospital_zoning', hospital_zones: JSON.stringify(zones)});
}

async function hsZoneLoad(raw){
  document.getElementById('hs-zone-rows').innerHTML = '';
  let zones = [];
  try { zones = JSON.parse(raw || '[]') || []; } catch (e) {}
  for (const z of zones) await hsZoneAdd(z);
  if (!zones.length) await hsZoneAdd();
}


hsLoadSettings();

// ---- Database restore (admin) ----
const hsPost = async (url, body) => {
  const r = await fetch(url, {method:'POST', body});
  const j = await r.json().catch(()=>({success:false,message:'Server error ('+r.status+')'}));
  if(!j.success) throw new Error(j.message || 'Failed');
  return j;
};

// Modal: pick file -> upload + analyze (this month's empty days) -> confirm restore
function hsRestoreOpen(){
  const esc = hsEsc;
  const m = document.createElement('div');
  m.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:10000;display:flex;align-items:center;justify-content:center;';
  m.innerHTML = '<div style="background:white;border-radius:12px;width:min(640px,94vw);max-height:86vh;display:flex;flex-direction:column;box-shadow:0 20px 50px rgba(0,0,0,.3);">'
    + '<div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);font-weight:600;font-size:16px;">Restore from backup</div>'
    + '<div style="padding:16px 20px;overflow:auto;font-size:13px;">'
    + '<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;"><label style="font-weight:600;">Month</label><input id="hs-restore-month" type="month" value="'+new Date().toISOString().slice(0,7)+'" style="padding:6px 8px;border:1px solid var(--gray-200);border-radius:6px;font-size:12px;">'
    + '<input id="hs-restore-file" type="file" accept=".sql,.zip" style="font-size:12px;"></div>'
    + '<div id="hs-restore-status" style="margin-top:10px;color:var(--gray-600);">Pick the month, then choose the backup (.sql or .zip). It is checked against that month before anything is restored.</div>'
    + '<div id="hs-restore-gaps"></div></div>'
    + '<div style="padding:12px 20px;border-top:1px solid var(--gray-200);text-align:right;display:flex;gap:10px;justify-content:flex-end;">'
    + '<button id="hs-restore-cancel" style="padding:8px 20px;background:var(--gray-100);border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;">Cancel</button>'
    + '<button id="hs-preview-btn" disabled style="padding:8px 20px;background:var(--primary-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;opacity:.5;">Preview</button>'
    + '<button id="hs-restore-btn" disabled style="padding:8px 20px;background:var(--warning-color);color:white;border:none;border-radius:8px;font-weight:600;cursor:pointer;opacity:.5;">Restore missing data</button></div></div>';
  document.body.appendChild(m);
  const file = m.querySelector('#hs-restore-file'), st = m.querySelector('#hs-restore-status'), gp = m.querySelector('#hs-restore-gaps'), btn = m.querySelector('#hs-restore-btn'), mo = m.querySelector('#hs-restore-month'), pv = m.querySelector('#hs-preview-btn');
  let gaps = [];
  const setBtn = (b, on) => { b.disabled = !on; b.style.opacity = on ? 1 : .5; };
  const busy = on => { setBtn(pv, !on && gaps.length); setBtn(btn, !on && gaps.length); file.disabled = on; };
  m.querySelector('#hs-restore-cancel').onclick = () => m.remove();

  let uploaded = false;
  const analyze = async () => {
    const f = file.files[0];
    gp.innerHTML = ''; gaps = [];
    if(!f || !mo.value) return busy(false); // no file yet: keep the file picker enabled
    busy(true);
    try {
      if(!uploaded){
        const CH = 4*1024*1024, n = Math.ceil(f.size/CH);
        for(let i=0;i<n;i++){
          st.textContent = 'Uploading '+Math.round(100*i/n)+'%...';
          await hsPost('db_backup.php?action=chunk&i='+i, f.slice(i*CH,(i+1)*CH));
        }
        uploaded = true;
      }
      st.textContent = 'Checking the month for missing data...';
      const a = await hsPost('db_backup.php?action=analyze&month='+encodeURIComponent(mo.value));
      st.innerHTML = '<b>'+esc(a.month)+'</b>: ' + (a.gaps.length ? 'the system has no data between these times (gaps of 12 hours or more).' : 'no gaps, nothing missing.');
      if(a.gaps.length) gp.innerHTML = '<table style="width:100%;margin-top:10px;border-collapse:collapse;"><tr style="text-align:left;background:var(--gray-50);"><th style="padding:6px;">From</th><th>To</th><th>Duration</th><th>Rows in backup</th></tr>'
        + a.gaps.map(g=>'<tr style="border-top:1px solid var(--gray-200);"><td style="padding:6px;">'+esc(g.from)+'</td><td>'+esc(g.to)+'</td><td>'+esc(g.duration)+'</td><td style="'+(g.file_rows?'color:#059669;font-weight:600;':'color:#d97706;')+'">'+(g.file_rows||'none in this file')+'</td></tr>').join('') + '</table>'
        + '<p style="margin-top:10px;font-size:12px;color:var(--gray-500);"><b>Rows in backup</b> = records in the file you uploaded that are dated inside that gap, so restoring can fill it. <b style="color:#d97706;">none in this file</b> = the file has nothing for that period, so restoring it will not recover those times. You need a backup that covers them.</p>';
      gaps = a.gaps; busy(false);
    } catch(e){ st.textContent = 'Error: '+e.message; busy(false); }
  };
  file.onchange = () => { uploaded = false; analyze(); };
  mo.onchange = analyze; // same uploaded file, other month

  const run = async dry => {
    busy(true);
    try {
      st.textContent = dry ? 'Previewing (nothing is written)...' : 'Creating safety backup, then restoring... this can take a few minutes.';
      const j = await hsPost('db_backup.php?action=remap', JSON.stringify({gaps, dry}));
      busy(false);
      if(dry){ hsShowRestoreResult(j, m.querySelector('#hs-restore-gaps')); st.textContent = 'Preview done. Nothing was changed. Check the table, then click Restore.'; }
      else { m.remove(); hsShowRestoreResult(j); }
    } catch(e){ st.textContent = 'Error: '+e.message; busy(false); }
  };
  pv.onclick = () => run(true);
  btn.onclick = () => { if(confirm('Restore the missing data from "'+file.files[0].name+'"? Rows already in the system are not changed. A safety backup is made first.')) run(false); };
}

function hsShowRestoreResult(j, into){
  const esc = hsEsc;
  const T = j.tables, sum = k => T.reduce((a,t)=>a+t[k],0);
  const html = '<p style="margin-top:10px;"><b>'+(j.dry?'Preview':'Restored')+':</b> '+sum('window')+' rows in the gaps &middot; <b style="color:#059669;">'+sum('inserted')+'</b> '+(j.dry?'to add':'added')+' ('+sum('new_id')+' with a new id, '+sum('renumbered')+' renumbered with -R) &middot; '+sum('present')+' already there &middot; '+sum('matched')+' matched to existing records &middot; <b style="color:'+(sum('failed')?'#dc2626':'#059669')+';">'+sum('failed')+' failed</b></p>'
    + (j.safety ? '<p style="color:var(--gray-500);">Safety backup: '+esc(j.safety)+'. Changed ids: '+esc(j.map_file||'')+' (both in the backups folder on the server)</p>' : '')
    + '<table style="width:100%;margin-top:8px;border-collapse:collapse;font-size:12px;"><tr style="text-align:left;background:var(--gray-50);"><th style="padding:5px;">Table</th><th>In gap</th><th>Already there</th><th>Matched</th><th>Add</th><th>New id</th><th>Failed</th></tr>'
    + T.map(t=>'<tr style="border-top:1px solid var(--gray-200);"><td style="padding:5px;">'+esc(t.table)+'</td><td>'+t.window+'</td><td>'+t.present+'</td><td>'+t.matched+'</td><td>'+t.inserted+'</td><td>'+t.new_id+'</td><td style="color:'+(t.failed?'#dc2626':'inherit')+';">'+t.failed+'</td></tr>').join('') + '</table>'
    + (j.errors.length ? '<p style="margin-top:8px;color:#dc2626;font-size:12px;">'+j.errors.slice(0,5).map(esc).join('<br>')+'</p>' : '');
  if(into){ into.insertAdjacentHTML('beforeend', html); return; }
  const m = document.createElement('div');
  m.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:10000;display:flex;align-items:center;justify-content:center;';
  m.innerHTML = '<div style="background:white;border-radius:12px;width:min(820px,94vw);max-height:86vh;display:flex;flex-direction:column;box-shadow:0 20px 50px rgba(0,0,0,.3);"><div style="padding:16px 20px;border-bottom:1px solid var(--gray-200);font-weight:600;font-size:16px;">Restore result</div><div style="padding:16px 20px;overflow:auto;font-size:13px;">'+html+'</div><div style="padding:12px 20px;border-top:1px solid var(--gray-200);text-align:right;"><button style="padding:8px 20px;background:var(--primary-color);color:white;border:none;border-radius:8px;cursor:pointer;">Close</button></div></div>';
  m.querySelector('button').onclick = () => m.remove();
  document.body.appendChild(m);
}
