<?php

namespace App\Service;

use PDO;

/**
 * Certificate balance ledger. All writes require a transaction; callers modifying a
 * record lock that record first, then certificate rows in ascending id order.
 * Certificate-only actions never lock records. Allocation locks are current reads.
 */
final class GiftCertificateLedger
{
    private const EXPIRY = 'DATE_ADD(DATE(issued_at), INTERVAL 3 MONTH)';
    private const CERT_FIELDS = 'id, public_code, auth_key, amount, recipient, comment, status, issued_at, issued_by, redeemed_at, redeemed_by, '
        . self::EXPIRY . ' AS expires_on, CURRENT_DATE() AS current_day';
    private const VALID_CERT = "status = 'issued' AND " . self::EXPIRY . ' >= CURRENT_DATE()';

    public function __construct(private PDO $db) {}

    public static function cents(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[0-9]{1,8}(?:\.[0-9]{1,2})?\z/', (string)$value)) {
            throw new \InvalidArgumentException('Укажите сумму с точностью до копеек');
        }
        [$whole, $fraction] = array_pad(explode('.', (string)$value, 2), 2, '');
        return (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
    }

    public static function money(int $value): string
    {
        return intdiv($value, 100) . '.' . str_pad((string)($value % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function parseId(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value)
            || (int)$value > 4294967295) {
            throw new \InvalidArgumentException('Некорректный сертификат');
        }
        return (int)$value;
    }

    private function transaction(): void
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Certificate write requires a transaction');
    }

    public function byId(int $id, bool $lock = false): ?array
    {
        if ($lock) $this->transaction();
        $stmt = $this->db->prepare('SELECT ' . self::CERT_FIELDS . ' FROM gift_certificates WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function byCode(string $code, bool $lock = false): ?array
    {
        if ($lock) $this->transaction();
        $stmt = $this->db->prepare('SELECT ' . self::CERT_FIELDS . ' FROM gift_certificates WHERE public_code = :code' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':code' => $code]);
        return $stmt->fetch() ?: null;
    }

    public function allocations(int $certificateId, bool $lock = false): array
    {
        if ($lock) $this->transaction();
        $stmt = $this->db->prepare('SELECT id, gift_certificate_id, record_id, record_ref, source, amount, state, created_at, updated_at, created_by, spent_at, spent_by, released_at, released_by
            FROM gift_certificate_allocations WHERE gift_certificate_id = :id ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $certificateId]);
        return $stmt->fetchAll();
    }

