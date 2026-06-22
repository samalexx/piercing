<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;

class PlatformController extends AbstractController
{
    function list(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $db = Database::connect();
        $stmt = $db->query('SELECT id, name, created_at, updated_at FROM platforms ORDER BY name ASC');
        return $this->success($stmt->fetchAll());
    }

    function create(Request $request): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $data = $this->getJson($request);
        $missing = validateRequired($data, ['name']);
        if (fill($missing)) return $this->error('Missing fields: ' . implode(', ', $missing));

        $name = sanitize($data['name']);
        $db = Database::connect();
        $stmt = $db->prepare('INSERT INTO platforms (name) VALUES (:name)');
        $stmt->execute([':name' => $name]);

        $id = (int)$db->lastInsertId();
        $stmt = $db->prepare('SELECT id, name, created_at, updated_at FROM platforms WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success($stmt->fetch(), 'Platform created');
    }

    function update(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $data = $this->getJson($request);
        $name = isset($data['name']) ? sanitize($data['name']) : null;
        if (!$name) return $this->error('Nothing to update');

        $db = Database::connect();
        $stmt = $db->prepare('UPDATE platforms SET name = :name WHERE id = :id');
        $stmt->execute([':name' => $name, ':id' => $id]);

        if ($stmt->rowCount() === 0) return $this->error('Not found', 404);

        $stmt = $db->prepare('SELECT id, name, created_at, updated_at FROM platforms WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $this->success($stmt->fetch(), 'Platform updated');
    }

    function delete(Request $request, array $params): JsonResponse
    {
        try { $this->requireAuth($request); } catch (\RuntimeException $e) { return $this->error($e->getMessage(), 401); }
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) return $this->error('Invalid ID');

        $db = Database::connect();
        $stmt = $db->prepare('DELETE FROM platforms WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) return $this->error('Not found', 404);
        return $this->success(null, 'Platform deleted');
    }
}