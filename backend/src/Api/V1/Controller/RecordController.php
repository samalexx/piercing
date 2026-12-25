<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;
use App\Service\GiftCertificateLedger;

class RecordController extends AbstractController
{
    private const CONSENT_OPTIONS = [null, 'not_required', 'written', 'in_person'];

    // Проверяем по сохранённой стоимости после скидки, в той же транзакции.
    private function savePayments(\PDO $db, int $id, array $data, bool $completing = false): void
    {
        $stmt = $db->prepare('SELECT status, total_price, prepayment_status, prepayment, prepayment_method, payment_method, second_payment_method, second_payment_amount
                              FROM records WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new \InvalidArgumentException('Запись не найдена');
        }

        $values = array_replace($row, array_intersect_key($data, array_flip([
            'prepayment', 'prepayment_status', 'prepayment_method', 'payment_method', 'second_payment_method', 'second_payment_amount'
        ])));
        $advance = self::cents($values['prepayment']);
        $policy = $advance && $row['status'] === 'cancelled' ? $values['prepayment_status'] : null;
        if ($advance && $row['prepayment_status'] === 'refunded' && !isset($data['prepayment_status'])) {
            $policy = 'refunded';
        }
        $historicalRefund = $policy === 'refunded' && $row['prepayment_status'] === 'refunded';
        if (!$historicalRefund && !in_array($policy, [null, 'refundable', 'non_refundable'], true)) {
            throw new \InvalidArgumentException('Неизвестный статус предоплаты');
        }
        if ($row['status'] === 'cancelled' && $advance && !$policy) {
            throw new \InvalidArgumentException('Укажите, что происходит с предоплатой');
        }
        $allocation = (new GiftCertificateLedger($db))->forRecord($id);
        $covered = $allocation && in_array($allocation['state'], ['reserved','spent'], true)
            ? GiftCertificateLedger::cents($allocation['amount']) : 0;
        $balance = self::cents($row['total_price']) - $covered - ($policy === 'refunded' ? 0 : $advance);
        $second = self::cents($values['second_payment_amount']);
        if ($balance < 0) {
            throw new \InvalidArgumentException($covered ? 'Предоплата больше доплаты после сертификата' : 'Предоплата больше стоимости услуг после скидки');
        }
        foreach (['prepayment_method', 'payment_method', 'second_payment_method'] as $field) {
            if (!in_array($values[$field], [null, 'cash', 'transfer'], true)) {
                throw new \InvalidArgumentException('Неизвестный способ оплаты');
            }
        }
        if ($advance && !$values['prepayment_method']) {
            throw new \InvalidArgumentException('Выберите способ предоплаты');
        }
        if ($completing && $balance > 0 && !$values['payment_method']) {
            throw new \InvalidArgumentException('Выберите способ оплаты для завершения');
        }
        if ($second || $values['second_payment_method']) {
            if (!$second || $second >= $balance) {
                throw new \InvalidArgumentException('Обе части оплаты должны быть больше нуля');
            }
            if (!$values['payment_method'] || !$values['second_payment_method']
                || $values['second_payment_method'] === $values['payment_method']) {
                throw new \InvalidArgumentException('Выберите два разных способа оплаты');
            }
        }
        $stmt = $db->prepare('UPDATE records SET prepayment = ?, prepayment_status = ?, prepayment_method = ?, payment_method = ?,
                              second_payment_method = ?, second_payment_amount = ? WHERE id = ?');
        $stmt->execute([
            $values['prepayment'],
            $policy,
            $advance ? $values['prepayment_method'] : null,
            $balance ? $values['payment_method'] : null,
            $values['second_payment_method'],
            $values['second_payment_amount'],
            $id,
        ]);
    }

    private static function cents(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value) && !is_float($value))
            || !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', (string)$value)) {
            throw new \InvalidArgumentException('Введите неотрицательную сумму с точностью до копеек');
        }
        return (int)round((float)$value * 100);
    }

    private static function giftActor(array $user): int
    {
        $id = $user['user_id'] ?? null;
        if (!is_int($id) || $id <= 0) throw new \InvalidArgumentException('Требуется авторизация для работы с сертификатом');
        return $id;
    }

    /** Called under the record transaction, after recalculating discounted service price. */
    private function syncCertificate(\PDO $db, int $id, array $data, array $user, ?string $previousStatus, bool $completing): int
    {
        $ledger = new GiftCertificateLedger($db);
        $allocation = $ledger->forRecord($id);
        $explicit = array_key_exists('gift_certificate_id',$data);
        if (!$allocation && !$explicit) return 0;
        $desired = $explicit ? GiftCertificateLedger::parseId($data['gift_certificate_id']) : ($allocation ? (int)$allocation['gift_certificate_id'] : null);
        if ($completing && ($explicit && $desired !== ($allocation ? (int)$allocation['gift_certificate_id'] : null)
            || $allocation && array_key_exists('items',$data))) {
            throw new \DomainException('Измените сертификат или услуги в записи до подтверждения завершения',409);
        }
        if (!$allocation && $desired === null) return 0;
        $actor = self::giftActor($user);
        $stmt = $db->prepare('SELECT status, total_price, record_date FROM records WHERE id=? FOR UPDATE');
        $stmt->execute([$id]);
        $record = $stmt->fetch();
        if (!$record) throw new \InvalidArgumentException('Запись не найдена');
        if ($record['status'] === 'cancelled') {
            if ($desired !== null && (!$allocation || $desired !== (int)$allocation['gift_certificate_id'])) {
                throw new \InvalidArgumentException('Сначала верните запись в активные');
            }
            if ($allocation) $ledger->releaseRecord($id,$actor,$explicit && $desired===null);
            return 0;
        }
        if ($previousStatus === 'completed' && $desired!==null) throw new \DomainException('Нельзя привязать сертификат задним числом к завершённой записи',409);
        if ($completing && $previousStatus === 'cancelled' && $desired!==null) {
            throw new \InvalidArgumentException('Сначала верните запись в активные и подтвердите резерв сертификата');
        }
        $expected = array_key_exists('gift_certificate_expected_amount',$data) && $data['gift_certificate_expected_amount']!==null
            ? self::cents($data['gift_certificate_expected_amount']) : null;
        return $ledger->reserveRecord($id,$desired,self::cents($record['total_price']),$record['record_date'],$actor,
            !$completing && (isset($data['items']) || !$allocation || $desired!==(int)$allocation['gift_certificate_id']), $expected);
    }

    /** A spent visit has real paid history. Do not silently restore/alter it. */
    private function validateSpentEdit(\PDO $db, array $previous, array &$data): bool
    {
        $allocation = (new GiftCertificateLedger($db))->forRecord((int)$previous['id']);
        if (!$allocation || $allocation['state'] !== 'spent') return false;
        $blocked = 'Сертификат по этой записи уже списан. Изменять дату, услуги, оплату, сертификат или статус нельзя без отдельной операции возврата.';
        if (array_key_exists('status',$data) && $data['status'] !== $previous['status']) throw new \DomainException($blocked,409);
        if (array_key_exists('record_date',$data) && $data['record_date'] !== $previous['record_date']) throw new \DomainException($blocked,409);
        if (array_key_exists('gift_certificate_id',$data) && GiftCertificateLedger::parseId($data['gift_certificate_id']) !== (int)$allocation['gift_certificate_id']) throw new \DomainException($blocked,409);
        if (array_key_exists('items',$data)) {
            if (!is_array($data['items'])) throw new \DomainException($blocked,409);
            $stmt=$db->prepare('SELECT piercing_type_id, quantity FROM record_items WHERE record_id=?');
            $stmt->execute([(int)$previous['id']]);
            $normalize=static function(array $items): array {
                $out=[];
                foreach($items as $item) $out[]=(int)$item['piercing_type_id'].':'.(int)$item['quantity'];
                sort($out);
                return $out;
            };
            if ($normalize($stmt->fetchAll()) !== $normalize($data['items'])) throw new \DomainException($blocked,409);
            unset($data['items']); // keep stored price/discount snapshots on metadata-only edits
        }
        foreach (['prepayment','second_payment_amount'] as $field) {
            if(array_key_exists($field,$data) && self::cents($data[$field])!==self::cents($previous[$field]))throw new \DomainException($blocked,409);
        }
        foreach (['prepayment_status','prepayment_method','payment_method','second_payment_method'] as $field) {
            if(array_key_exists($field,$data) && $data[$field]!==$previous[$field])throw new \DomainException($blocked,409);
        }
        return true;
    }

    function list(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $db = Database::connect();
        $dateFrom = $request->query->get('date_from');
        $dateTo = $request->query->get('date_to');
        $search = $request->query->get('search');
        $status = $request->query->get('status', 'active');

        $sql = '
            SELECT r.id, r.client_name, r.description, r.record_date, r.record_time,
                   r.platform_id, p.name as platform_name, r.platform_user,
                   r.total_price, r.total_master_income, r.prepayment_status, r.prepayment, r.prepayment_method, r.payment_method,
                   r.second_payment_method, r.second_payment_amount,
                   r.pricing_period_id, pp.name as period_name,
                   r.status, r.parent_consent, r.created_at
            FROM records r
            LEFT JOIN platforms p ON p.id = r.platform_id
            LEFT JOIN pricing_periods pp ON pp.id = r.pricing_period_id
            WHERE 1=1
        ';
        $bindings = [];

        if ($status === 'active') {
            $sql .= ' AND r.status IN (:status_active, :status_clarification)';
            $bindings[':status_active'] = 'active';
            $bindings[':status_clarification'] = 'clarification';
        } elseif (in_array($status, ['completed', 'cancelled'], true)) {
            $sql .= ' AND r.status = :status';
            $bindings[':status'] = $status;
        }

        if ($dateFrom) {
            $sql .= ' AND r.record_date >= :date_from';
            $bindings[':date_from'] = $dateFrom;
        }
        if ($dateTo) {
            $sql .= ' AND r.record_date <= :date_to';
            $bindings[':date_to'] = $dateTo;
        }
        if ($search) {
            $sql .= ' AND r.client_name LIKE :search';
            $bindings[':search'] = '%' . $search . '%';
        }

        $sql .= ' ORDER BY r.record_date IS NULL, r.record_date DESC, r.created_at DESC';

        $stmt = $db->prepare($sql);
        $stmt->execute($bindings);
        $records = $stmt->fetchAll();

        foreach ($records as &$record) {
            $stmt = $db->prepare('
                SELECT ri.id, ri.piercing_type_id, ri.quantity, pt.name as piercing_type_name,
                       ri.price_snapshot
                FROM record_items ri
                JOIN piercing_types pt ON pt.id = ri.piercing_type_id
                WHERE ri.record_id = :record_id
                ORDER BY pt.name ASC
            ');
            $stmt->execute([':record_id' => $record['id']]);
            $record['items'] = $stmt->fetchAll();
            $record += (new GiftCertificateLedger($db))->recordSummary((int)$record['id']);
        }
        unset($record);

        return $this->success($records);
    }

    function create(Request $request): JsonResponse
    {
        try { $user = $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $data = $this->getJson($request);
        if (!in_array($data['parent_consent'] ?? null, self::CONSENT_OPTIONS, true)) {
            return $this->error('Неизвестный вариант согласия родителя', 422);
        }
        $missing = validateRequired($data, ['client_name', 'items']);
        if (fill($missing)) return $this->error('Missing fields: ' . implode(', ', $missing));

        if (!is_array($data['items']) || empty($data['items'])) {
            return $this->error('At least one piercing item is required');
        }

        $db = Database::connect();

        // Find active pricing period (for discount only) — only if record_date is provided
        $periodId = null;
        $discountPercent = 0;
        $recordDate = $data['record_date'] ?? null;
        if ($recordDate) {
            $stmt = $db->prepare('
                SELECT id, discount_percent FROM pricing_periods
                WHERE start_date <= :date_start AND (end_date IS NULL OR end_date >= :date_end)
                ORDER BY start_date DESC
                LIMIT 1
            ');
            $stmt->execute([':date_start' => $recordDate, ':date_end' => $recordDate]);
            $period = $stmt->fetch();
            if ($period) {
                $periodId = (int)$period['id'];
                $discountPercent = (float)$period['discount_percent'];
            }
        }

        $db->beginTransaction();
        try {
            // Auto-set status: clarification if no date+time, active if both present
            $recordTime = $data['record_time'] ?? null;
            $status = ($recordDate && $recordTime) ? 'active' : 'clarification';

            $stmt = $db->prepare('
                INSERT INTO records (client_name, description, record_date, record_time, platform_id, platform_user, total_price, total_master_income, pricing_period_id, status, parent_consent)
                VALUES (:client_name, :description, :record_date, :record_time, :platform_id, :platform_user, 0, 0, :period_id, :status, :parent_consent)
            ');
            $stmt->execute([
                ':client_name'   => sanitize($data['client_name']),
                ':description'   => !empty($data['description']) ? sanitize($data['description']) : null,
                ':record_date'   => !empty($data['record_date']) ? $data['record_date'] : null,
                ':record_time'   => !empty($data['record_time']) ? $data['record_time'] : null,
                ':platform_id'   => !empty($data['platform_id']) ? (int)$data['platform_id'] : null,
                ':platform_user' => !empty($data['platform_user']) ? sanitize($data['platform_user']) : null,
                ':period_id'     => $periodId,
                ':status'        => $status,
                ':parent_consent' => $data['parent_consent'] ?? null,
            ]);
            $recordId = (int)$db->lastInsertId();

            $totalPrice = 0;

            $stmtItem = $db->prepare('
                INSERT INTO record_items (record_id, piercing_type_id, quantity, price_snapshot, master_percentage_snapshot)
                VALUES (:record_id, :piercing_type_id, :quantity, :price_snapshot, 0)
            ');

            foreach ($data['items'] as $item) {
                $piercingTypeId = (int)$item['piercing_type_id'];
                $quantity = isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1;

                // Always use default_price from piercing_types
                $stmtDef = $db->prepare('SELECT default_price FROM piercing_types WHERE id = :pt_id');
                $stmtDef->execute([':pt_id' => $piercingTypeId]);
                $defData = $stmtDef->fetch();
                $priceSnapshot = $defData ? (float)$defData['default_price'] : 0;

                $stmtItem->execute([
                    ':record_id'                => $recordId,
                    ':piercing_type_id'         => $piercingTypeId,
                    ':quantity'                 => $quantity,
                    ':price_snapshot'           => $priceSnapshot,
                ]);

                $totalPrice += $priceSnapshot * $quantity;
            }

            // Apply period discount
            if ($discountPercent > 0) {
                $discountMultiplier = 1 - ($discountPercent / 100);
                $totalPrice *= $discountMultiplier;
            }

            $stmt = $db->prepare('UPDATE records SET total_price = :tp, total_master_income = :tmi WHERE id = :id');
            $stmt->execute([
                ':tp'  => round($totalPrice, 2),
                ':tmi' => round($totalPrice, 2),
                ':id'  => $recordId,
            ]);

            $this->syncCertificate($db,$recordId,$data,$user,null,false);
            $this->savePayments($db, $recordId, $data);
            $db->commit();

            $stmt = $db->prepare('SELECT * FROM records WHERE id = :id');
            $stmt->execute([':id' => $recordId]);
            $record = $stmt->fetch();

            $stmt = $db->prepare('
                SELECT ri.*, pt.name as piercing_type_name
                FROM record_items ri
                JOIN piercing_types pt ON pt.id = ri.piercing_type_id
                WHERE ri.record_id = :record_id
            ');
            $stmt->execute([':record_id' => $recordId]);
            $record['items'] = $stmt->fetchAll();

            $record += (new GiftCertificateLedger($db))->recordSummary($recordId);
            return $this->success($record, 'Record created');
        } catch (\DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->error($e->getMessage(),409);
        } catch (\InvalidArgumentException $e) {
            $db->rollBack();
            return $this->error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->error('Failed to create record: ' . $e->getMessage());
        }
    }

    function detail(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('
            SELECT r.*, p.name as platform_name, pp.name as period_name, pp.discount_percent
            FROM records r
            LEFT JOIN platforms p ON p.id = r.platform_id
            LEFT JOIN pricing_periods pp ON pp.id = r.pricing_period_id
            WHERE r.id = :id
        ');
        $stmt->execute([':id' => $id]);
        $record = $stmt->fetch();

        if (!$record) return $this->error('Record not found', 404);

        $stmt = $db->prepare('
            SELECT ri.*, pt.name as piercing_type_name
            FROM record_items ri
            JOIN piercing_types pt ON pt.id = ri.piercing_type_id
            WHERE ri.record_id = :record_id
        ');
        $stmt->execute([':record_id' => $id]);
        $record['items'] = $stmt->fetchAll();
        $record += (new GiftCertificateLedger($db))->recordSummary($id);

        return $this->success($record);
    }

    function update(Request $request, array $params): JsonResponse
    {
        try { $user = $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $data = $this->getJson($request);
        if (!in_array($data['parent_consent'] ?? null, self::CONSENT_OPTIONS, true)) {
            return $this->error('Неизвестный вариант согласия родителя', 422);
        }
        $db = Database::connect();

        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT * FROM records WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $previous = $stmt->fetch();
            if (!$previous) {
                $db->rollBack();
                return $this->error('Запись не найдена', 404);
            }
            if (array_key_exists('status', $data) && !in_array($data['status'], ['active', 'clarification', 'completed', 'cancelled'], true)) {
                throw new \InvalidArgumentException('Неизвестный статус записи');
            }
            $previousStatus=$previous['status'];
            $spentImmutable=$this->validateSpentEdit($db,$previous,$data);
            $completing = ($data['status'] ?? null) === 'completed' && $previousStatus !== 'completed';

            // Update scalar fields
            $fields = [];
            $bindings = [':id' => $id];
            foreach (['client_name', 'description', 'record_date', 'record_time', 'platform_id', 'platform_user', 'status', 'parent_consent'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = :$f";
                    $val = $data[$f];
                    if ($val === null) {
                        $bindings[":$f"] = null;
                    } else {
                        $bindings[":$f"] = ($f === 'client_name' || $f === 'platform_user' || $f === 'description') ? sanitize($val) : $val;
                    }
                }
            }

            if (isset($data['status']) && $previousStatus !== $data['status'] && $data['status'] !== 'cancelled') {
                $fields[] = 'total_master_income = total_price';
            }
            if (fill($fields)) {
                $sql = 'UPDATE records SET ' . implode(', ', $fields) . ' WHERE id = :id';
                $stmt = $db->prepare($sql);
                $stmt->execute($bindings);
            }

            // Update items if provided
            if (isset($data['items']) && is_array($data['items']) && !empty($data['items'])) {
                // Delete old items
                $stmt = $db->prepare('DELETE FROM record_items WHERE record_id = :record_id');
                $stmt->execute([':record_id' => $id]);

                // Find active pricing period for discount
                $recordDate = $data['record_date'] ?? null;
                $discountPercent = 0;
                if ($recordDate) {
                    $stmt = $db->prepare('
                        SELECT id, discount_percent FROM pricing_periods
                        WHERE start_date <= :date_start AND (end_date IS NULL OR end_date >= :date_end)
                        ORDER BY start_date DESC
                        LIMIT 1
                    ');
                    $stmt->execute([':date_start' => $recordDate, ':date_end' => $recordDate]);
                    $period = $stmt->fetch();
                    if ($period) {
                        $discountPercent = (float)$period['discount_percent'];
                    }
                }

                // Insert new items
                $stmtItem = $db->prepare('
                    INSERT INTO record_items (record_id, piercing_type_id, quantity, price_snapshot, master_percentage_snapshot)
                    VALUES (:record_id, :piercing_type_id, :quantity, :price_snapshot, 0)
                ');

                $totalPrice = 0;

                foreach ($data['items'] as $item) {
                    $piercingTypeId = (int)$item['piercing_type_id'];
                    $quantity = isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1;

                    $stmtDef = $db->prepare('SELECT default_price FROM piercing_types WHERE id = :pt_id');
                    $stmtDef->execute([':pt_id' => $piercingTypeId]);
                    $defData = $stmtDef->fetch();
                    $priceSnapshot = $defData ? (float)$defData['default_price'] : 0;

                    $stmtItem->execute([
                        ':record_id'                  => $id,
                        ':piercing_type_id'           => $piercingTypeId,
                        ':quantity'                   => $quantity,
                        ':price_snapshot'             => $priceSnapshot,
                    ]);

                    $totalPrice += $priceSnapshot * $quantity;
                }

                // Apply period discount
                if ($discountPercent > 0) {
                    $discountMultiplier = 1 - ($discountPercent / 100);
                    $totalPrice *= $discountMultiplier;
                }

                // Recalculate totals
                $stmt = $db->prepare('UPDATE records SET total_price = :tp, total_master_income = :tmi WHERE id = :id');
                $stmt->execute([
                    ':tp'  => round($totalPrice, 2),
                    ':tmi' => round($totalPrice, 2),
                    ':id'  => $id,
                ]);
            }

            if (!$spentImmutable && array_keys($data) !== ['parent_consent']) {
                $coverage=$this->syncCertificate($db,$id,$data,$user,$previousStatus,$completing);
                $this->savePayments($db, $id, $data, $completing);
                if ($completing && $coverage>0) {
                    (new GiftCertificateLedger($db))->spendReserved($id,self::giftActor($user));
                }
            }
            $db->commit();

            $stmt = $db->prepare('SELECT * FROM records WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $record=$stmt->fetch();
            $record += (new GiftCertificateLedger($db))->recordSummary($id);
            return $this->success($record, 'Record updated');
        } catch (\DomainException $e) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->error($e->getMessage(),409);
        } catch (\InvalidArgumentException $e) {
            $db->rollBack();
            return $this->error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->error('Failed to update record: ' . $e->getMessage());
        }
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try { $user = $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $db->beginTransaction();
        try {
            $stmt=$db->prepare('SELECT id FROM records WHERE id=? FOR UPDATE');
            $stmt->execute([$id]);
            if ($stmt->fetch()) {
                $ledger=new GiftCertificateLedger($db);
                $allocation=$ledger->forRecord($id);
                if ($allocation && $allocation['state']==='spent') throw new \DomainException('Запись со списанным сертификатом нельзя удалить без отдельной операции возврата',409);
                if ($allocation) $ledger->releaseRecord($id,self::giftActor($user),true);
                $stmt=$db->prepare('DELETE FROM records WHERE id=:id');
                $stmt->execute([':id'=>$id]);
            }
            $db->commit();
            return $this->success(null,'Record deleted');
        } catch(\DomainException $e) {
            if($db->inTransaction())$db->rollBack();
            return $this->error($e->getMessage(),409);
        } catch(\Throwable $e) {
            if($db->inTransaction())$db->rollBack();
            return $this->error('Не удалось удалить запись');
        }
    }
}