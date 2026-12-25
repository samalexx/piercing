// Isolated gift badge contract for actual Studio rendering and payment text.
// No network or database.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const root=path.join(__dirname,'../../frontend/app/js');
const context={
    window:{},
    App:{escapeHtml:v=>String(v??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'),icons:{edit:'EDIT',delete:'DELETE'}},
    ws_globals:{formatMoney:v=>Number(v).toLocaleString('ru-RU')+' ₽'},
};
const Studio=vm.runInNewContext(fs.readFileSync(path.join(root,'payments.js'),'utf8')+'\n'+fs.readFileSync(path.join(root,'studio.js'),'utf8')+'\nStudio;',context);
const ordinary={id:1,status:'active',client_name:'Synthetic',record_time:'12:00:00',items:[{piercing_type_name:'Piercing',quantity:1}],
    total_price:'4000.00',prepayment:'500.00',prepayment_method:'cash',payment_method:null,second_payment_amount:'0.00',
    gift_certificate_state:null,gift_certificate_covered_amount:'0.00'};
const reserved={...ordinary,id:2,gift_certificate_state:'reserved',gift_certificate_status:'issued',gift_certificate_covered_amount:'3000.00'};
const spent={...reserved,id:3,status:'completed',gift_certificate_state:'spent',gift_certificate_status:'redeemed',payment_method:'transfer'};
const released={...reserved,id:4,status:'cancelled',gift_certificate_state:'released',gift_certificate_covered_amount:'0.00'};
let count=0;
function check(name,fn){fn();count++;console.log('PASS: '+name);}
check('Ordinary visit and advance do not show gift marker',()=>{
    assert.equal(Studio.certificateBadge(ordinary),'');
    assert(!Studio.appointment(ordinary).includes('record-gift-badge'));
    assert(Studio.appointment(ordinary).includes('Аванс'));
});
check('Actual reserved certificate with top-up is marked separately',()=>{
    const badge=Studio.certificateBadge(reserved), html=Studio.appointment(reserved);
    assert(badge.includes('По сертификату'));
    assert(badge.includes('aria-hidden="true"'));
    assert(html.includes('appointment--gift') && html.includes('client-status--active'));
    assert(html.includes('Аванс') && html.includes('К оплате'));
});
check('Whole price paid by certificate has the same marker',()=>{
    const full={...reserved,total_price:'3000.00',prepayment:'0.00',gift_certificate_covered_amount:'3000.00'};
    assert(Studio.appointment(full).includes('record-gift-badge--gift'));
    assert(Studio.appointment(full).includes('Доплата не требуется'));
});
check('Completed spent certificate keeps gift marker and completed status',()=>{
    const html=Studio.appointment(spent);
    assert(html.includes('По сертификату')&&html.includes('client-status--completed')&&html.includes('appointment--gift'));
    assert(!html.includes('title="Удалить"'));
});
check('Released cancellation is neutral, never falsely marked as paid',()=>{
    const html=Studio.appointment(released),badge=Studio.certificateBadge(released);
    assert(badge.includes('record-gift-badge--released')&&badge.includes('Резерв снят'));
    assert(!badge.includes('По сертификату'));
    assert(!html.includes('appointment--gift') && html.includes('client-status--cancelled'));
});
check('Expired and reconciliation markers disclose the problem separately',()=>{
    assert(Studio.certificateBadge({...reserved,gift_certificate_status:'expired'}).includes('Сертификат просрочен'));
    assert(Studio.certificateBadge({...reserved,gift_certificate_reconciliation_required:true}).includes('Сертификат: сверка'));
    assert(Studio.certificateBadge({...reserved,status:'cancelled'}).includes('Сертификат: сверка'));
});
check('Do not infer payment type from a nonzero amount alone',()=>{
    assert.equal(Studio.certificateBadge({...ordinary,gift_certificate_covered_amount:1000}),'');
    assert.equal(Studio.certificateBadge({...reserved,gift_certificate_covered_amount:0}),'');
    assert.equal(Studio.certificateBadge({...ordinary,total_price:'0.00'}),'');
});
console.log(count+' gift badge tests passed.');
