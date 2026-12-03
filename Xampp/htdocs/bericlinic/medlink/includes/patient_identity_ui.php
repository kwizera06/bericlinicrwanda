<?php // includes/patient_identity_ui.php — Patient / Region / Country / Identification fields for registration and Edit patient. Same ID rules as patient_identity.php. ?>
<style>
.ptid-opt{display:inline-flex;align-items:center;gap:8px;padding:10px 16px;border:1px solid var(--gray-200);border-radius:8px;cursor:pointer;font-size:13px;font-weight:500;background:white;}
.ptid-opt.on{border-color:var(--primary-color);background:#eff6ff;color:var(--primary-color);}
</style>
<script>
const PTID_EAST_AFRICA = ['Burundi','Democratic Republic of the Congo','Kenya','Rwanda','Somalia','South Sudan','Tanzania','Uganda'];
const PTID_AFRICA = `Algeria|Angola|Benin|Botswana|Burkina Faso|Burundi|Cabo Verde|Cameroon|Central African Republic|Chad|Comoros|Congo|Côte d'Ivoire|Democratic Republic of the Congo|Djibouti|Egypt|Equatorial Guinea|Eritrea|Eswatini|Ethiopia|Gabon|Gambia|Ghana|Guinea|Guinea-Bissau|Kenya|Lesotho|Liberia|Libya|Madagascar|Malawi|Mali|Mauritania|Mauritius|Morocco|Mozambique|Namibia|Niger|Nigeria|Rwanda|São Tomé and Príncipe|Senegal|Seychelles|Sierra Leone|Somalia|South Africa|South Sudan|Sudan|Tanzania|Togo|Tunisia|Uganda|Zambia|Zimbabwe`.split('|');
const PTID_ALL = `Afghanistan|Albania|Algeria|Andorra|Angola|Antigua and Barbuda|Argentina|Armenia|Australia|Austria|Azerbaijan|Bahamas|Bahrain|Bangladesh|Barbados|Belarus|Belgium|Belize|Benin|Bhutan|Bolivia|Bosnia and Herzegovina|Botswana|Brazil|Brunei|Bulgaria|Burkina Faso|Burundi|Cabo Verde|Cambodia|Cameroon|Canada|Central African Republic|Chad|Chile|China|Colombia|Comoros|Congo|Costa Rica|Côte d'Ivoire|Croatia|Cuba|Cyprus|Czechia|Democratic Republic of the Congo|Denmark|Djibouti|Dominica|Dominican Republic|Ecuador|Egypt|El Salvador|Equatorial Guinea|Eritrea|Estonia|Eswatini|Ethiopia|Fiji|Finland|France|Gabon|Gambia|Georgia|Germany|Ghana|Greece|Grenada|Guatemala|Guinea|Guinea-Bissau|Guyana|Haiti|Honduras|Hungary|Iceland|India|Indonesia|Iran|Iraq|Ireland|Israel|Italy|Jamaica|Japan|Jordan|Kazakhstan|Kenya|Kiribati|Kuwait|Kyrgyzstan|Laos|Latvia|Lebanon|Lesotho|Liberia|Libya|Liechtenstein|Lithuania|Luxembourg|Madagascar|Malawi|Malaysia|Maldives|Mali|Malta|Marshall Islands|Mauritania|Mauritius|Mexico|Micronesia|Moldova|Monaco|Mongolia|Montenegro|Morocco|Mozambique|Myanmar|Namibia|Nauru|Nepal|Netherlands|New Zealand|Nicaragua|Niger|Nigeria|North Korea|North Macedonia|Norway|Oman|Pakistan|Palau|Palestine|Panama|Papua New Guinea|Paraguay|Peru|Philippines|Poland|Portugal|Qatar|Romania|Russia|Saint Kitts and Nevis|Saint Lucia|Saint Vincent and the Grenadines|Samoa|San Marino|São Tomé and Príncipe|Saudi Arabia|Senegal|Serbia|Seychelles|Sierra Leone|Singapore|Slovakia|Slovenia|Solomon Islands|Somalia|South Africa|South Korea|South Sudan|Spain|Sri Lanka|Sudan|Suriname|Sweden|Switzerland|Syria|Taiwan|Tajikistan|Tanzania|Thailand|Timor-Leste|Togo|Tonga|Trinidad and Tobago|Tunisia|Türkiye|Turkmenistan|Tuvalu|Uganda|Ukraine|United Arab Emirates|United Kingdom|United States|Uruguay|Uzbekistan|Vanuatu|Vatican City|Venezuela|Vietnam|Yemen|Zambia|Zimbabwe`.split('|');
const PTID_REASONS = ['Child under 16','Forgot / lost ID','Emergency / unconscious patient','Other'];

// Countries a foreigner of the region may pick (never Rwanda)
function ptIdCountries(region){
  const list = region==='east_africa' ? PTID_EAST_AFRICA
    : region==='africa' ? PTID_AFRICA.filter(c=>!PTID_EAST_AFRICA.includes(c))
    : region==='world' ? PTID_ALL.filter(c=>!PTID_AFRICA.includes(c)) : [];
  return list.filter(c=>c!=='Rwanda');
}

// Builds the fields inside #<p>-identity (a display:contents wrapper in the form grid)
function ptIdentity(p){
  const root = document.getElementById(p+'-identity');
  const lbl = 'display:block;font-size:13px;font-weight:500;color:var(--gray-700);margin-bottom:4px;';
  const inp = 'width:100%;padding:10px 14px;border:1px solid var(--gray-200);border-radius:8px;font-size:14px;background:white;box-sizing:border-box;';
  const req = '<span style="color:var(--danger-color);">*</span>';
  root.innerHTML = `
    <div><label style="${lbl}">Patient ${req}</label>
      <select id="${p}-origin" style="${inp}"><option value="rwanda">Rwanda</option><option value="foreigner">Foreigner</option></select></div>
    <div id="${p}-region-wrap" style="display:none;"><label style="${lbl}">Region (sets the price list when not insured) ${req}</label>
      <select id="${p}-tariff_category" style="${inp}"><option value="">Select region…</option><option value="east_africa">East Africa</option><option value="africa">Africa</option><option value="world">Rest of the World</option></select></div>
    <div id="${p}-country-wrap" style="display:none;"><label style="${lbl}">Country ${req}</label>
      <input id="${p}-country" type="text" list="${p}-country-list" autocomplete="off" style="${inp}"><datalist id="${p}-country-list"></datalist></div>
    <div style="grid-column:1/-1;">
      <label style="${lbl}">Identification ${req} <span style="font-weight:400;color:var(--gray-500);">— does the patient have an ID?</span></label>
      <div style="display:flex;gap:12px;flex-wrap:wrap;">
        <label class="ptid-opt"><input type="radio" name="${p}-id_type" value="national_id"><i class="fas fa-id-card"></i> National ID</label>
        <label class="ptid-opt"><input type="radio" name="${p}-id_type" value="passport"><i class="fas fa-passport"></i> Passport</label>
        <label class="ptid-opt"><input type="radio" name="${p}-id_type" value="none"><i class="fas fa-user-slash"></i> No ID</label>
      </div>
      <div style="max-width:620px;margin-top:10px;">
        <input id="${p}-national_id" type="text" autocomplete="off" style="${inp}display:none;font-family:monospace;">
        <select id="${p}-no_id_reason" style="${inp}display:none;"><option value="">Reason (optional)</option>${PTID_REASONS.map(r=>`<option>${r}</option>`).join('')}</select>
        <div id="${p}-id-hint" style="margin-top:4px;font-size:12px;color:var(--gray-500);"></div>
      </div>
    </div>`;

  const $ = k => document.getElementById(p+'-'+k);
  const radios = [...root.querySelectorAll('input[type=radio]')];
  const type = () => (radios.find(r=>r.checked)||{}).value || '';
  let orig = null; // the saved patient while editing

  function showOrigin(){
    const foreign = $('origin').value==='foreigner';
    $('region-wrap').style.display = foreign?'block':'none';
    $('country-wrap').style.display = foreign?'block':'none';
    const region = foreign ? $('tariff_category').value : '';
    $('country').disabled = foreign && !region;
    $('country').placeholder = region ? 'Select or search country…' : 'Select region first';
    $('country-list').innerHTML = ptIdCountries(region).map(c=>`<option value="${c}"></option>`).join('');
  }
  function hint(){
    const t = type(), n = $('national_id').value.length;
    $('id-hint').textContent = t==='national_id' ? n+' / 16 digits' : t==='none' ? 'You can continue without an ID. Add it later from Edit patient.' : '';
  }
  function showType(){
    const t = type();
    radios.forEach(r=>r.parentElement.classList.toggle('on', r.checked));
    const num = $('national_id');
    num.style.display = (t==='national_id'||t==='passport')?'block':'none';
    num.placeholder = t==='passport' ? 'Passport number (6-9 letters/digits)' : '16-digit National ID';
    $('no_id_reason').style.display = t==='none'?'block':'none';
    hint();
  }
  $('origin').addEventListener('change', ()=>{ $('tariff_category').value=''; $('country').value=''; showOrigin(); });
  $('tariff_category').addEventListener('change', ()=>{ $('country').value=''; showOrigin(); });
  radios.forEach(r=>r.addEventListener('change', ()=>{ $('national_id').value = orig && type()===orig.type ? orig.number : ''; showType(); if(type()!=='none') $('national_id').focus(); }));
  $('national_id').addEventListener('input', e=>{
    const v = e.target.value;
    e.target.value = type()==='national_id' ? v.replace(/\D/g,'').slice(0,16) : v.toUpperCase().replace(/[^A-Z0-9]/g,'').slice(0,9);
    hint();
  });

  return {
    reset(){
      orig = null;
      $('origin').value='rwanda'; $('tariff_category').value=''; $('country').value='';
      radios.forEach(r=>r.checked=false); $('national_id').value=''; $('no_id_reason').value='';
      showOrigin(); showType();
    },
    load(pt){
      const region = pt.tariff_category && pt.tariff_category!=='rwanda' ? pt.tariff_category : '';
      const num = String(pt.national_id||'').trim();
      const missing = !num || ptIsMissingNid(num);
      const t = pt.id_type || (missing ? 'none' : (/^\d{16}$/.test(num) ? 'national_id' : 'passport'));
      orig = {type:t, number:t==='none'?'':num, gender:pt.gender, dob:pt.date_of_birth, region, country:pt.country||''};
      $('origin').value = region?'foreigner':'rwanda'; $('tariff_category').value = region; $('country').value = region?orig.country:'';
      radios.forEach(r=>r.checked = r.value===t);
      $('national_id').value = orig.number; $('no_id_reason').value = pt.no_id_reason||'';
      showOrigin(); showType();
    },
    values(){
      const foreign = $('origin').value==='foreigner', t = type();
      return {
        tariff_category: foreign ? $('tariff_category').value : 'rwanda',
        country: foreign ? $('country').value.trim() : '',
        id_type: t,
        national_id: t==='none' ? '' : $('national_id').value.trim(),
        no_id_reason: t==='none' ? $('no_id_reason').value : ''
      };
    },
    // null when valid, otherwise {msg, el}
    error(gender, dob){
      const v = this.values(), bad = (msg, el) => ({msg, el});
      if($('origin').value==='foreigner'){
        if(!v.tariff_category) return bad('Please select a region.', $('tariff_category'));
        const saved = orig && orig.region===v.tariff_category && orig.country && orig.country===v.country;
        if(!saved && !ptIdCountries(v.tariff_category).includes(v.country)) return bad('Please select a country from the list of the chosen region.', $('country'));
      }
      if(!v.id_type) return bad('Please choose National ID, Passport or No ID.', radios[0]);
      if(v.id_type==='none') return null;
      const n = v.national_id, el = $('national_id');
      if(orig && v.id_type===orig.type && n===orig.number && (v.id_type!=='national_id' || (gender===orig.gender && dob===orig.dob))) return null;
      if(v.id_type==='passport') return /^[A-Z0-9]{6,9}$/i.test(n) ? null : bad('Passport number must be 6 to 9 letters or digits.', el);
      if(!/^\d{16}$/.test(n)) return bad('National ID must be exactly 16 digits.', el);
      if(!/^[12]/.test(n)) return bad('National ID must start with 1 or 2.', el);
      if(!dob) return bad('Enter the Date of Birth to check the National ID.', el);
      if(!gender) return bad('Select the Gender to check the National ID.', el);
      if(n.slice(1,5)!==dob.slice(0,4)) return bad('National ID does not match the birth year (digits 2-5 must be '+dob.slice(0,4)+').', el);
      const d = {male:'8', female:'7'}[gender];
      if(d && n[5]!==d) return bad('National ID does not match the gender (6th digit must be '+d+' for '+gender+').', el);
      return null;
    }
  };
}
</script>
