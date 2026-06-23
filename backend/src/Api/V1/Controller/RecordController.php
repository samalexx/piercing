<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class RecordController extends AbstractController
{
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
                   r.total_price, r.total_master_income,
                   r.pricing_period_id, pp.name as period_name,
                   r.status, r.created_at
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
        } elseif ($status === 'completed') {
            $sql .= ' AND r.status = :status';
            $bindings[':status'] = 'completed';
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
                       ri.price_snapshot, ri.master_percentage_snapshot
                FROM record_items ri
                JOIN piercing_types pt ON pt.id = ri.piercing_type_id
                WHERE ri.record_id = :record_id
                ORDER BY pt.name ASC
            ');
            $stmt->execute([':record_id' => $record['id']]);
            $record['items'] = $stmt->fetchAll();
        }

        return $this->success($records);
    }

    function create(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $data = $this->getJson($request);
        $missing = validateRequired($data, ['client_name', 'items']);
        if (fill($missing)) return $this->error('Missing fields: ' . implode(', ', $missing));

        if (!is_array($data['items']) || empty($data['items'])) {
            return $this->error('At least one piercing item is required');
        }

        $db = Database::connect();

        // Get master settings — процент расхода мастера (вычитается из стоимости услуги)
        $expensePercent = 50; // default 50%
        $stmtMs = $db->prepare('SELECT percentage_value FROM master_settings WHERE id = 1');
        $stmtMs->execute();
        $masterSettings = $stmtMs->fetch();
        if ($masterSettings && $masterSettings['percentage_value'] !== null) {
            $expensePercent = (float)$masterSettings['percentage_value'];
        }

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
                INSERT INTO records (client_name, description, record_date, record_time, platform_id, platform_user, total_price, total_master_income, pricing_period_id, status)
                VALUES (:client_name, :description, :record_date, :record_time, :platform_id, :platform_user, 0, 0, :period_id, :status)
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
            ]);
            $recordId = (int)$db->lastInsertId();

            $totalPrice = 0;
            $totalMasterIncome = 0;

            $stmtItem = $db->prepare('
                INSERT INTO record_items (record_id, piercing_type_id, quantity, price_snapshot, master_percentage_snapshot)
                VALUES (:record_id, :piercing_type_id, :quantity, :price_snapshot, :master_percentage_snapshot)
            ');

            foreach ($data['items'] as $item) {
                $piercingTypeId = (int)$item['piercing_type_id'];
                $quantity = isset($item['quantity']) ? max(1, (int)$item['quantity']) : 1;

                // Always use default_price from piercing_types
                $stmtDef = $db->prepare('SELECT default_price FROM piercing_types WHERE id = :pt_id');
                $stmtDef->execute([':pt_id' => $piercingTypeId]);
                $defData = $stmtDef->fetch();
                $priceSnapshot = $defData ? (float)$defData['default_price'] : 0;
                $masterPctSnapshot = $expensePercent;

                $stmtItem->execute([
                    ':record_id'                => $recordId,
                    ':piercing_type_id'         => $piercingTypeId,
                    ':quantity'                 => $quantity,
                    ':price_snapshot'           => $priceSnapshot,
                    ':master_percentage_snapshot' => $masterPctSnapshot,
                ]);

                $totalPrice += $priceSnapshot * $quantity;
                // Доход мастера = цена услуги минус процент расхода
                $totalMasterIncome += $priceSnapshot * $quantity * (1 - $masterPctSnapshot / 100);
            }

            // Apply period discount
            if ($discountPercent > 0) {
                $discountMultiplier = 1 - ($discountPercent / 100);
                $totalPrice *= $discountMultiplier;
                $totalMasterIncome *= $discountMultiplier;
            }

            $stmt = $db->prepare('UPDATE records SET total_price = :tp, total_master_income = :tmi WHERE id = :id');
            $stmt->execute([
                ':tp'  => round($totalPrice, 2),
                ':tmi' => round($totalMasterIncome, 2),
                ':id'  => $recordId,
            ]);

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

            return $this->success($record, 'Record created');
        } catch (\Throwable $e) {
            $db->rollBack();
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

        return $this->success($record);
    }

    function update(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $data = $this->getJson($request);
        $db = Database::connect();

        $db->beginTransaction();
        try {
            // Update scalar fields
            $fields = [];
            $bindings = [':id' => $id];
            foreach (['client_name', 'description', 'record_date', 'record_time', 'platform_id', 'platform_user', 'status'] as $f) {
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

                // Get master expense percentage
                $expensePercent = 50;
                $stmtMs = $db->prepare('SELECT percentage_value FROM master_settings WHERE id = 1');
                $stmtMs->execute();
                $masterSettings = $stmtMs->fetch();
                if ($masterSettings && $masterSettings['percentage_value'] !== null) {
                    $expensePercent = (float)$masterSettings['percentage_value'];
                }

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
                    VALUES (:record_id, :piercing_type_id, :quantity, :price_snapshot, :master_percentage_snapshot)
                ');

                $totalPrice = 0;
                $totalMasterIncome = 0;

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
                        ':master_percentage_snapshot' => $expensePercent,
                    ]);

                    $totalPrice += $priceSnapshot * $quantity;
                    $totalMasterIncome += $priceSnapshot * $quantity * (1 - $expensePercent / 100);
                }

                // Apply period discount
                if ($discountPercent > 0) {
                    $discountMultiplier = 1 - ($discountPercent / 100);
                    $totalPrice *= $discountMultiplier;
                    $totalMasterIncome *= $discountMultiplier;
                }

                // Recalculate totals
                $stmt = $db->prepare('UPDATE records SET total_price = :tp, total_master_income = :tmi WHERE id = :id');
                $stmt->execute([
                    ':tp'  => round($totalPrice, 2),
                    ':tmi' => round($totalMasterIncome, 2),
                    ':id'  => $id,
                ]);
            }

            $db->commit();

            $stmt = $db->prepare('SELECT * FROM records WHERE id = :id');
            $stmt->execute([':id' => $id]);
            return $this->success($stmt->fetch(), 'Record updated');
        } catch (\Throwable $e) {
            $db->rollBack();
            return $this->error('Failed to update record: ' . $e->getMessage());
        }
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('DELETE FROM records WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success(null, 'Record deleted');
    }
}