    public function forRecord(int $recordId, bool $lock = false): ?array
    {
        if ($lock) $this->transaction();
        $stmt = $this->db->prepare('SELECT id, gift_certificate_id, record_id, amount, state FROM gift_certificate_allocations WHERE record_id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([':id' => $recordId]);
        return $stmt->fetch() ?: null;
    }

    public function recordSummary(int $recordId): array
    {
        $stmt = $this->db->prepare("SELECT a.gift_certificate_id, a.amount AS gift_certificate_amount, a.state AS gift_certificate_state,
            c.amount AS gift_certificate_nominal, RIGHT(c.public_code, 4) AS gift_certificate_suffix, c.status AS raw_gift_status,
            DATE_ADD(DATE(c.issued_at), INTERVAL 3 MONTH) AS gift_certificate_expires_on,
            CASE WHEN c.status = 'redeemed' THEN 'redeemed' WHEN DATE_ADD(DATE(c.issued_at), INTERVAL 3 MONTH) < CURRENT_DATE() THEN 'expired' ELSE 'issued' END AS gift_certificate_status,
            CASE WHEN a.state IN ('reserved','spent') THEN a.amount ELSE 0 END AS gift_certificate_covered_amount
            FROM gift_certificate_allocations a JOIN gift_certificates c ON c.id = a.gift_certificate_id WHERE a.record_id = :id");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch();
        if (!$row) return ['gift_certificate_id' => null, 'gift_certificate_amount' => '0.00',
            'gift_certificate_state' => null, 'gift_certificate_covered_amount' => '0.00',
            'gift_certificate_nominal' => null, 'gift_certificate_suffix' => null,
            'gift_certificate_expires_on' => null, 'gift_certificate_status' => null,
            'gift_certificate_reconciliation_required' => false];
        $stmt=$this->db->prepare("SELECT SUM(state='spent') spent_count, SUM(state='reserved') reserved_count
            FROM gift_certificate_allocations WHERE gift_certificate_id=?");
        $stmt->execute([(int)$row['gift_certificate_id']]);
        $counts=$stmt->fetch();
        $spent=(int)$counts['spent_count'];
        $reserved=(int)$counts['reserved_count'];
        $closed=$row['raw_gift_status']==='redeemed' || $spent>0;
        if ($closed) $row['gift_certificate_status']='redeemed';
        $row['gift_certificate_reconciliation_required']=($row['raw_gift_status']==='issued' && $spent>0)
            || $reserved>1 || ($closed && $reserved>0);
        unset($row['raw_gift_status']);
        return $row;
    }

    public static function balance(array $certificate, array $allocations): array
    {
        $nominal = self::cents($certificate['amount']);
        $spent = 0;
        $reserved = 0;
        $spentCount = 0;
        $reservedCount = 0;
        foreach ($allocations as $row) {
            if ($row['state'] === 'spent') {
                $spent += self::cents($row['amount']);
                $spentCount++;
            }
            if ($row['state'] === 'reserved') {
                $reserved += self::cents($row['amount']);
                $reservedCount++;
            }
        }
        // Pre-ledger redemption used the full nominal. A new one-use closure may
        // have a smaller actual spend: keep that amount and the unused difference.
        $legacy = $certificate['status'] === 'redeemed' && $spentCount === 0;
        if ($legacy) $spent = $nominal;
        $closed = $certificate['status'] === 'redeemed' || $spentCount > 0;
        // An older partially used or multiply reserved certificate must be
        // reconciled, never auto-reused/released by the new policy.
        $reconciliation = ($certificate['status'] === 'issued' && $spentCount > 0)
            || $reservedCount > 1 || ($closed && $reservedCount > 0);
        $remaining = $closed ? 0 : max(0, $nominal - $spent);
        $unused = $closed ? max(0, $nominal - $spent) : 0;
        $expired = $certificate['expires_on'] < $certificate['current_day'];
        $status = $closed ? 'redeemed' : ($expired ? 'expired' : 'issued');
        // A single active booking exclusively reserves the entire certificate,
        // even when its actual covered amount is smaller than the nominal.
        $available = $status === 'issued' && $reservedCount === 0 && !$reconciliation ? $remaining : 0;
        return ['nominal'=>$nominal,'spent'=>$spent,'reserved'=>$reserved,'remaining'=>$remaining,
            'unused'=>$unused,'available'=>$available,'status'=>$status,'legacy'=>$legacy,
            'reserved_count'=>$reservedCount,'reconciliation'=>$reconciliation];
    }

    private function lockIds(array $ids): array
    {
        $locked = [];
        $ids = array_values(array_unique(array_filter($ids, fn($id) => $id !== null)));
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $row = $this->byId((int)$id, true);
            if (!$row) throw new \DomainException('Сертификат не найден', 409);
            $locked[(int)$id] = $row;
        }
        return $locked;
    }

    private function release(array $allocation, int $actor, bool $archive): void
    {
        if ($allocation['state'] === 'spent') throw new \DomainException('Списанный сертификат нельзя отменить или заменить', 409);
        if ($allocation['state'] === 'reserved') {
            $stmt = $this->db->prepare("UPDATE gift_certificate_allocations SET state='released', released_at=CURRENT_TIMESTAMP, released_by=:actor
                WHERE id=:id AND state='reserved'");
            $stmt->execute([':actor'=>$actor,'id'=>$allocation['id']]);
            if ($stmt->rowCount() !== 1) throw new \DomainException('Резерв изменился, обновите запись',409);
        }
        if ($archive) {
            $stmt = $this->db->prepare("UPDATE gift_certificate_allocations SET record_id=NULL WHERE id=:id AND state='released'");
            $stmt->execute([':id'=>$allocation['id']]);
        }
    }

    // Cancellation keeps a released audit link; explicit unlink/change archives it.
    public function releaseRecord(int $recordId, int $actor, bool $archive = false): void
    {
        $this->transaction();
        $allocation = $this->forRecord($recordId);
        if (!$allocation) return;
        $this->lockIds([(int)$allocation['gift_certificate_id']]);
        $current = $this->forRecord($recordId,true);
        if ($current) $this->release($current,$actor,$archive);
    }

    /** Create/update one booking reservation; a status-only completion uses its saved coverage. */
    public function reserveRecord(int $recordId, ?int $certificateId, int $price, ?string $visitDate,
        int $actor, bool $recalculate, ?int $expected = null): int
    {
        $this->transaction();
        $previous = $this->forRecord($recordId);
        $locked = $this->lockIds([$previous ? (int)$previous['gift_certificate_id'] : null, $certificateId]);
        $current = $this->forRecord($recordId,true);
        if ($current && $current['state'] === 'spent') {
            if ($certificateId !== (int)$current['gift_certificate_id']) throw new \DomainException('Списанный сертификат нельзя заменить',409);
            return self::cents($current['amount']);
        }
        if ($certificateId === null) {
            if ($current) $this->release($current,$actor,true);
            return 0;
        }
        $certificate = $locked[$certificateId];
        $rows = $this->allocations($certificateId,true);
        $balance = self::balance($certificate,$rows);
        if ($balance['reconciliation']) throw new \DomainException('Сертификат требует сверки истории или резервов. Новое использование недоступно.',409);
        if ($balance['status'] !== 'issued') throw new \DomainException('Сертификат погашен или просрочен',409);
        if ($visitDate && $visitDate > $certificate['expires_on']) throw new \InvalidArgumentException('Дата визита позже срока действия сертификата');
        $same = $current && $current['state'] === 'reserved' && (int)$current['gift_certificate_id'] === $certificateId;
        $own = $same ? self::cents($current['amount']) : 0;
        if (!$same && $balance['reserved_count'] > 0) {
            throw new \DomainException('Сертификат уже зарезервирован для другой записи',409);
        }
        $usable = $same ? $balance['remaining'] : $balance['available'];
        $coverage = $same && !$recalculate ? $own : min($price, $usable);
        if ($coverage <= 0 || $coverage > $price || $coverage > $usable) {
            throw new \DomainException('Сертификат недоступен для этой записи',409);
        }
        if ($expected !== null && $expected !== $coverage) throw new \DomainException('Остаток сертификата изменился. Откройте запись заново и проверьте доплату.',409);
        if ($same) {
            if ($coverage !== $own) {
                $stmt = $this->db->prepare("UPDATE gift_certificate_allocations a JOIN gift_certificates c ON c.id=a.gift_certificate_id
                    SET a.amount=:amount WHERE a.id=:allocation AND a.state='reserved' AND c.status='issued'
                    AND DATE_ADD(DATE(c.issued_at), INTERVAL 3 MONTH)>=CURRENT_DATE()");
                $stmt->execute([':amount'=>self::money($coverage),':allocation'=>$current['id']]);
                if ($stmt->rowCount()!==1) throw new \DomainException('Срок сертификата истёк, резерв не изменён',409);
            }
            return $coverage;
        }
        if ($current) $this->release($current,$actor,true);
        $stmt = $this->db->prepare("INSERT INTO gift_certificate_allocations
            (gift_certificate_id, record_id, record_ref, source, amount, state, created_by)
            SELECT id,:record_id,:record_ref,'visit',:amount,'reserved',:actor FROM gift_certificates
            WHERE id=:certificate AND " . self::VALID_CERT);
        $stmt->execute([':record_id'=>$recordId,':record_ref'=>$recordId,':amount'=>self::money($coverage),
            ':actor'=>$actor,':certificate'=>$certificateId]);
        if ($stmt->rowCount()!==1) throw new \DomainException('Срок сертификата истёк, резерв не создан',409);
        return $coverage;
    }

    private function closeAfterSpend(int $certificateId, int $actor): void
    {
        $stmt = $this->db->prepare("UPDATE gift_certificates SET status='redeemed', redeemed_at=CURRENT_TIMESTAMP, redeemed_by=:actor WHERE id=:id AND status='issued'");
        $stmt->execute([':actor'=>$actor,':id'=>$certificateId]);
        if ($stmt->rowCount()!==1) throw new \DomainException('Статус сертификата изменился',409);
    }

    public function spendReserved(int $recordId, int $actor): void
    {
        $this->transaction();
        $initial = $this->forRecord($recordId);
        if (!$initial) return;
        $certificateId = (int)$initial['gift_certificate_id'];
        $certificate = $this->lockIds([$certificateId])[$certificateId];
        $rows = $this->allocations($certificateId,true);
        $current = $this->forRecord($recordId,true);
        if (!$current || $current['state'] !== 'reserved') throw new \DomainException('Нет действующего резерва для записи',409);
        $balance = self::balance($certificate,$rows);
        $amount = self::cents($current['amount']);
        if ($balance['reconciliation'] || $balance['reserved_count'] !== 1) throw new \DomainException('Сертификат требует сверки истории или резервов. Новое использование недоступно.',409);
        if ($balance['status'] !== 'issued' || $amount > $balance['remaining']) throw new \DomainException('Сертификат погашен или просрочен',409);
        $stmt = $this->db->prepare("UPDATE gift_certificate_allocations a JOIN gift_certificates c ON c.id=a.gift_certificate_id
            SET a.state='spent', a.spent_at=CURRENT_TIMESTAMP, a.spent_by=:actor
            WHERE a.id=:id AND a.state='reserved' AND c.status='issued'
            AND DATE_ADD(DATE(c.issued_at), INTERVAL 3 MONTH)>=CURRENT_DATE()");
        $stmt->execute([':actor'=>$actor,':id'=>$current['id']]);
        if ($stmt->rowCount()!==1) throw new \DomainException('Срок сертификата истёк или резерв изменился',409);
        $this->closeAfterSpend($certificateId,$actor);
    }

    /** Certificate row must already be locked by the proof-verifying caller. */
    public function manualSpend(array $certificate, int $amount, int $actor, string $requestKey): void
    {
        $this->transaction();
        $id = (int)$certificate['id'];
        // Replay of the same confirmed request returns its outcome, never spends twice.
        $stmt=$this->db->prepare('SELECT gift_certificate_id, amount, source, state FROM gift_certificate_allocations WHERE request_key=:key FOR UPDATE');
        $stmt->execute([':key'=>$requestKey]);
        $prior=$stmt->fetch();
        if ($prior) {
            if ((int)$prior['gift_certificate_id']!==$id || self::cents($prior['amount'])!==$amount || $prior['source']!=='manual' || $prior['state']!=='spent') {
                throw new \DomainException('Ключ операции уже использован для другого списания',409);
            }
            return;
        }
        $balance = self::balance($certificate,$this->allocations($id,true));
        if ($balance['reconciliation']) throw new \DomainException('Сертификат требует сверки истории или резервов. Новое использование недоступно.',409);
        if ($balance['status'] === 'expired') throw new \DomainException('Срок действия сертификата истёк',409);
        if ($balance['status'] === 'redeemed') throw new \DomainException('Сертификат уже погашен',409);
        if ($balance['reserved_count'] > 0) throw new \DomainException('Сертификат уже зарезервирован для записи. Ручное списание недоступно.',409);
        if ($amount <= 0 || $amount > $balance['available']) throw new \DomainException('Сумма превышает доступную сумму: '.self::money($balance['available']).' ₽.',409);
        $stmt = $this->db->prepare("INSERT INTO gift_certificate_allocations
            (gift_certificate_id, record_id, record_ref, source, request_key, amount, state, created_by, spent_at, spent_by)
            SELECT id,NULL,NULL,'manual',:request_key,:amount,'spent',:creator,CURRENT_TIMESTAMP,:spender FROM gift_certificates
            WHERE id=:id AND " . self::VALID_CERT);
        $stmt->execute([':request_key'=>$requestKey,':amount'=>self::money($amount),':creator'=>$actor,':spender'=>$actor,':id'=>$id]);
        if ($stmt->rowCount()!==1) throw new \DomainException('Срок действия сертификата истёк',409);
        $this->closeAfterSpend($id,$actor);
    }
}
