<?php

namespace App\Api\V1\Controller;

use App\Auth\GiftCertificateToken;
use App\Config\Database;
use App\Service\GiftCertificateLedger;
use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

class GiftCertificateController extends AbstractController
{
    protected function database(): \PDO
    {
        return Database::connect();
    }

    protected function json(mixed $data, int $status = 200): JsonResponse
    {
        $response = parent::json($data, $status);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    private function actor(Request $request): int
    {
        $user = $this->requireAuth($request);
        $id = $user['user_id'] ?? null;
        if (!is_int($id) || $id <= 0) throw new \RuntimeException('Требуется авторизация', 401);
        return $id;
    }

    private function dbError(): JsonResponse
    {
        return $this->error('Реестр сертификатов недоступен. Проверьте подключение и миграции БД 007/008.', 503);
    }

    private function amount(mixed $value): ?string
    {
        if (is_int($value)) $value = (string)$value;
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?\z/', $value)) return null;
        $amount = GiftCertificateLedger::cents($value);
        return $amount > 0 ? GiftCertificateLedger::money($amount) : null;
    }

    private function optionalText(array $data, string $field, int $max): ?string
    {
        $value = $data[$field] ?? null;
        if ($value === null || $value === '') return null;
        if (!is_string($value)) throw new \InvalidArgumentException('Некорректное текстовое поле');
        $value = trim($value);
        if ($value === '') return null;
        if (!preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]{1,' . $max . '}\z/u', $value)) {
            throw new \InvalidArgumentException('Слишком длинное или некорректное текстовое поле');
        }
        return $value;
    }

    private function balanceFields(array $row, array $allocations): array
    {
        $balance = GiftCertificateLedger::balance($row,$allocations);
        $fields = ['status'=>$balance['status'],'legacy_spent'=>$balance['legacy'],'reconciliation_required'=>$balance['reconciliation']];
        foreach (['remaining','reserved','available','spent','unused'] as $name) {
            $fields[$name.'_amount'] = GiftCertificateLedger::money($balance[$name]);
        }
        return $fields;
    }

    private function present(GiftCertificateLedger $ledger, array $row): array
    {
        $allocations = $ledger->allocations((int)$row['id']);
        $result = [
            'id' => (int)$row['id'],
            'amount' => (string)$row['amount'],
            'recipient' => $row['recipient'],
            'comment' => $row['comment'],
            'issued_at' => $row['issued_at'],
            'expires_on' => $row['expires_on'],
            'issued_by' => (int)$row['issued_by'],
            'redeemed_at' => $row['redeemed_at'],
            'redeemed_by' => $row['redeemed_by'] === null ? null : (int)$row['redeemed_by'],
            'code_suffix' => substr($row['public_code'], -4),
            'history' => array_map(static fn(array $a) => [
                'id'=>(int)$a['id'], 'record_id'=>$a['record_id']===null?null:(int)$a['record_id'],
                'record_ref'=>$a['record_ref']===null?null:(int)$a['record_ref'],
                'source'=>$a['source'],'amount'=>(string)$a['amount'],'state'=>$a['state'],
                'created_at'=>$a['created_at'],'updated_at'=>$a['updated_at'],
                'spent_at'=>$a['spent_at'],'released_at'=>$a['released_at'],
            ],$allocations),
        ] + $this->balanceFields($row,$allocations);
        // Closed, expired or historically conflicting certificates remain
        // verifiable but are not printable/redeemable.
        if ($result['status'] === 'issued' && !$result['reconciliation_required']) {
            $result['code'] = $row['public_code'];
            $result['qr'] = GiftCertificateToken::make($row['public_code'], $row['auth_key']);
        }
        return $result;
    }

