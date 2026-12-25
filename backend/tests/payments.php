<?php
// docker exec piercing-server php backend/tests/payments.php
use App\Api\V1\Controller\{RecordController, DashboardController};
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/vendor/autoload.php';
require __DIR__ . '/../inc/php/function.php';

$db = App\Config\Database::connect();
foreach (['records','record_items','piercing_types','pricing_periods','platforms','master_expenses'] as $table) {
    $ddl = $db->query("SHOW CREATE TABLE $table")->fetchColumn(1);
    $ddl = preg_replace("/,\s*CONSTRAINT [^\n,]+/", "", $ddl);
    $db->exec(str_replace("CREATE TABLE", "CREATE TEMPORARY TABLE", $ddl));
}
// Shadow the real certificate register as well; payment tests must see no live sales.
$db->exec("CREATE TEMPORARY TABLE gift_certificates (id INT AUTO_INCREMENT PRIMARY KEY, amount DECIMAL(10,2) NOT NULL, public_code CHAR(32), status VARCHAR(16), issued_at DATETIME NOT NULL)");
$db->exec("CREATE TEMPORARY TABLE gift_certificate_allocations (id INT AUTO_INCREMENT PRIMARY KEY, record_id INT NULL UNIQUE, gift_certificate_id INT, amount DECIMAL(10,2), state VARCHAR(16))");
foreach (['records','record_items','piercing_types','pricing_periods','platforms','master_expenses','gift_certificates','gift_certificate_allocations'] as $table) {
    if (!str_contains(strtoupper($db->query("SHOW CREATE TABLE $table")->fetchColumn(1)),'CREATE TEMPORARY TABLE')) throw new RuntimeException('Unsafe fixture target');
}
$db->exec("INSERT INTO piercing_types (id,name,default_price) VALUES (1,'Test', 2500)");
$db->exec("INSERT INTO pricing_periods (start_date,discount_percent) VALUES (CURRENT_DATE - INTERVAL 1 DAY,10)");
$records = new class extends RecordController {
    protected function requireAuth(Request $request): array { return []; }
};
$dashboard = new class extends DashboardController {
    protected function requireAuth(Request $request): array { return []; }
};
function check(bool $valid, string $test): void {
    if (!$valid) throw new RuntimeException($test);
}
function payload(array $data): Request {
    return Request::create('/', 'POST', [], [], [], [], json_encode($data));
}
function totals($dashboard): array {
    $response = json_decode($dashboard->summary(Request::create('/'))->getContent(), true);
    return array_map('floatval', array_column($response['data']['payments'], 'amount', 'method'));
}
$data = [
    'client_name'=>'Test', 'parent_consent'=>'written', 'record_date'=>date('Y-m-d'), 'record_time'=>'10:00',
    'items'=>[['piercing_type_id'=>1, 'quantity'=>2]],
    'prepayment'=>1000, 'prepayment_method'=>'transfer',
    'payment_method'=>'cash', 'second_payment_method'=>'transfer', 'second_payment_amount'=>2000.25,
];
$result = json_decode($records->create(payload($data))->getContent(), true);
check(!$result['error'], $result['message']);
$id = ['id'=>$result['data']['id']];
check($db->query('SELECT total_master_income FROM records')->fetchColumn() == 4500, 'Full discounted income on creation');
check($result['data']['parent_consent'] === 'written', 'Create with consent');
foreach (['in_person','written','not_required',null] as $choice) {
    $before = $db->query('SELECT * FROM records')->fetch();
    $before['parent_consent'] = $choice;
    check($records->update(payload(['parent_consent'=>$choice]), $id)->getStatusCode() === 200, 'Update consent');
    check($before === $db->query('SELECT * FROM records')->fetch(), 'Only consent changed');
    $list = json_decode($records->list(Request::create('/'))->getContent(), true);
    check($list['data'][0]['parent_consent'] === $choice, 'Consent in list');
}
check($records->update(payload(['parent_consent'=>'other']), $id)->getStatusCode() === 422, 'Invalid consent');
check(totals($dashboard) === ['prepayment'=>1000.0], 'Only advance before completion');
$records->update(payload(['status'=>'completed']), $id);
$totals = totals($dashboard);
$records->update(payload(['prepayment_method'=>'cash']), $id);
check(totals($dashboard) === $totals, 'Cash advance stays separate');
check($totals['cash'] === 1499.75 && $totals['prepayment'] === 1000.0 && $totals['transfer'] === 2000.25 && array_sum($totals) === 4500.0, 'Split including discount');
foreach ([['prepayment'=>4501],['prepayment'=>-1],['second_payment_amount'=>3500],['second_payment_method'=>'cash'],['payment_method'=>'other'],['payment_method'=>'card'],['prepayment_method'=>'card'],['second_payment_method'=>'card'],['prepayment'=>0.001]] as $invalid) {
    check($records->update(payload($invalid), $id)->getStatusCode() === 422, 'Invalid split');
}
check(totals($dashboard) === $totals, 'Rollback');
$records->update(payload(['prepayment'=>4500,'prepayment_method'=>'transfer','second_payment_method'=>null,'second_payment_amount'=>0]), $id);
check(totals($dashboard) === ['prepayment'=>4500.0], 'Full prepayment');
$records->update(payload(['prepayment'=>0,'payment_method'=>'cash']), $id);
check(totals($dashboard) === ['cash'=>4500.0], 'Single payment');
$records->update(payload(['status'=>'active', 'payment_method'=>null]), $id);
check($records->update(payload(['status'=>'completed']), $id)->getStatusCode() === 422, 'Missing method');
check(totals($dashboard) === [], 'No remaining payments after reopening');
$report = new class extends App\Api\V1\Controller\ReportController {
    protected function requireAuth(Request $request): array { return []; }
};
$records->update(payload(['prepayment'=>500,'prepayment_method'=>'cash']), $id);
check($records->update(payload(['status'=>'cancelled']), $id)->getStatusCode() === 422, 'Missing refund policy');
check($records->update(payload(['status'=>'cancelled','prepayment_status'=>'refunded']), $id)->getStatusCode() === 422, 'Only two policies');
foreach (['non_refundable','refundable'] as $policy) {
    $change = $records->update(payload(['status'=>'cancelled','prepayment_status'=>$policy]), $id);
    check($change->getStatusCode() === 200, 'Cancel or update policy');
    $cancelled = json_decode($records->list(Request::create('/?status=cancelled'))->getContent(), true);
    check($cancelled['data'][0]['prepayment_status'] === $policy, 'Cancelled list');
    $expected = $policy === 'non_refundable' ? ['prepayment'=>500.0] : [];
    check(totals($dashboard) === $expected, 'Only retained advances count');
}
$stats = json_decode($dashboard->summary(Request::create('/'))->getContent(), true)['data'];
check(!$stats['total_records'] && !$stats['total_master_income'] && !$stats['by_platform'] && !$stats['by_piercing_type'], 'Cancelled services excluded');
check(!json_decode($dashboard->upcoming(Request::create('/'))->getContent(), true)['data'], 'No cancelled appointments');
$income = json_decode($report->income(Request::create('/', 'GET', ['date_from'=>date('Y-m-d'), 'date_to'=>date('Y-m-d')]))->getContent(), true);
check(!$income['error'] && !$income['data']['records'], 'Cancelled appointment not reported');
$records->update(payload(['status'=>'active']), $id);
check($db->query('SELECT prepayment_status FROM records')->fetchColumn() === null, 'Reopening clears cancellation terms');
check(totals($dashboard) === ['prepayment'=>500.0], 'Advance restored on reopening');
$records->update(payload(['status'=>'completed','payment_method'=>'transfer']), $id);
$actual = totals($dashboard);
check($actual['prepayment'] === 500.0 && $actual['transfer'] === 4000.0, 'Reopened payment');
$records->update(payload(['status'=>'cancelled','prepayment_status'=>'non_refundable']), $id);
check(totals($dashboard) === ['prepayment'=>500.0], 'Cancel completed appointment');
$records->update(payload(['status'=>'completed','payment_method'=>'cash']), $id);
check(array_sum(totals($dashboard)) === 4500.0, 'Recomplete without double count');
$saved = $db->query("SELECT prepayment_status, total_master_income FROM records WHERE id = {$id['id']}")->fetch();
check($saved['prepayment_status'] === null && $saved['total_master_income'] == 4500, 'Completion clears cancellation terms and keeps full discounted income');
echo "Payments OK\n";
