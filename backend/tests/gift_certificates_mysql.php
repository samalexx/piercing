<?php
// Real MySQL integration, strictly local and temporary. No persistent row is read or changed.
// Run with GIFT_TEST_LOCAL_DB_IP set to the independently verified Docker Compose DB IP.
use App\Api\V1\Controller\{DashboardController, GiftCertificateController};
use App\Config\Database;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') exit;
$host = getenv('DB_HOST') ?: 'db';
$expected = getenv('GIFT_TEST_LOCAL_DB_IP');
if (!$expected || !in_array($host,['db','piercing-db'],true)
    || (getenv('DB_PORT') ?: '3306') !== '3306'
    || (getenv('DB_NAME') ?: 'piercing_db') !== 'piercing_db'
    || gethostbyname($host) !== $expected) {
    throw new RuntimeException('Run only against the verified local compose DB');
}
require __DIR__ . '/../lib/vendor/autoload.php';

function checkGiftSql(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS: $test\n";
}
$db = Database::connect();
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'piercing_db') throw new RuntimeException('Wrong schema');
$metadata = function() use ($db): string {
    $rows = [];
    foreach ([
        'SELECT TABLE_NAME, TABLE_TYPE, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME',
        'SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION',
        'SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX',
        'SELECT TABLE_NAME,CONSTRAINT_NAME,CONSTRAINT_TYPE FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,CONSTRAINT_NAME',
    ] as $query) $rows[] = $db->query($query)->fetchAll();
    return hash('sha256',json_encode($rows));
};
$before = $metadata();
$tables = [
    'records' => 'id INT PRIMARY KEY, client_name VARCHAR(100), record_date DATE, record_time TIME NULL, platform_id INT NULL,
        status VARCHAR(32), total_price DECIMAL(10,2), total_master_income DECIMAL(10,2), prepayment DECIMAL(10,2) DEFAULT 0,
        prepayment_status VARCHAR(32) NULL, payment_method VARCHAR(32) NULL, second_payment_method VARCHAR(32) NULL,
        second_payment_amount DECIMAL(10,2) DEFAULT 0',
    'record_items' => 'id INT AUTO_INCREMENT PRIMARY KEY, record_id INT, piercing_type_id INT, quantity INT, price_snapshot DECIMAL(10,2)',
    'piercing_types' => 'id INT PRIMARY KEY, name VARCHAR(100)',
    'platforms' => 'id INT PRIMARY KEY, name VARCHAR(100)',
    'gift_certificate_allocations' => "id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, gift_certificate_id INT UNSIGNED NOT NULL, record_id INT NULL UNIQUE, record_ref INT NULL, source VARCHAR(16) NOT NULL, request_key CHAR(32) NULL UNIQUE, amount DECIMAL(10,2) NOT NULL, state VARCHAR(16) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, created_by INT NOT NULL, spent_at DATETIME NULL, spent_by INT NULL, released_at DATETIME NULL, released_by INT NULL",
    'master_expenses' => 'id INT AUTO_INCREMENT PRIMARY KEY, amount DECIMAL(10,2), expense_date DATE',
    'gift_certificates' => "id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        public_code CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
        auth_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        amount DECIMAL(10,2) NOT NULL, recipient VARCHAR(100) NULL, comment VARCHAR(500) NULL,
        status ENUM('issued','redeemed') NOT NULL DEFAULT 'issued',
        issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, issued_by INT NOT NULL,
        redeemed_at DATETIME NULL, redeemed_by INT NULL",
];
// All names are static; temporary shadows are verified on the same connection BEFORE inserting any fixture.
foreach ($tables as $table => $definition) {
    $db->exec('CREATE TEMPORARY TABLE ' . $table . ' (' . $definition . ') ENGINE=InnoDB');
    $ddl = $db->query('SHOW CREATE TABLE ' . $table)->fetchColumn(1);
    checkGiftSql(str_contains(strtoupper($ddl),'CREATE TEMPORARY TABLE'), 'Temporary shadow verified: '.$table);
}
checkGiftSql($before === $metadata(), 'Persistent schema unchanged after creating temporary shadows');