    public function list(Request $request): JsonResponse
    {
        try { $this->actor($request); } catch (\RuntimeException $e) { return $this->error('Требуется авторизация', 401); }
        try {
            $db=$this->database();
            $rows=$db->query("SELECT id, amount, recipient, status, issued_at, DATE_ADD(DATE(issued_at), INTERVAL 3 MONTH) AS expires_on,
                CURRENT_DATE() AS current_day, redeemed_at, RIGHT(public_code, 4) AS code_suffix FROM gift_certificates ORDER BY id DESC")->fetchAll();
            $allocations=$db->query("SELECT gift_certificate_id, amount, state FROM gift_certificate_allocations WHERE state IN ('reserved','spent')")->fetchAll();
            $byCert=[];
            foreach($allocations as $row) $byCert[(int)$row['gift_certificate_id']][]=$row;
            foreach($rows as &$row) {
                $row=array_replace($row,$this->balanceFields($row,$byCert[(int)$row['id']]??[]));
                unset($row['current_day']);
            }
            unset($row);
            return $this->success($rows);
        } catch (\PDOException $e) { return $this->dbError(); }
    }

    public function create(Request $request): JsonResponse
    {
        try { $actor=$this->actor($request); } catch (\RuntimeException $e) { return $this->error('Требуется авторизация',401); }
        $data=$this->getJson($request);
        $amount=$this->amount($data['amount']??null);
        if ($amount===null) return $this->error('Укажите положительный номинал в рублях (до двух знаков после запятой)',422);
        try {
            $recipient=$this->optionalText($data,'recipient',100);
            $comment=$this->optionalText($data,'comment',500);
        } catch (\InvalidArgumentException $e) { return $this->error($e->getMessage(),422); }
        $db=null;
        try {
            $db=$this->database();
            $db->beginTransaction();
            $ledger=new GiftCertificateLedger($db);
            for($attempt=0;$attempt<3;$attempt++){
                $code=GiftCertificateToken::newCode();
                $key=GiftCertificateToken::newKey();
                try {
                    $stmt=$db->prepare('INSERT INTO gift_certificates (public_code, auth_key, amount, recipient, comment, issued_by)
                        VALUES (:code, :key, :amount, :recipient, :comment, :actor)');
                    $stmt->execute([':code'=>$code,':key'=>$key,':amount'=>$amount,':recipient'=>$recipient,':comment'=>$comment,':actor'=>$actor]);
                    $row=$ledger->byId((int)$db->lastInsertId());
                    if(!$row) throw new \PDOException('Issued row unavailable');
                    // Preparing the ledger response is part of issuance. A missing migration rolls back.
                    $result=$this->present($ledger,$row);
                    $db->commit();
                    return $this->success($result,'Сертификат выпущен',201);
                } catch(\PDOException $e) { if(($e->errorInfo[1]??null)!==1062) throw $e; }
            }
            $db->rollBack();
            return $this->error('Не удалось создать уникальный код. Повторите попытку.',503);
        } catch(\PDOException $e) {
            if($db && $db->inTransaction()) $db->rollBack();
            return $this->dbError();
        }
    }

    public function detail(Request $request,array $params): JsonResponse
    {
        try { $this->actor($request); } catch(\RuntimeException $e){return $this->error('Требуется авторизация',401);}
        try{$id=GiftCertificateLedger::parseId($params['id']??null);}catch(\InvalidArgumentException $e){return $this->error('Некорректный номер сертификата',422);}
        if($id===null)return $this->error('Некорректный номер сертификата',422);
        try{
            $ledger=new GiftCertificateLedger($this->database());
            $row=$ledger->byId($id);
            return $row?$this->success($this->present($ledger,$row)):$this->error('Сертификат не найден',404);
        }catch(\PDOException $e){return $this->dbError();}
    }

    private function proof(Request $request): ?array
    {
        $value=$this->getJson($request)['code']??null;
        return is_string($value)?GiftCertificateToken::parse($value):null;
    }

    private function verifyProof(GiftCertificateLedger $ledger,array $proof,bool $lock=false): ?array
    {
        $row=$ledger->byCode($proof['code'],$lock);
        return $row && GiftCertificateToken::verify($proof,$row['public_code'],$row['auth_key'])?$row:null;
    }

    public function lookup(Request $request): JsonResponse
    {
        try { $this->actor($request); }catch(\RuntimeException $e){return $this->error('Требуется авторизация',401);}
        $proof=$this->proof($request);
        if($proof===null)return $this->error('Неверный формат QR или кода сертификата',422);
        try{
            $ledger=new GiftCertificateLedger($this->database());
            $row=$this->verifyProof($ledger,$proof);
            return $row?$this->success($this->present($ledger,$row)):$this->error('Сертификат не найден или подпись неверна',404);
        }catch(\PDOException $e){return $this->dbError();}
    }

    public function redeem(Request $request): JsonResponse
    {
        try { $actor=$this->actor($request); }catch(\RuntimeException $e){return $this->error('Требуется авторизация',401);}
        $proof=$this->proof($request);
        if($proof===null)return $this->error('Неверный формат QR или кода сертификата',422);
        $data=$this->getJson($request);
        $amount=$this->amount($data['amount']??null);
        if($amount===null)return $this->error('Укажите сумму списания',422);
        $requestKey=$data['request_key']??null;
        if(!is_string($requestKey)||!preg_match('/\A[0-9a-fA-F]{32}\z/',$requestKey))return $this->error('Подтвердите списание заново',422);
        $requestKey=strtoupper($requestKey);
        $db=null;
        try{
            $db=$this->database();
            $db->beginTransaction();
            $ledger=new GiftCertificateLedger($db);
            $row=$this->verifyProof($ledger,$proof,true);
            if(!$row){$db->rollBack();return $this->error('Сертификат не найден или подпись неверна',404);}
            $ledger->manualSpend($row,GiftCertificateLedger::cents($amount),$actor,$requestKey);
            $updated=$ledger->byId((int)$row['id']);
            if(!$updated)throw new \PDOException('Updated row unavailable');
            $result=$this->present($ledger,$updated);
            $db->commit();
            return $this->success($result,'Сертификат погашен');
        }catch(\DomainException $e){
            if($db && $db->inTransaction())$db->rollBack();
            return $this->error($e->getMessage(),409);
        }catch(\PDOException $e){
            if($db && $db->inTransaction())$db->rollBack();
            return $this->dbError();
        }
    }
}
