<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class MasterExpenseController extends AbstractController
{
    function list(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $db = Database::connect();
        $dateFrom = $request->query->get('date_from');
        $dateTo = $request->query->get('date_to');

        $sql = 'SELECT * FROM master_expenses WHERE 1=1';
        $bindings = [];

        if ($dateFrom) {
            $sql .= ' AND expense_date >= :date_from';
            $bindings[':date_from'] = $dateFrom;
        }
        if ($dateTo) {
            $sql .= ' AND expense_date <= :date_to';
            $bindings[':date_to'] = $dateTo;
        }

        $sql .= ' ORDER BY expense_date DESC, created_at DESC';

        $stmt = $db->prepare($sql);
        $stmt->execute($bindings);

        return $this->success($stmt->fetchAll());
    }

    function create(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $data = $this->getJson($request);
        $missing = validateRequired($data, ['item_name', 'amount', 'expense_date']);
        if (fill($missing)) return $this->error('Missing fields: ' . implode(', ', $missing));

        $db = Database::connect();

        $stmt = $db->prepare('
            INSERT INTO master_expenses (item_name, amount, expense_date, comment)
            VALUES (:item_name, :amount, :expense_date, :comment)
        ');
        $stmt->execute([
            ':item_name'    => sanitize($data['item_name']),
            ':amount'       => (float)$data['amount'],
            ':expense_date' => $data['expense_date'],
            ':comment'      => !empty($data['comment']) ? sanitize($data['comment']) : null,
        ]);

        $id = (int)$db->lastInsertId();

        $stmt = $db->prepare('SELECT * FROM master_expenses WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->success($stmt->fetch(), 'Expense created');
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

        foreach (['item_name', 'amount', 'expense_date', 'comment'] as $f) {
            if (isset($data[$f])) {
                $fields[] = "$f = :$f";
                $bindings[":$f"] = in_array($f, ['item_name', 'comment']) ? sanitize($data[$f]) : $data[$f];
            }
        }

        if (fill($fields)) {
            $sql = 'UPDATE master_expenses SET ' . implode(', ', $fields) . ' WHERE id = :id';
            $stmt = $db->prepare($sql);
            $stmt->execute($bindings);
        }

        $stmt = $db->prepare('SELECT * FROM master_expenses WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->success($stmt->fetch(), 'Expense updated');
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('DELETE FROM master_expenses WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->success(null, 'Expense deleted');
    }
}