$dashboard = new class extends DashboardController {
    protected function requireAuth(Request $request): array { return []; }
};
$certificates = new class extends GiftCertificateController {
    protected function requireAuth(Request $request): array { return ['user_id'=>42]; }
};
$now = function(string $timestamp) use ($db): void {
    $ts = strtotime($timestamp . ' UTC');
    if ($ts === false || $ts <= 0) throw new RuntimeException('Invalid test timestamp');
    $db->exec('SET SESSION timestamp = '.(int)$ts); // session-only deterministic clock
};
function giftCall($controller,string $method,array $body = [],array $params = []): array {
    $response = $controller->$method(Request::create('/','POST',[],[],[],[],json_encode($body)), $params);
    return [$response->getStatusCode(),json_decode($response->getContent(),true)];
}
function dashCall($controller,string $method,array $params): array {
    $reply=$controller->$method(Request::create('/','GET',$params));
    $body=json_decode($reply->getContent(),true);
    if ($body['error']??true) throw new RuntimeException('Dashboard test endpoint failed');
    return $body['data'];
}
function dayQuery(string $date): array { return ['period'=>'day','date'=>$date]; }
function paymentsByMethod(array $summary): array { return array_map('floatval',array_column($summary['payments'],'amount','method')); }
$today = date('Y-m-d');
$previous = date('Y-m-d',strtotime('-1 day'));
$earlier = date('Y-m-d',strtotime('-2 days'));
$tomorrow = date('Y-m-d',strtotime('+1 day'));

