<?php
// Isolated token, balance, and framework routing contract. Lifecycle SQL is exercised
// by gift_certificates_mysql.php and gift_certificate_visits_mysql.php in TEMP tables.
use App\Api\V1\Controller\GiftCertificateController;
use App\Auth\GiftCertificateToken;
use App\Auth\JWT;
use App\Service\GiftCertificateLedger;
use Piercing\Framework\Kernel\Kernel;
use Symfony\Component\HttpFoundation\Request;

if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../lib/vendor/autoload.php';
function checkGift(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$controller=new class extends GiftCertificateController {
    protected function database(): PDO { throw new PDOException('private DB failure'); }
};
$container=require __DIR__.'/../src/Api/V1/Config/container.php';
$container->set(GiftCertificateController::class,$controller);
$kernel=$container->get(Kernel::class);
putenv('JWT_SECRET='.bin2hex(random_bytes(32))); // isolated process only; no .env
$jwt=JWT::encode(['user_id'=>42,'username'=>'test-only']);
function callGift(string $method,string $path='',array $payload=[],bool $authorized=true): array {
    global $kernel,$jwt;
    $headers=['CONTENT_TYPE'=>'application/json'];
    if($authorized)$headers['HTTP_AUTHORIZATION']='Bearer '.$jwt;
    $request=Request::create('/api/v1/gift-certificates'.$path,$method,[],[],[],$headers,json_encode($payload));
    $reply=$kernel->handle($request);
    return [$reply->getStatusCode(),json_decode($reply->getContent(),true),$reply->headers->get('Cache-Control')];
}
foreach([['GET',''],['POST',''],['GET','/1'],['POST','/lookup'],['POST','/redeem']] as [$method,$path]) {
    checkGift(callGift($method,$path,[],false)[0]===401,"$method $path unauthorized");
}
foreach(['0','-1','0.00','0.001','1e3','100000000',['300'],1.23,null,'01','100.999'] as $value) {
    checkGift(callGift('POST','',['amount'=>$value])[0]===422,'Invalid nominal: '.json_encode($value));
}
checkGift(callGift('POST','',['amount'=>'500','recipient'=>str_repeat('x',101)])[0]===422,'Invalid recipient rejected');
$code=GiftCertificateToken::newCode();
$key=GiftCertificateToken::newKey();
$qr=GiftCertificateToken::make($code,$key);
checkGift(strlen($code)===32 && strlen($key)===64 && $code!==$key,'Independent 128-bit code and 256-bit signing key');
checkGift(GiftCertificateToken::newCode()!==$code && GiftCertificateToken::newKey()!==$key,'New unique code and key');
checkGift((bool)preg_match('/\ASOROUSH-GC1:[A-F0-9]{32}\.[A-F0-9]{32}\z/',$qr) && GiftCertificateToken::parse($qr)['code']===$code,'QR only versioned random code and HMAC');
$grouped=implode('-',str_split(strtolower($code),8));
$blocks=str_split(strtolower($code),8);
$variants=[
    strtolower($code),$grouped,
    $blocks[0].'-'.$blocks[1].' '.$blocks[2].'-'.$blocks[3],
    $blocks[0].'-'.$blocks[1]."\n".$blocks[2].'-'.$blocks[3],
    $blocks[0].'-'.$blocks[1].$blocks[2].'-'.$blocks[3],
    $blocks[0]."\u{2011}".$blocks[1]."\u{00A0}".$blocks[2]."\u{2013}".$blocks[3],
    "\u{202F}".$blocks[0]." \u{2014} ".$blocks[1]."\r\n".$blocks[2]."\u{2212}".$blocks[3]."\u{00A0}",
];
foreach($variants as $input)checkGift(GiftCertificateToken::parse($input)===['code'=>$code,'tag'=>null],'Manual paste normalizes canonical code');
foreach([substr($code,1),$code.'0',substr($code,0,7).'-'.substr($code,7),str_replace('-','--',$grouped),
    $grouped.':',"\0".$code,$code."\x0B",'https://example.test/'.$grouped,'SOROUSH-GC1:'.$grouped] as $input) {
    checkGift(GiftCertificateToken::parse($input)===null,'Invalid manual input rejected');
}
checkGift(GiftCertificateToken::verify(GiftCertificateToken::parse($qr),$code,$key),'Valid signed QR verifies');
$tampered=substr($qr,0,-1).(str_ends_with($qr,'F')?'E':'F');
checkGift(!GiftCertificateToken::verify(GiftCertificateToken::parse($tampered),$code,$key),'Tampered QR fails signature');
checkGift(!GiftCertificateToken::verify(GiftCertificateToken::parse($qr),$code,GiftCertificateToken::newKey()),'Wrong sign key rejected');
checkGift(callGift('POST','/lookup',['code'=>'SOROUSH-GC1:'.$code])[0]===422,'Malformed signed format cannot downgrade');
checkGift(callGift('POST','/lookup',['code'=>'https://example.test/'.$code])[0]===422,'Arbitrary URL rejected');
foreach([null,'0','-1','1.001','999999999','1e2',1.23] as $value) {
    checkGift(callGift('POST','/redeem',['code'=>$qr,'amount'=>$value,'request_key'=>str_repeat('A',32)])[0]===422,'Invalid manual amount rejected');
}
checkGift(callGift('POST','/redeem',['code'=>$qr,'amount'=>'100'])[0]===422,'Confirmation key required');
checkGift(callGift('POST','/redeem',['code'=>$qr,'amount'=>'100','request_key'=>'not-a-key'])[0]===422,'Invalid confirmation key rejected');
[$status,$body,$cache]=callGift('GET');
checkGift($status===503 && !str_contains($body['message'],'private DB failure') && str_contains($cache,'no-store'),'DB error sanitized and no-store');
checkGift(callGift('POST','',['amount'=>'3000'])[0]===503,'Valid create reaches injected DB, safely handles DB failure');
checkGift(callGift('POST','/redeem',['code'=>$qr,'amount'=>'100','request_key'=>str_repeat('A',32)])[0]===503,'Valid manual amount reaches injected DB, handles DB failure');

$certificate=['status'=>'issued','amount'=>'5000.00','expires_on'=>'2026-12-26','current_day'=>'2026-12-26'];
$allocations=[['amount'=>'3000.25','state'=>'reserved'],['amount'=>'2500.00','state'=>'released']];
$expected=GiftCertificateLedger::balance($certificate,$allocations);
checkGift($expected['nominal']===500000 && $expected['remaining']===500000 && $expected['reserved']===300025
    && $expected['available']===0 && $expected['status']==='issued' && !$expected['reconciliation'],'Single reserve exclusive; exact cents and released ignored');
$closed=GiftCertificateLedger::balance(array_replace($certificate,['status'=>'redeemed']),[['amount'=>'3000.25','state'=>'spent']]);
checkGift($closed['spent']===300025 && $closed['unused']===199975 && $closed['remaining']===0 && $closed['available']===0
    && $closed['status']==='redeemed' && !$closed['legacy'],'Partial one-use closure preserves actual spend and unused amount');
$conflict=GiftCertificateLedger::balance($certificate,[['amount'=>'1000','state'=>'spent']]);
checkGift($conflict['reconciliation'] && $conflict['available']===0 && $conflict['status']==='redeemed','Historical issued and spent fails closed');
$conflict2=GiftCertificateLedger::balance($certificate,[['amount'=>'1000','state'=>'reserved'],['amount'=>'1000','state'=>'reserved']]);
checkGift($conflict2['reconciliation'] && $conflict2['available']===0,'Historical multiple reservations fail closed');
$expired=GiftCertificateLedger::balance(array_replace($certificate,['current_day'=>'2026-12-27']),$allocations);
checkGift($expired['status']==='expired' && $expired['remaining']===500000 && $expired['available']===0,'Expired remainder retained but not spendable');
$legacy=GiftCertificateLedger::balance(array_replace($certificate,['status'=>'redeemed']),[]);
checkGift($legacy['status']==='redeemed' && $legacy['legacy'] && $legacy['remaining']===0,'Legacy redeemed balance zero without allocations');
checkGift(GiftCertificateLedger::money(GiftCertificateLedger::cents('123.45'))==='123.45','Decimal cents round trip');
echo "Token/route/balance checks passed; no database used.\n";
