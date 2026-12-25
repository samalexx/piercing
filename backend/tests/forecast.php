<?php
// docker exec piercing-server php backend/tests/forecast.php
use App\Api\V1\Controller\DashboardController;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../lib/vendor/autoload.php';
$db = App\Config\Database::connect();
foreach (['records','record_items','piercing_types','platforms','master_expenses'] as $table) {
    $ddl = $db->query("SHOW CREATE TABLE $table")->fetchColumn(1);
    $ddl = preg_replace("/,\s*CONSTRAINT [^\n,]+/", "", $ddl);
    $db->exec(str_replace("CREATE TABLE", "CREATE TEMPORARY TABLE", $ddl));
}
// Shadow the real certificate register as well; dashboard tests must see no live sales.
$db->exec("CREATE TEMPORARY TABLE gift_certificates (id INT AUTO_INCREMENT PRIMARY KEY, amount DECIMAL(10,2) NOT NULL, public_code CHAR(32), status VARCHAR(16), issued_at DATETIME NOT NULL)");
$db->exec("CREATE TEMPORARY TABLE gift_certificate_allocations (id INT AUTO_INCREMENT PRIMARY KEY, record_id INT NULL UNIQUE, gift_certificate_id INT, amount DECIMAL(10,2), state VARCHAR(16))");
foreach (['records','record_items','piercing_types','platforms','master_expenses','gift_certificates','gift_certificate_allocations'] as $table) {
    if (!str_contains(strtoupper($db->query("SHOW CREATE TABLE $table")->fetchColumn(1)),'CREATE TEMPORARY TABLE')) throw new RuntimeException('Unsafe fixture target');
}
$dashboard = new class extends DashboardController {
    protected function requireAuth(Request $request): array { return []; }
};
function check(bool $valid, string $test): void {
    if (!$valid) throw new RuntimeException($test);
}
function getData($dashboard, $method, $params) {
    $response = $dashboard->$method(Request::create('/', 'GET', $params));
    $body = json_decode($response->getContent(), true);
    check(!$body['error'], $body['message']);
    return $body['data'];
}
$tomorrow = date('Y-m-d',strtotime('+1 day'));
$next = date('Y-m-d',strtotime('+2 days'));
$db->exec("INSERT INTO records (id,client_name,record_date,status,total_price,total_master_income,prepayment,prepayment_method) VALUES
 (1,'Анна','$tomorrow','active',4500,4500,1000,'transfer'),
 (2,'Елена','$tomorrow','cancelled',5000,2500,0,NULL),
 (3,'Алина','$next','active',3000,3000,0,NULL)");
$db->exec("INSERT INTO master_expenses (item_name, amount, expense_date) VALUES ('Test',250,'$tomorrow')");
$db->exec("INSERT INTO piercing_types (id,name,default_price) VALUES (1,'Хеликс', 2500)");
$db->exec("INSERT INTO record_items (record_id,piercing_type_id,quantity,price_snapshot,master_percentage_snapshot) VALUES (1,1,2,2500,0)");
$day = ['period'=>'day','date'=>$tomorrow];
$data = getData($dashboard,'summary',$day);
check($data['is_forecast'] && $data['total_records'] === 1 && $data['amount_due'] == 3500 && $data['net_master_income'] == 4250, 'Future totals');
check($data['by_piercing_type'][0]['total'] == 4500 && $data['by_piercing_type'][0]['count'] == 2, 'Discounted service quantities');
check(count(getData($dashboard,'upcoming',$day)) === 1, 'Future list');
check(getData($dashboard,'chart',$day)[0]['total_price'] == 4500,'Chart');
$range = ['period'=>'range','date'=>date('Y-m-d'),'end'=>$next];
check(getData($dashboard,'summary',$range)['total_price'] == 7500, 'Inclusive dates');
check(count(getData($dashboard,'chart',$range)) === 3, 'Chart includes empty days');
check(getData($dashboard,'summary',['forecast'=>'0']+$range)['total_records'] === 0, 'Today cutoff');
check(getData($dashboard,'summary',['period'=>'month'])['total_records'] === 0, 'Default month');
check($dashboard->summary(Request::create('/', 'GET', ['date'=>$next,'end'=>$tomorrow,'period'=>'range']))->getStatusCode() === 422, 'Invalid range');
$year = ['period'=>'year', 'date'=>date('Y-m-d',strtotime('+1 year'))];
check(count(getData($dashboard,'chart',$year)) === 12, 'Next year');
check(getData($dashboard,'summary',$year)['is_forecast'], 'Future year');
$week = ['period'=>'week','date'=>date('Y-m-d',strtotime('+14 days'))];
check(count(getData($dashboard,'chart',$week)) === 7, 'Next week');
check(getData($dashboard,'summary',$week)['total_records'] === 0, 'Empty week');
echo "Forecast OK\n";
