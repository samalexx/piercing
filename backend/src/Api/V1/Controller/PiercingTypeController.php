<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class PiercingTypeController extends AbstractController
{
    function list(Request $request): JsonResponse
    {
        try {
            $this->requireAuth($request);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 401);
        }

        $db = Database::connect();
        $stmt = $db->query('SELECT id, name, description, default_price, created_at, updated_at FROM piercing_types ORDER BY name ASC');
        return $this->success($stmt->fetchAll());
    }

    function create(Request $request): JsonResponse
    {
        try {
            $this->requireAuth($request);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 401);
        }

        $data = $this->getJson($request);
        $missing = validateRequired($data, ['name']);
        if (fill($missing)) {
            return $this->error('Missing fields: ' . implode(', ', $missing));
        }

        $name = sanitize($data['name']);
        $description = isset($data['description']) ? sanitize($data['description']) : null;
        $defaultPrice = isset($data['default_price']) ? (float)$data['default_price'] : 0;

        $db = Database::connect();
        $stmt = $db->prepare('INSERT INTO piercing_types (name, description, default_price) VALUES (:name, :description, :default_price)');
        $stmt->execute([':name' => $name, ':description' => $description, ':default_price' => $defaultPrice]);

        $id = (int)$db->lastInsertId();
        $stmt = $db->prepare('SELECT id, name, description, default_price, created_at, updated_at FROM piercing_types WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->success($stmt->fetch(), 'Piercing type created');
    }

    function update(Request $request, array $params): JsonResponse
    {
        try {
            $this->requireAuth($request);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 401);
        }

        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $data = $this->getJson($request);
        $name = isset($data['name']) ? sanitize($data['name']) : null;
        $description = isset($data['description']) ? sanitize($data['description']) : null;
        $defaultPrice = isset($data['default_price']) ? (float)$data['default_price'] : null;

        if (!$name && $description === null && $defaultPrice === null) return $this->error('Nothing to update');

        $db = Database::connect();
        $fields = [];
        $bindings = [':id' => $id];

        if ($name !== null) {
            $fields[] = 'name = :name';
            $bindings[':name'] = $name;
        }
        if ($description !== null) {
            $fields[] = 'description = :description';
            $bindings[':description'] = $description;
        }
        if ($defaultPrice !== null) {
            $fields[] = 'default_price = :default_price';
            $bindings[':default_price'] = $defaultPrice;
        }

        $sql = 'UPDATE piercing_types SET ' . implode(', ', $fields) . ' WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->execute($bindings);

        if ($stmt->rowCount() === 0) return $this->error('Not found', 404);

        $stmt = $db->prepare('SELECT id, name, description, default_price, created_at, updated_at FROM piercing_types WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $this->success($stmt->fetch(), 'Piercing type updated');
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try {
            $this->requireAuth($request);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 401);
        }

        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('DELETE FROM piercing_types WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) return $this->error('Not found', 404);

        return $this->success(null, 'Piercing type deleted');
    }
}