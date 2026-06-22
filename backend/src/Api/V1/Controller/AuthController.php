<?php

namespace App\Api\V1\Controller;

use Piercing\Framework\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Config\Database;
use App\Auth\JWT;

class AuthController extends AbstractController
{
    function login(Request $request): JsonResponse
    {
        $data = $this->getJson($request);
        $missing = validateRequired($data, ['username', 'password']);

        if (fill($missing)) {
            return $this->error('Missing fields: ' . implode(', ', $missing));
        }

        $username = sanitize($data['username']);
        $password = $data['password'];

        $db = Database::connect();
        $stmt = $db->prepare('SELECT id, username, password_hash FROM admins WHERE username = :username LIMIT 1');
        $stmt->execute([':username' => $username]);
        $admin = $stmt->fetch();

        if (!$admin || !password_verify($password, $admin['password_hash'])) {
            return $this->error('Неверный логин или пароль', 401);
        }

        $token = JWT::encode([
            'user_id'  => (int)$admin['id'],
            'username' => $admin['username'],
        ]);

        return $this->success([
            'token' => $token,
            'user'  => [
                'id'       => (int)$admin['id'],
                'username' => $admin['username'],
            ],
        ], 'Login successful');
    }

    function check(Request $request): JsonResponse
    {
        try {
            $user = $this->requireAuth($request);
            return $this->success([
                'user' => [
                    'id'       => $user['user_id'],
                    'username' => $user['username'],
                ],
            ], 'Token is valid');
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 401);
        }
    }
}