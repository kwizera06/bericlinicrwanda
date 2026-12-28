// js/beri-employee.js — receptionist marks a visit as "BERI employee" (Open Visit list and Visit Closure, any date).
// With another insurer, BERI insurance pays the co-pay of the covered items and 85% of the items that insurer does not cover.
async function beriMark(visitId, on, who, done){
  if(!confirm(on
    ? 'Mark '+who+' as a BERI employee?\n\n- Used another insurance: the part it leaves is covered by BERI, the employee does not pay it.\n- Items that insurance does not cover: BERI pays 85%, the employee 15%.\n- Used BERI insurance: BERI pays 85%, the employee 15%.\n\nThe mark is kept for the next visits.'
    : 'Remove the BERI employee mark from '+who+'?\n\nThe patient is charged the normal share again.')) return;
  let j;
  try{
    j=await (await fetch((window.appBasePath ?? location.pathname.substring(0,location.pathname.lastIndexOf('/')))+'/api.php?endpoint=patients/visits&id='+visitId,{method:'PUT',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'set_beri_employee',beri_employee:on?1:0})})).json();
  }catch(e){ alert('Request failed: '+e.message); return; }
  if(!j.success){ alert(j.message||'Could not save'); return; }
  const n=v=>Math.round(+v||0).toLocaleString()+' RWF', d=j.data||{}, m=[j.message+'.'];
  if(on) m.push(+d.covered>0?'Covered by BERI: '+n(d.covered):'Nothing to cover on this visit yet (the visit has no bill under another insurance).');
  m.push(+d.due>0?'Still to pay by the patient: '+n(d.due):'Nothing left to pay.');
  if(+d.refund>0) m.push('Already paid too much: '+n(d.refund)+'. Give it back from Invoicing ("Give money back").');
  alert(m.join('\n'));
  done();
}
