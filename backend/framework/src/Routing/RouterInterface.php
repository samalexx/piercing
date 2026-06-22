<?php

namespace Piercing\Framework\Routing;

interface RouterInterface
{
    public function match(string $method, string $uri): ?array;
}