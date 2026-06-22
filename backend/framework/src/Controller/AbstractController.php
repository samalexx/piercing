<?php

namespace Piercing\Framework\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

abstract class AbstractController
{
    protected function json(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, [
            'Access-Control-Allow-Origin'  => '*',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
        ]);
    }

    protected function success(mixed $data = null, string $message = 'OK', int $status = 200): JsonResponse
    {
        return $this->json([
            'error'   => false,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    protected function error(string $message, int $status = 400): JsonResponse
    {
        return $this->json([
            'error'   => true,
            'message' => $message,
        ], $status);
    }

    protected function getJson(Request $request): array
    {
        $data = json_decode($request->getContent(), true);
        return is_array($data) ? $data : [];
    }

    protected function getAuthUser(Request $request): ?array
    {
        $auth = $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $matches)) {
            return \App\Auth\JWT::decode($matches[1]);
        }
        return null;
    }

    protected function requireAuth(Request $request): array
    {
        $user = $this->getAuthUser($request);
        if (!$user) {
            throw new \RuntimeException('Unauthorized', 401);
        }
        return $user;
    }
}