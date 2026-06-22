<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class PricingPeriodController extends AbstractController
{
    function list(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $db = Database::connect();
        $stmt = $db->query('SELECT id, name, start_date, end_date, discount_percent, created_at FROM pricing_periods ORDER BY start_date DESC');
        return $this->success($stmt->fetchAll());
    }

    function create(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $data = $this->getJson($request);
        $missing = validateRequired($data, ['start_date']);
        if (fill($missing)) return $this->error('Missing fields: ' . implode(', ', $missing));

        $db = Database::connect();
        $stmt = $db->prepare('INSERT INTO pricing_periods (name, start_date, end_date, discount_percent) VALUES (:name, :start_date, :end_date, :discount)');
        $stmt->execute([
            ':name'       => sanitize($data['name'] ?? ''),
            ':start_date' => $data['start_date'],
            ':end_date'   => $data['end_date'] ?? null,
            ':discount'   => $data['discount_percent'] ?? 0,
        ]);

        $id = (int)$db->lastInsertId();
        $stmt = $db->prepare('SELECT * FROM pricing_periods WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success($stmt->fetch(), 'Period created');
    }

    function update(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $data = $this->getJson($request);
        $db = Database::connect();

        $fields = [];
        $bindings = [':id' => $id];
        foreach (['name', 'start_date', 'end_date', 'discount_percent'] as $f) {
            if (isset($data[$f])) {
                $fields[] = "$f = :$f";
                $bindings[":$f"] = $data[$f];
            }
        }
        if (empty($fields)) return $this->error('Nothing to update');

        $sql = 'UPDATE pricing_periods SET ' . implode(', ', $fields) . ' WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->execute($bindings);

        $stmt = $db->prepare('SELECT * FROM pricing_periods WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success($stmt->fetch(), 'Period updated');
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('DELETE FROM pricing_periods WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success(null, 'Period deleted');
    }

    function listItems(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $periodId = (int)($params['id'] ?? 0);
        if ($periodId <= 0) return $this->error('Invalid period ID');

        $db = Database::connect();
        $stmt = $db->prepare('
            SELECT ppi.id, ppi.piercing_type_id, pt.name as piercing_type_name, ppi.price, ppi.master_percentage
            FROM pricing_period_items ppi
            JOIN piercing_types pt ON pt.id = ppi.piercing_type_id
            WHERE ppi.pricing_period_id = :period_id
            ORDER BY pt.name ASC
        ');
        $stmt->execute([':period_id' => $periodId]);
        return $this->success($stmt->fetchAll());
    }

    function saveItems(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $periodId = (int)($params['id'] ?? 0);
        if ($periodId <= 0) return $this->error('Invalid period ID');

        $data = $this->getJson($request);
        $items = $data['items'] ?? [];

        if (empty($items)) return $this->error('No items provided');

        $db = Database::connect();
        $db->beginTransaction();

        try {
            $db->prepare('DELETE FROM pricing_period_items WHERE pricing_period_id = :pid')->execute([':pid' => $periodId]);

            $stmt = $db->prepare('INSERT INTO pricing_period_items (pricing_period_id, piercing_type_id, price, master_percentage) VALUES (:pid, :ptid, :price, :mp)');
            foreach ($items as $item) {
                $stmt->execute([
                    ':pid'  => $periodId,
                    ':ptid' => (int)$item['piercing_type_id'],
                    ':price' => (float)$item['price'],
                    ':mp'   => (float)$item['master_percentage'],
                ]);
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            return $this->error('Failed to save items: ' . $e->getMessage());
        }

        return $this->success(null, 'Items saved');
    }
}