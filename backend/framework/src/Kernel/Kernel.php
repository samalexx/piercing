<?php

namespace Piercing\Framework\Kernel;

use Piercing\Framework\Routing\RouterInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class Kernel
{
    public function __construct(
        private $container,
        private $router,
    ) {}

    public function handle(Request $request): Response
    {
        try {
            $method = $request->getMethod();

            if ($method === 'OPTIONS') {
                return new Response('', 204);
            }

            $uri = $request->getRequestUri();
            $route = $this->router->match($method, $uri);

            if ($route === null) {
                return new Response(
                    json_encode(['error' => true, 'message' => 'Route not found']),
                    404,
                    ['Content-Type' => 'application/json']
                );
            }

            $controllerClass = $route['controller'];
            $action = $route['action'];
            $params = $route['params'];

            if (!$this->container->has($controllerClass)) {
                return new Response(
                    json_encode(['error' => true, 'message' => "Controller not found: {$controllerClass}"]),
                    500,
                    ['Content-Type' => 'application/json']
                );
            }

            $controller = $this->container->get($controllerClass);
            $result = $controller->$action($request, $params);

            if ($result instanceof Response) {
                return $result;
            }

            return new Response(
                json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                200,
                ['Content-Type' => 'application/json']
            );
        } catch (\Throwable $e) {
            return new Response(
                json_encode([
                    'error'   => true,
                    'message' => $e->getMessage(),
                ], JSON_UNESCAPED_UNICODE),
                500,
                ['Content-Type' => 'application/json']
            );
        }
    }
}