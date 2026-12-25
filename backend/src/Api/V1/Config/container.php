<?php

use Piercing\Framework\Routing\Router;
use Piercing\Framework\Routing\RouterInterface;
use Piercing\Framework\Kernel\Kernel;
use Psr\Container\ContainerInterface;

$container = new \DI\Container();

$container->set(RouterInterface::class, function () {
    $router = new Router();

    // Auth
    $router->add('POST', '/api/v1/auth/login', \App\Api\V1\Controller\AuthController::class, 'login');
    $router->add('GET', '/api/v1/auth/check', \App\Api\V1\Controller\AuthController::class, 'check');

    // Piercing types
    $router->add('GET', '/api/v1/piercing-types', \App\Api\V1\Controller\PiercingTypeController::class, 'list');
    $router->add('POST', '/api/v1/piercing-types', \App\Api\V1\Controller\PiercingTypeController::class, 'create');
    $router->add('PUT', '/api/v1/piercing-types/{id}', \App\Api\V1\Controller\PiercingTypeController::class, 'update');
    $router->add('DELETE', '/api/v1/piercing-types/{id}', \App\Api\V1\Controller\PiercingTypeController::class, 'delete');

    // Platforms
    $router->add('GET', '/api/v1/platforms', \App\Api\V1\Controller\PlatformController::class, 'list');
    $router->add('POST', '/api/v1/platforms', \App\Api\V1\Controller\PlatformController::class, 'create');
    $router->add('PUT', '/api/v1/platforms/{id}', \App\Api\V1\Controller\PlatformController::class, 'update');
    $router->add('DELETE', '/api/v1/platforms/{id}', \App\Api\V1\Controller\PlatformController::class, 'delete');

    // Pricing periods
    $router->add('GET', '/api/v1/pricing-periods', \App\Api\V1\Controller\PricingPeriodController::class, 'list');
    $router->add('POST', '/api/v1/pricing-periods', \App\Api\V1\Controller\PricingPeriodController::class, 'create');
    $router->add('PUT', '/api/v1/pricing-periods/{id}', \App\Api\V1\Controller\PricingPeriodController::class, 'update');
    $router->add('DELETE', '/api/v1/pricing-periods/{id}', \App\Api\V1\Controller\PricingPeriodController::class, 'delete');
    $router->add('GET', '/api/v1/pricing-periods/{id}/items', \App\Api\V1\Controller\PricingPeriodController::class, 'listItems');
    $router->add('POST', '/api/v1/pricing-periods/{id}/items', \App\Api\V1\Controller\PricingPeriodController::class, 'saveItems');

    // Records
    $router->add('GET', '/api/v1/records', \App\Api\V1\Controller\RecordController::class, 'list');
    $router->add('POST', '/api/v1/records', \App\Api\V1\Controller\RecordController::class, 'create');
    $router->add('GET', '/api/v1/records/{id}', \App\Api\V1\Controller\RecordController::class, 'detail');
    $router->add('PUT', '/api/v1/records/{id}', \App\Api\V1\Controller\RecordController::class, 'update');
    $router->add('DELETE', '/api/v1/records/{id}', \App\Api\V1\Controller\RecordController::class, 'delete');

    // Dashboard
    $router->add('GET', '/api/v1/dashboard/summary', \App\Api\V1\Controller\DashboardController::class, 'summary');
    $router->add('GET', '/api/v1/dashboard/chart', \App\Api\V1\Controller\DashboardController::class, 'chart');
    $router->add('GET', '/api/v1/dashboard/upcoming', \App\Api\V1\Controller\DashboardController::class, 'upcoming');

    // Reports
    $router->add('GET', '/api/v1/reports/income', \App\Api\V1\Controller\ReportController::class, 'income');
    $router->add('GET', '/api/v1/reports/income/export', \App\Api\V1\Controller\ReportController::class, 'exportIncome');

    // Master expenses
    $router->add('GET', '/api/v1/master-expenses', \App\Api\V1\Controller\MasterExpenseController::class, 'list');
    $router->add('POST', '/api/v1/master-expenses', \App\Api\V1\Controller\MasterExpenseController::class, 'create');
    $router->add('PUT', '/api/v1/master-expenses/{id}', \App\Api\V1\Controller\MasterExpenseController::class, 'update');
    $router->add('DELETE', '/api/v1/master-expenses/{id}', \App\Api\V1\Controller\MasterExpenseController::class, 'delete');


    // Gift certificates (all actions require the existing admin bearer token)
    $router->add('GET', '/api/v1/gift-certificates', \App\Api\V1\Controller\GiftCertificateController::class, 'list');
    $router->add('POST', '/api/v1/gift-certificates', \App\Api\V1\Controller\GiftCertificateController::class, 'create');
    $router->add('POST', '/api/v1/gift-certificates/lookup', \App\Api\V1\Controller\GiftCertificateController::class, 'lookup');
    $router->add('POST', '/api/v1/gift-certificates/redeem', \App\Api\V1\Controller\GiftCertificateController::class, 'redeem');
    $router->add('GET', '/api/v1/gift-certificates/{id}', \App\Api\V1\Controller\GiftCertificateController::class, 'detail');

    return $router;
});

$container->set(Kernel::class, \DI\autowire()
    ->constructorParameter('container', \DI\get(ContainerInterface::class))
    ->constructorParameter('router', \DI\get(RouterInterface::class))
);

$container->set('traits', function () {
    // Load trait files if needed
});

return $container;