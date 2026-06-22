<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class MasterSettingsController extends AbstractController
{
    function get(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $db = Database::connect();
        $stmt = $db->prepare('SELECT * FROM master_settings WHERE id = 1');
        $stmt->execute();
        $settings = $stmt->fetch();

        if (!$settings) {
            // Создаём настройки по умолчанию, если их нет
            $stmt = $db->prepare('INSERT INTO master_settings (id, mode, percentage_value, fixed_amount) VALUES (1, \'percentage\', 50.00, NULL)');
            $stmt->execute();
            $settings = [
                'id' => 1,
                'mode' => 'percentage',
                'percentage_value' => 50.00,
                'fixed_amount' => null,
            ];
        }

        return $this->success($settings);
    }

    function update(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }

        $data = $this->getJson($request);
        $db = Database::connect();

        $fields = [];
        $bindings = [];

        if (isset($data['mode'])) {
            $mode = $data['mode'];
            if (!in_array($mode, ['percentage', 'fixed'])) {
                return $this->error('Invalid mode. Must be "percentage" or "fixed"');
            }
            $fields[] = 'mode = :mode';
            $bindings[':mode'] = $mode;
        }

        if (isset($data['percentage_value'])) {
            $fields[] = 'percentage_value = :percentage_value';
            $bindings[':percentage_value'] = (float)$data['percentage_value'];
        }

        if (isset($data['fixed_amount'])) {
            $fields[] = 'fixed_amount = :fixed_amount';
            $bindings[':fixed_amount'] = $data['fixed_amount'] !== null ? (float)$data['fixed_amount'] : null;
        }

        if (empty($fields)) {
            return $this->error('No fields to update');
        }

        $sql = 'UPDATE master_settings SET ' . implode(', ', $fields) . ' WHERE id = 1';
        $stmt = $db->prepare($sql);
        $stmt->execute($bindings);

        $stmt = $db->prepare('SELECT * FROM master_settings WHERE id = 1');
        $stmt->execute();

        return $this->success($stmt->fetch(), 'Settings updated');
    }
}