try {
    // Real prepared DATE_ADD + actual controller lookup/UPDATE under deterministic DB date.
    $now('2024-01-31 18:00:00');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'600']);
    $expired=$b['data'];
    checkGiftSql($s===201 && $expired['expires_on']==='2024-04-30','Jan 31 issue clamps to Apr 30');
    $now('2024-04-30 23:59:59');
    [$s,$b]=giftCall($certificates,'lookup',['code'=>$expired['qr']]);
    checkGiftSql($s===200 && $b['data']['status']==='issued','Last calendar day valid through 23:59:59');
    $now('2024-05-01 00:00:00');
    [$s,$b]=giftCall($certificates,'redeem',['code'=>$expired['qr'],'amount'=>'600','request_key'=>bin2hex(random_bytes(16))]);
    checkGiftSql($s===409 && str_contains($b['message'],'истёк'),'Expired direct signed request rejected');
    [$s,$b]=giftCall($certificates,'lookup',['code'=>$expired['qr']]);
    checkGiftSql($s===200 && $b['data']['status']==='expired' && !isset($b['data']['qr']),'Expired QR shows status/expiry but no live proof');
    checkGiftSql($db->query('SELECT status FROM gift_certificates WHERE id='.(int)$expired['id'])->fetchColumn()==='issued','Expiry is projection, no storage mutation');
    $now('2023-11-30 12:00:00');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'700']);
    $leap=$b['data'];
    checkGiftSql($s===201 && $leap['expires_on']==='2024-02-29','Leap February clamp and year rollover');
    $now('2024-02-29 23:59:59');
    [$s,$b]=giftCall($certificates,'redeem',['code'=>$leap['qr'],'amount'=>'700','request_key'=>bin2hex(random_bytes(16))]);
    checkGiftSql($s===200 && $b['data']['status']==='redeemed','Redeem actually succeeds on inclusive last day');
    [$s,$b]=giftCall($certificates,'redeem',['code'=>$leap['code'],'amount'=>'700','request_key'=>bin2hex(random_bytes(16))]);
    checkGiftSql($s===409,'Repeat redemption remains impossible');
    $now('2022-11-30 12:00:00');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'800']);
    checkGiftSql($s===201 && $b['data']['expires_on']==='2023-02-28','Non-leap February clamp');

    $now($earlier.' 12:00:00');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'250']);
    checkGiftSql($s===201,'Certificate-only date fixture created');
    $now($previous.' 23:59:59');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'3000']);
    $sale=$b['data'];
    checkGiftSql($s===201 && substr($sale['issued_at'],0,10)===$previous,'Sale timestamp on previous day');
    $now($today.' 00:00:01');
    [$s,$b]=giftCall($certificates,'redeem',['code'=>$sale['qr'],'amount'=>'3000','request_key'=>bin2hex(random_bytes(16))]);
    checkGiftSql($s===200 && substr($b['data']['redeemed_at'],0,10)===$today,'Sale redeemed on later day');
    $now($tomorrow.' 12:00:00');
    [$s,$b]=giftCall($certificates,'create',['amount'=>'777']);
    checkGiftSql($s===201,'Future-only synthetic gift fixture');
} finally {
    $db->exec('SET SESSION timestamp = 0');
}
// All writes here target verified temporary shadows only.
$db->exec("INSERT INTO platforms VALUES (1,'Synthetic')");
$db->exec("INSERT INTO piercing_types VALUES (1,'Synthetic')");
$stmt=$db->prepare('INSERT INTO records (id,client_name,record_date,record_time,platform_id,status,total_price,total_master_income,payment_method)
    VALUES (:id,:name,:day,:time,1,:status,:price,:price_master,:method)');
foreach ([[1,$previous,'completed',1200,'cash'],[2,$previous,'completed',800,'transfer'],[3,$tomorrow,'active',900,null]] as [$id,$date,$status,$price,$method]) {
    $stmt->execute(['id'=>$id,'name'=>'Synthetic','day'=>$date,'time'=>'12:00:00','status'=>$status,'price'=>$price,'price_master'=>$price,'method'=>$method]);
    $db->prepare('INSERT INTO record_items (record_id,piercing_type_id,quantity,price_snapshot) VALUES (?,1,1,?)')->execute([$id,$price]);
}
$db->prepare('INSERT INTO master_expenses (amount,expense_date) VALUES (150,?)')->execute([$previous]);
$summary=dashCall($dashboard,'summary',dayQuery($previous));
$pay=paymentsByMethod($summary);
checkGiftSql($summary['gift_certificate_count']===1 && $summary['gift_certificate_amount']==3000
    && $summary['total_price']==5000 && $summary['total_master_income']==5000 && $summary['net_master_income']==4850
    && ($pay['certificate']??0)==3000 && ($pay['cash']??0)==1200 && ($pay['transfer']??0)==800,'3000 certificate sale alongside cash/transfer and net expenses');
checkGiftSql($summary['total_records']===2 && $summary['avg_price_per_record']==1000 && $summary['amount_due']==0
    && $summary['by_platform'][0]['total']==2000 && $summary['by_piercing_type'][0]['total']==2000,'Appointment count/check/due/platform/type not inflated');
$chart=dashCall($dashboard,'chart',dayQuery($previous));
checkGiftSql(count($chart)===1 && $chart[0]['count']===2 && $chart[0]['gift_certificate_count']===1
    && $chart[0]['total_price']==5000 && $chart[0]['total_master_income']==5000,'Daily chart merges sale with appointment income');
$only=dashCall($dashboard,'summary',dayQuery($earlier));
$onlyChart=dashCall($dashboard,'chart',dayQuery($earlier));
checkGiftSql($only['total_records']===0 && $only['gift_certificate_count']===1 && $only['total_price']==250
    && $onlyChart[0]['count']===0 && $onlyChart[0]['total_master_income']==250,'Certificate-only date appears in chart without adding appointment');
$redeemDay=dashCall($dashboard,'summary',dayQuery($today));
checkGiftSql($redeemDay['gift_certificate_amount']==0 && $redeemDay['total_price']==0,'Later redemption date does not recognize sale again');
$old=dashCall($dashboard,'summary',dayQuery('2024-01-31'));
$spent=dashCall($dashboard,'summary',dayQuery('2023-11-30'));
checkGiftSql($old['gift_certificate_amount']==600 && $spent['gift_certificate_amount']==700,'Expired and redeemed historic sales retained');
$future=dashCall($dashboard,'summary',dayQuery($tomorrow));
checkGiftSql($future['total_records']===1 && $future['total_price']==900 && $future['gift_certificate_count']===0
    && $future['amount_due']==900,'Future gift excluded, appointment forecast retained');
$futureChart=dashCall($dashboard,'chart',dayQuery($tomorrow));
checkGiftSql($futureChart[0]['total_price']==900 && $futureChart[0]['gift_certificate_count']===0,'Future chart excludes future sale');
$range=['period'=>'range','date'=>$earlier,'end'=>$tomorrow];
$forecast=dashCall($dashboard,'summary',$range);
$actual=dashCall($dashboard,'summary',['forecast'=>'0']+$range);
checkGiftSql($forecast['total_records']===3 && $forecast['gift_certificate_amount']==3250 && $forecast['total_price']==6150
    && $actual['total_records']===2 && $actual['gift_certificate_amount']==3250 && $actual['total_price']==5250,'Range forecast vs actual cutoff');
foreach ([
    ['period'=>'month','date'=>$previous],
    ['period'=>'year','date'=>$previous],
    ['period'=>'range','date'=>'2022-01-01','end'=>$today,'forecast'=>'0'],
    $range,
] as $query) {
    $sum=dashCall($dashboard,'summary',$query);
    $series=dashCall($dashboard,'chart',$query);
    checkGiftSql(abs(array_sum(array_column($series,'total_price'))-$sum['total_price'])<0.001
        && abs(array_sum(array_column($series,'total_master_income'))-$sum['total_master_income'])<0.001
        && array_sum(array_column($series,'count'))===$sum['total_records']
        && array_sum(array_column($series,'gift_certificate_count'))===$sum['gift_certificate_count'], 'Chart matches summary: '.$query['period']);
}
checkGiftSql(count(dashCall($dashboard,'upcoming',dayQuery($tomorrow)))===1,'Upcoming remains appointment-only');
checkGiftSql($before === $metadata(),'All persistent schema metadata unchanged after real MySQL test');
echo "Real MySQL temporary certificate/dashboard tests OK; only session-local synthetic fixtures.\n";
