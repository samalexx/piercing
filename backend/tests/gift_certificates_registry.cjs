// Isolated tests for the actual registry helpers (no browser, network or database).
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = {window:{addEventListener(){}},document:{addEventListener(){}}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../frontend/app/js/certificates.js'),'utf8'),context);
const registry=context.Certificates;
const row=(id,status,extra={})=>({id,status,recipient:null,issued_at:'2026-12-01 10:00:00',
    amount:'3000.00',code_suffix:'ABCD',reserved_amount:'0.00',available_amount:status==='issued'?'3000.00':'0.00',
    reconciliation_required:false,...extra});
const rows=[
    row(1,'issued',{recipient:'Алёна Иванова',issued_at:'2026-12-01 10:00:00',amount:'5000.00'}),
    row(2,'issued',{recipient:'Другой получатель',code_suffix:'7B2A',reserved_amount:'2000.00',available_amount:'0.00',issued_at:'2026-12-25 10:00:00'}),
    row(3,'redeemed',{recipient:'Алёна Петрова',code_suffix:'ABCD',issued_at:'2026-12-25 10:00:01',amount:'3000.50'}),
    row(4,'expired',{code_suffix:'FF12',reserved_amount:'1000.00',issued_at:'2026-08-31 23:59:59',amount:'1000.25'}),
    row(5,'issued',{code_suffix:'ABCD',available_amount:'0.00',reserved_amount:'1000.00',reconciliation_required:true,amount:'2000.00'}),
    row(6,'redeemed',{code_suffix:'BEEF',reconciliation_required:true,amount:'3000.50'})
];
const filters=(extra={})=>({from:'',to:'',min:'',max:'',reserve:'all',sort:'newest',invalid:false,...extra});
const ids=items=>Array.from(items,r=>r.id);
const select=(query='',f=filters(),exactId=null)=>rows.filter(r=>registry.registrySearchMatch(r,query,exactId)&&registry.registryFilterMatch(r,f));
let checks=0;
function check(label,fn){fn();checks++;console.log('PASS: '+label);}
check('Authoritative status groups, all records counted',()=>{
    assert.deepEqual(JSON.parse(JSON.stringify(registry.registryCounts(rows))),{issued:3,redeemed:2,expired:1});
});
check('Reserved and reconciliation badges never look available',()=>{
    assert.equal(registry.registryBadge(rows[0]),'issued');
    assert.equal(registry.registryBadge(rows[1]),'reserved');
    assert.equal(registry.registryBadge(rows[3]),'expired');
    assert.equal(registry.registryBadge(rows[4]),'reconcile');
    assert.equal(registry.registryBadge(rows[5]),'reconcile');
});
check('Case-insensitive recipient and ё/е across categories',()=>assert.deepEqual(ids(select('  АЛЕНА ')),[1,3]));
check('ID input #, №, bare numeric',()=>{
    assert.deepEqual(ids(select('#2')),[2]);assert.deepEqual(ids(select('№ 3')),[3]);
    assert.deepEqual(ids(select('6')),[6]);
});
check('Search by suffix, including collisions, across categories',()=>{
    assert.deepEqual(ids(select('…abcd')),[1,3,5]);assert.deepEqual(ids(select('7b2a')),[2]);
});
check('Full code never falls back to suffix matching',()=>{
    const full='0123456789ABCDEF123456789012ABCD';
    assert.equal(registry.normalizeManualCode(full),full);
    assert.deepEqual(ids(select(full)),[]);
    assert.deepEqual(ids(select(full,filters(),3)),[3]);
});
check('Date range inclusive bounds and timestamps',()=>assert.deepEqual(ids(select('',filters({from:'2026-12-25',to:'2026-12-25'}))),[2,3]));
check('Exact nominal cents and both bounds',()=>assert.deepEqual(ids(select('',filters({min:'3000.50',max:'3000.50'}))),[3,6]));
check('Availability: free excludes reserve, expired, used and reconciliation',()=>assert.deepEqual(ids(select('',filters({reserve:'free'}))),[1]));
check('Reservation filter includes expired and conflict for reconciliation',()=>assert.deepEqual(ids(select('',filters({reserve:'reserved'}))),[2,4,5]));
check('Reconciliation filter includes effective status used',()=>assert.deepEqual(ids(select('',filters({reserve:'reconcile'}))),[5,6]));
check('Combined query and date and nominal',()=>assert.deepEqual(ids(select('алена',filters({from:'2026-12-20',min:'3000',max:'4000'}))),[3]));
check('Filter validity, including reversed ranges',()=>{
    assert.equal(registry.registryFilterError(filters()),'');
    assert(registry.registryFilterError(filters({from:'2026-12-25',to:'2026-12-01'})));
    assert(registry.registryFilterError(filters({min:'5000',max:'3000'})));
    assert(registry.registryFilterError(filters({invalid:true})));
    assert(registry.registryFilterError(filters({min:'-1'})));
});
check('Sorting chronological and nominal, stable and input unchanged',()=>{
    assert.deepEqual(ids(registry.registryOrder(rows,'newest')).slice(0,2),[3,2]);
    assert.equal(registry.registryOrder(rows,'oldest')[0].id,4);
    assert.equal(registry.registryOrder(rows,'high')[0].id,1);
    assert.equal(registry.registryOrder(rows,'low')[0].id,4);
    assert.deepEqual(ids(rows),[1,2,3,4,5,6]);
});
check('Search covers rows after the visible first 20',()=>{
    const many=Array.from({length:31},(_,i)=>row(i+100,'issued',{recipient:'Fixture '+i}));
    const matches=many.filter(r=>registry.registrySearchMatch(r,'Fixture 30',null));
    assert.deepEqual(ids(matches),[130]);
});
console.log('Registry unit checks: '+checks+' passed.');
