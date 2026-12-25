<?php
// Local real-MySQL lifecycle test. Every fixture is a TEMPORARY shadow on one connection.
use App\Api\V1\Controller\{DashboardController, GiftCertificateController, RecordController};
use App\Config\Database;
use App\Auth\GiftCertificateToken;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') exit;
$host = getenv('DB_HOST') ?: 'db';
$expected = getenv('GIFT_TEST_LOCAL_DB_IP');
if (!$expected || !in_array($host,['db','piercing-db'],true)
    || (getenv('DB_PORT') ?: '3306') !== '3306'
    || (getenv('DB_NAME') ?: 'piercing_db') !== 'piercing_db'
    || gethostbyname($host) !== $expected) throw new RuntimeException('Run only against verified local compose DB');
require __DIR__.'/../lib/vendor/autoload.php';
require __DIR__.'/../inc/php/function.php';
$db=Database::connect();
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='piercing_db') throw new RuntimeException('Wrong schema');
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$metadata=function() use($db){
 return hash('sha256',json_encode([
    $db->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(),
    $db->query('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION')->fetchAll(),
    $db->query('SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX')->fetchAll(),
    $db->query('SELECT TABLE_NAME,CONSTRAINT_NAME,CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,CONSTRAINT_NAME')->fetchAll(),
 ]));
};
$before=$metadata();
$tables=['records','record_items','piercing_types','pricing_periods','platforms','master_expenses','gift_certificates','gift_certificate_allocations'];
foreach($tables as $table){
    $ddl=$db->query("SHOW CREATE TABLE $table")->fetchColumn(1);
    // Copy schema only, omit FK and named CHECK constraints (not live rows).
    $ddl=preg_replace("/,\\s*CONSTRAINT [^\n,]+/","",$ddl);
    $ddl=preg_replace("/,\\s*CONSTRAINT [^\n]*CHECK[^\n]*/","",$ddl);
    if ($table==='gift_certificate_allocations') {
        $ddl="CREATE TABLE gift_certificate_allocations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, gift_certificate_id INT UNSIGNED NOT NULL,
        record_id INT NULL UNIQUE, record_ref INT NULL, source ENUM('visit','manual') NOT NULL,
        request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
        amount DECIMAL(10,2) NOT NULL, state ENUM('reserved','spent','released') NOT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        created_by INT NOT NULL, spent_at DATETIME NULL, spent_by INT NULL, released_at DATETIME NULL, released_by INT NULL,
        KEY idx_cert(gift_certificate_id,state)) ENGINE=InnoDB";
    }
    $db->exec(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',$ddl));
}
foreach($tables as $table){
    check(str_contains(strtoupper($db->query("SHOW CREATE TABLE $table")->fetchColumn(1)),'CREATE TEMPORARY TABLE'),
        "Temporary shadow verified: $table");
}
check($before===$metadata(),'Persistent schema unchanged before fixtures');
$gc=new class extends GiftCertificateController { protected function requireAuth(Request $r): array {return ['user_id'=>42];} };
$rc=new class extends RecordController { protected function requireAuth(Request $r): array {return ['user_id'=>42];} };
$dc=new class extends DashboardController { protected function requireAuth(Request $r): array {return ['user_id'=>42];} };
function call($c,string $method,array $body=[],?int $id=null,int $want=200): array {
    $request=Request::create('/','POST',[],[],[],[],json_encode($body));
    $res=$id===null?$c->$method($request):$c->$method($request,['id'=>$id]);
    $b=json_decode($res->getContent(),true);
    if($res->getStatusCode()!==$want)throw new RuntimeException("$method expected $want got ".$res->getStatusCode().': '.($b['message']??'unknown'));
    return $b['data']??[];
}
function day($dc,string $date): array {
    $res=$dc->summary(Request::create('/','GET',['period'=>'day','date'=>$date]));
    $body=json_decode($res->getContent(),true);
    if ($res->getStatusCode()!==200 || $body['error'])throw new RuntimeException('Summary failed');
    return $body['data'];
}
function operationKey(): string {return strtoupper(bin2hex(random_bytes(16)));}
function spend($gc,array $cert,string $amount,?string $key=null,int $status=200): array {
    return call($gc,'redeem',['code'=>$cert['qr'],'amount'=>$amount,'request_key'=>$key??operationKey()],null,$status);
}
function get($gc,array $cert): array {return call($gc,'detail',[],(int)$cert['id']);}
function booking($rc,array $cert,int $service,string $date,string $expect,int $status=200,array $extra=[]): array {
    return call($rc,'create',$extra+['client_name'=>'Synthetic test','record_date'=>$date,'record_time'=>'12:00','items'=>[['piercing_type_id'=>$service,'quantity'=>1]],
        'gift_certificate_id'=>(int)$cert['id'],'gift_certificate_expected_amount'=>$expect],null,$status);
}
$today=date('Y-m-d');$yesterday=date('Y-m-d',strtotime('-1 day'));$saleDate=date('Y-m-d',strtotime('-2 days'));$topupDate=date('Y-m-d',strtotime('-3 days'));
$clock=function(string $time) use($db){$db->exec('SET SESSION timestamp = '.(int)strtotime($time.' UTC'));};
$db->exec("INSERT INTO piercing_types (id,name,default_price) VALUES (1,'Synthetic 3000',3000),(2,'Synthetic 4000',4000),(3,'Synthetic 2000',2000)");
try {
    $clock($saleDate.' 12:00:00');
    $cert=call($gc,'create',['amount'=>'5000'],null,201);
    check($cert['remaining_amount']==='5000.00' && $cert['available_amount']==='5000.00' && $cert['reserved_amount']==='0.00','Issue 5000; full live balance');
    $list=call($gc,'list');
    check(count($list)===1 && !isset($list[0]['code']) && !isset($list[0]['qr']) && !isset($list[0]['auth_key']) && !isset($list[0]['public_code']),'List hides proof and key');
    $tampered=substr($cert['qr'],0,-1).(str_ends_with($cert['qr'],'F')?'E':'F');
    call($gc,'lookup',['code'=>$tampered],null,404);
    call($gc,'redeem',['code'=>$tampered,'amount'=>'100','request_key'=>operationKey()],null,404);
    call($gc,'lookup',['code'=>str_repeat('A',32)],null,404);
    call($gc,'redeem',['code'=>$cert['qr']],null,422);
    check(get($gc,$cert)['remaining_amount']==='5000.00','Fake/unknown proof and missing amount leave balance unchanged');
    $clock($yesterday.' 12:00:00');
    $r=booking($rc,$cert,1,$yesterday,'3000.00');
    $rid=(int)$r['id'];
    check($r['gift_certificate_state']==='reserved' && $r['gift_certificate_covered_amount']==='3000.00','Booking reserves 3000');
    $balance=get($gc,$cert);
    check($balance['remaining_amount']==='5000.00' && $balance['reserved_amount']==='3000.00' && $balance['available_amount']==='0.00','Reservation exclusive even with 2000 nominal not covered');
    spend($gc,$cert,'1',null,409);
    booking($rc,$cert,2,$today,'2000.00',409);
    check(get($gc,$cert)['reserved_amount']==='3000.00','Second booking and manual spend rejected atomically');
    call($rc,'update',['status'=>'completed','gift_certificate_id'=>null],$rid,409);
    call($rc,'update',['status'=>'completed','items'=>[['piercing_type_id'=>2,'quantity'=>1]]],$rid,409);
    check(get($gc,$cert)['reserved_amount']==='3000.00','Crafted completion cannot detach/reprice reservation');
    $r=call($rc,'update',['status'=>'completed'],$rid);
    check($r['gift_certificate_state']==='spent' && $r['payment_method']===null,'First completion uses reserved 3000, no payment method');
    $balance=get($gc,$cert);
    check($balance['remaining_amount']==='0.00' && $balance['available_amount']==='0.00' && $balance['status']==='redeemed'
        && $balance['spent_amount']==='3000.00' && $balance['unused_amount']==='2000.00' && !$balance['legacy_spent']
        && !isset($balance['qr']) && count($balance['history'])===1 && $balance['history'][0]['amount']==='3000.00','Partial visit closes code: actual 3000, unused 2000, available zero');
    $looked=call($gc,'lookup',['code'=>$cert['qr']]);
    check($looked['status']==='redeemed' && $looked['unused_amount']==='2000.00','Old QR verifies closed status and unused');
    booking($rc,$cert,2,$today,'2000.00',409);
    spend($gc,$cert,'1',null,409);
    call($gc,'redeem',['code'=>$cert['code'],'amount'=>'1','request_key'=>operationKey()],null,409);
    call($rc,'update',['status'=>'completed'],$rid);
    check(get($gc,$cert)['spent_amount']==='3000.00' && get($gc,$cert)['unused_amount']==='2000.00','Repeated completion does not spend twice');
    call($rc,'delete',[],$rid,409);
    call($rc,'update',['status'=>'cancelled'],$rid,409);
    call($rc,'update',['status'=>'active'],$rid,409);
    call($rc,'update',['record_date'=>$today],$rid,409);
    call($rc,'update',['payment_method'=>'cash'],$rid,409);
    call($rc,'update',['gift_certificate_id'=>null],$rid,409);
    call($rc,'update',['items'=>[['piercing_type_id'=>2,'quantity'=>1]]],$rid,409);
    $r=call($rc,'update',['description'=>'Synthetic metadata edit','record_date'=>$yesterday,'gift_certificate_id'=>$cert['id'],
        'items'=>[['piercing_type_id'=>1,'quantity'=>1]],'prepayment'=>0,'payment_method'=>null,'second_payment_amount'=>0],$rid);
    check($r['description']==='Synthetic metadata edit' && $r['gift_certificate_covered_amount']==='3000.00','Completed gift historical protection + unchanged fields/metadata accepted');
    $clock($topupDate.' 12:00:00');
    $topupCert=call($gc,'create',['amount'=>'3000'],null,201);
    $clock($today.' 12:00:00');
    $r2=booking($rc,$topupCert,2,$today,'3000.00',200,['prepayment'=>'500','prepayment_method'=>'transfer']);
    $rid2=(int)$r2['id'];
    // Read projection for upcoming cards: confirm no new income logic or
    // false marker for an ordinary booking with a prepayment.
    $regular=call($rc,'create',['client_name'=>'Synthetic ordinary advance','record_date'=>$today,'record_time'=>'14:00',
        'items'=>[['piercing_type_id'=>3,'quantity'=>1]],'prepayment'=>'500','prepayment_method'=>'cash']);
    $upcomingReply=$dc->upcoming(Request::create('/','GET',['period'=>'day','date'=>$today]));
    $upcomingBody=json_decode($upcomingReply->getContent(),true);
    $upcoming=array_column($upcomingBody['data'],null,'id');
    $giftUpcoming=$upcoming[$rid2]??[];
    $ordinaryUpcoming=$upcoming[(int)$regular['id']]??[];
    check($upcomingReply->getStatusCode()===200 && count($upcoming)===2 &&
        $giftUpcoming['gift_certificate_state']==='reserved' && (float)$giftUpcoming['gift_certificate_covered_amount']===3000.0 &&
        $giftUpcoming['gift_certificate_status']==='issued' && !$giftUpcoming['gift_certificate_reconciliation_required'] &&
        (float)$giftUpcoming['total_master_income']===1000.0 &&
        $ordinaryUpcoming['gift_certificate_state']===null && $ordinaryUpcoming['gift_certificate_status']===null &&
        !$ordinaryUpcoming['gift_certificate_reconciliation_required'] && (float)$ordinaryUpcoming['gift_certificate_covered_amount']===0.0 &&
        (float)$ordinaryUpcoming['total_master_income']===2000.0,
        'Upcoming certificate marker projection only: covered 3000/extra 1000, ordinary advance no marker, one row per record');
    // Simulate the read projection receiving an allocation that was released or
    // updated after the aggregate SELECT. No actual concurrent writes are needed.
    $projection=new ReflectionMethod(DashboardController::class,'projectUpcomingCertificate');
    $freshGift=['gift_certificate_state'=>'released','gift_certificate_covered_amount'=>'0.00',
        'gift_certificate_status'=>'issued','gift_certificate_reconciliation_required'=>false];
    $raced=$projection->invoke($dc,$giftUpcoming,$freshGift);
    $resized=$projection->invoke($dc,$giftUpcoming,array_replace($freshGift,['gift_certificate_state'=>'reserved','gift_certificate_covered_amount'=>'2000.00']));
    check($raced['gift_certificate_state']===null && $resized['gift_certificate_state']===null &&
        $raced['gift_certificate_status']===null && (float)$raced['total_master_income']===1000.0 &&
        (float)$resized['total_master_income']===1000.0,
        'Simulated allocation change between reads suppresses stale marker without altering income');
    call($rc,'delete',[],(int)$regular['id']);
    call($rc,'update',['status'=>'completed'],$rid2,422);
    $r2=call($rc,'update',['status'=>'completed','payment_method'=>'cash'],$rid2);
    check($r2['gift_certificate_covered_amount']==='3000.00' && $r2['gift_certificate_state']==='spent','4000 visit with 3000 certificate; paid excess 1000 only');
    $balance=get($gc,$topupCert);
    check($balance['remaining_amount']==='0.00' && $balance['status']==='redeemed' && $balance['spent_amount']==='3000.00'
        && $balance['unused_amount']==='0.00' && !isset($balance['qr']),'Full nominal used and certificate closed');
    spend($gc,$topupCert,'1',null,409);

    $sale=day($dc,$saleDate);$first=day($dc,$yesterday);$second=day($dc,$today);$saleTopup=day($dc,$topupDate);
    $payment=array_map('floatval',array_column($second['payments'],'amount','method'));ksort($payment);
    check($sale['gift_certificate_amount']==5000 && $sale['total_price']==5000 && $sale['total_records']===0
        && $saleTopup['gift_certificate_amount']==3000 && $saleTopup['total_price']==3000,'Each issue day recognizes nominal exactly once');
    check($first['total_price']==0 && $first['total_master_income']==0 && $first['total_records']===1 && $first['avg_price_per_record']==3000 && $first['payments']===[],'First visit 3000 fully covered, unused 2000 does not increase income; count/average remain');
    check($second['total_price']==1000 && $second['total_master_income']==1000 && $second['net_master_income']==1000 &&
        $second['total_records']===1 && $second['avg_price_per_record']==4000 && $second['amount_due']==0 && $payment===['cash'=>500.0,'prepayment'=>500.0],
        'Second visit 1000 extra only; payment split and full appointment average');
    $chart=json_decode($dc->chart(Request::create('/','GET',['period'=>'range','date'=>$topupDate,'end'=>$today]))->getContent(),true)['data'];
    check(array_sum(array_column($chart,'total_master_income'))==9000 && array_sum(array_column($chart,'count'))===2,'Chart aggregate 9000 across both issued nominal amounts and extra 1000');

    // Exclusive reserve, own price changes, cancellation/reopen, one-time manual spend.
    $other=call($gc,'create',['amount'=>'5000'],null,201);
    $a=booking($rc,$other,1,$today,'3000.00');
    $aId=(int)$a['id'];
    booking($rc,$other,2,$today,'2000.00',409);
    check(get($gc,$other)['available_amount']==='0.00','Multiple bookings cannot reserve the same code');
    spend($gc,$other,'1',null,409);
    $a=call($rc,'update',['description'=>'Metadata','gift_certificate_id'=>$other['id'],'gift_certificate_expected_amount'=>'3000'],$aId);
    check($a['gift_certificate_covered_amount']==='3000.00','Metadata-only edit preserves reservation');
    $a=call($rc,'update',['record_date'=>$today,'items'=>[['piercing_type_id'=>2,'quantity'=>1]],'gift_certificate_id'=>$other['id'],'gift_certificate_expected_amount'=>'4000'],$aId);
    check($a['gift_certificate_covered_amount']==='4000.00' && get($gc,$other)['available_amount']==='0.00','Own exclusive booking can increase coverage to 4000');
    call($rc,'update',['status'=>'cancelled'],$aId);
    check(get($gc,$other)['available_amount']==='5000.00','Cancellation releases whole certificate');
    $b=booking($rc,$other,1,$today,'3000.00');
    $bId=(int)$b['id'];
    call($rc,'update',['status'=>'active'],$aId,409);
    check(get($gc,$other)['reserved_amount']==='3000.00','Reopening fails while other booking reserves code');
    call($rc,'delete',[],$bId);
    call($rc,'update',['status'=>'active'],$aId);
    check(get($gc,$other)['reserved_amount']==='4000.00' && get($gc,$other)['available_amount']==='0.00','Restore revalidates exclusive reserve');
    call($rc,'delete',[],$aId);
    check(get($gc,$other)['available_amount']==='5000.00','Delete active record releases and archives entire reserve');
    $requestKey=operationKey();
    $sp=spend($gc,$other,'1000.25',$requestKey);
    check($sp['status']==='redeemed' && $sp['spent_amount']==='1000.25' && $sp['unused_amount']==='3999.75'
        && $sp['remaining_amount']==='0.00' && $sp['available_amount']==='0.00','One-time manual spend closes exact actual plus unused audit');
    $replay=spend($gc,$other,'1000.25',$requestKey);
    check($replay['spent_amount']==='1000.25' && $replay['unused_amount']==='3999.75'
        && count($replay['history'])===count($sp['history']),'Repeat same idempotency key cannot debit twice');
    spend($gc,$other,'1',$requestKey,409);
    spend($gc,$other,'1',null,409);
    booking($rc,$other,3,$today,'2000.00',409);
    check(get($gc,$other)['spent_amount']==='1000.25','Closed manual certificate cannot be linked or spent again');

    // Simulate older conflicting data in temporary tables only, without reconciling its rows.
    $prior=call($gc,'create',['amount'=>'5000'],null,201);
    $db->prepare("INSERT INTO gift_certificate_allocations (gift_certificate_id,source,request_key,amount,state,created_by,spent_at,spent_by)
        VALUES (?,'manual',?,'1000','spent',42,CURRENT_TIMESTAMP,42)")->execute([$prior['id'],operationKey()]);
    $priorState=get($gc,$prior);
    check($priorState['reconciliation_required'] && $priorState['status']==='redeemed' && $priorState['spent_amount']==='1000.00'
        && $priorState['available_amount']==='0.00' && !isset($priorState['qr']),'Previously issued+spent requires reconciliation and cannot revive');
    spend($gc,$prior,'1',null,409);
    booking($rc,$prior,3,$today,'2000.00',409);
    check($db->query('SELECT status FROM gift_certificates WHERE id='.(int)$prior['id'])->fetchColumn()==='issued','Historical partial status not retroactively changed');

    $conflict=call($gc,'create',['amount'=>'5000'],null,201);
    $c1=booking($rc,$conflict,1,$today,'3000.00');
    $c2=call($rc,'create',['client_name'=>'Synthetic old reservation','record_date'=>$today,'record_time'=>'13:00','items'=>[['piercing_type_id'=>3,'quantity'=>1]]]);
    $c1Id=(int)$c1['id'];$c2Id=(int)$c2['id'];
    $db->prepare("INSERT INTO gift_certificate_allocations (gift_certificate_id,record_id,record_ref,source,amount,state,created_by)
        VALUES (?,?,?,'visit','2000','reserved',42)")->execute([$conflict['id'],$c2Id,$c2Id]);
    $conflicted=get($gc,$conflict);
    check($conflicted['reconciliation_required'] && $conflicted['available_amount']==='0.00' && !isset($conflicted['qr']),'Older multiple reservations fail closed');
    $conflictRecord=call($rc,'detail',[],$c1Id);
    check($conflictRecord['gift_certificate_reconciliation_required'],'Record detail surfaces reconciliation');
    $upcomingConflict=json_decode($dc->upcoming(Request::create('/','GET',['period'=>'day','date'=>$today]))->getContent(),true)['data'];
    $upcomingConflict=array_column($upcomingConflict,null,'id');
    check($upcomingConflict[$c1Id]['gift_certificate_reconciliation_required'] && $upcomingConflict[$c2Id]['gift_certificate_reconciliation_required'] &&
        $upcomingConflict[$c1Id]['gift_certificate_status']==='issued' && $upcomingConflict[$c2Id]['gift_certificate_status']==='issued',
        'Upcoming uses same reconciliation status as records, not an ordinary pink gift');
    spend($gc,$conflict,'1',null,409);
    call($rc,'update',['status'=>'completed'],$c1Id,409);
    check(get($gc,$conflict)['reserved_amount']==='5000.00','Conflict leaves old reservations intact');
    call($rc,'update',['status'=>'cancelled'],$c2Id);
    check(!get($gc,$conflict)['reconciliation_required'] && get($gc,$conflict)['available_amount']==='0.00','Explicit cancellation resolves extra reservation, remaining one stays exclusive');
    call($rc,'update',['status'=>'completed'],$c1Id);
    check(get($gc,$conflict)['unused_amount']==='2000.00','Reconciled single booking may close once');
    $legacy=call($gc,'create',['amount'=>'100'],null,201);
    $db->prepare("UPDATE gift_certificates SET status='redeemed',redeemed_at=CURRENT_TIMESTAMP,redeemed_by=42 WHERE id=?")->execute([$legacy['id']]);
    $legacyStatus=get($gc,$legacy);
    check($legacyStatus['legacy_spent'] && $legacyStatus['remaining_amount']==='0.00','Earlier fully redeemed certificate never revives');
    $clock('2024-01-31 12:00:00');
    $old=call($gc,'create',['amount'=>'3000'],null,201);
    booking($rc,$old,1,'2024-05-01','3000.00',422);
    $rOld=booking($rc,$old,1,'2024-04-30','3000.00');
    $clock('2024-05-01 00:00:00');
    call($rc,'update',['status'=>'completed'],(int)$rOld['id'],409);
    check(get($gc,$old)['status']==='expired' && get($gc,$old)['remaining_amount']==='3000.00' && get($gc,$old)['available_amount']==='0.00','Expired reserved booking cannot complete');
    call($rc,'update',['status'=>'cancelled'],(int)$rOld['id']);
    call($rc,'update',['status'=>'active'],(int)$rOld['id'],409);
    check(get($gc,$old)['reserved_amount']==='0.00','Expired cancellation releases, reopening rejects');

    // In a synthetic historical mismatch the visit is upcoming but the
    // reserved certificate expired. Read projection must show warning without
    // changing the stored record or financial breakdown.
    $clock($today.' 12:00:00');
    $oldUpcoming=call($gc,'create',['amount'=>'3000'],null,201);
    $oldUpcomingRecord=booking($rc,$oldUpcoming,2,$today,'3000.00');
    $db->prepare('UPDATE gift_certificates SET issued_at=? WHERE id=?')->execute([date('Y-m-d',strtotime($today.' -4 months')).' 12:00:00',$oldUpcoming['id']]);
    $upcomingExpired=json_decode($dc->upcoming(Request::create('/','GET',['period'=>'day','date'=>$today]))->getContent(),true)['data'];
    $expiredProjection=array_column($upcomingExpired,null,'id')[(int)$oldUpcomingRecord['id']];
    check($expiredProjection['gift_certificate_status']==='expired' && $expiredProjection['gift_certificate_state']==='reserved' &&
        (float)$expiredProjection['gift_certificate_covered_amount']===3000.0 && (float)$expiredProjection['total_master_income']===1000.0,
        'Upcoming status warns of expired certificate; prior coverage and income projection unchanged');
} finally { $db->exec('SET SESSION timestamp=0'); }
check($before===$metadata(),'Persistent schema unchanged after synthetic lifecycle');
echo "Real MySQL appointment certificate lifecycle OK (only session temporary fixtures).\n";
