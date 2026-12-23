<?php

declare(strict_types=1);

use Demo\Api\Controller\BatchController;
use Demo\Api\Controller\BatchListController;
use Demo\Api\Controller\ChaosController;
use Demo\Api\Controller\DemoRotateController;
use Demo\Api\Controller\DemoTokenController;
use Demo\Api\Controller\ImportRunController;
use Demo\Api\Controller\ImportSummaryController;
use Demo\Api\Controller\LatestRunController;
use Demo\Api\Controller\LoadRunController;
use Demo\Api\Controller\RuntimeController;
use Demo\Api\Controller\SampleArchiveController;
use Demo\Api\Controller\StartRunController;
use Demo\Api\Controller\StatsController;
use Demo\Api\Controller\StatusController;
use Demo\Api\Controller\UploadController;
use Demo\Camt\StatementGenerator;
use Demo\Chaos\ChaosSwitch;
use Demo\Chaos\KillTokens;
use Demo\Imports\ArchiveInspector;
use Demo\Imports\BatchRepository;
use Demo\Imports\LoadRunRepository;
use Demo\Imports\RateLimiter;
use Demo\Imports\RunRepository;
use Demo\Imports\UuidGenerator;
use Demo\Infrastructure\Http\HttpReadinessCheck;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Demo\Infrastructure\Prometheus\PrometheusQuery;
use Demo\Infrastructure\SharedCache;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Slimfony\Core\Auth\Authenticator;
use Slimfony\Core\Auth\AuthMiddleware;
use Slimfony\Core\Auth\Jwt\JwksKeyProvider;
use Slimfony\Core\Database\ConnectionLifecycle;
use Slimfony\Core\Database\ConnectionLifecycleMiddleware;
use Slimfony\Core\Database\Retry;
use Slimfony\Core\Health\DatabaseReadinessCheck;
use Slimfony\Core\Health\LivenessController;
use Slimfony\Core\Health\ReadinessController;
use Slimfony\Core\Http\BodySizeLimitMiddleware;
use Slimfony\Core\Http\RequestIdMiddleware;
use Slimfony\Core\Http\SecurityHeadersMiddleware;
use Slimfony\Core\Log\RequestContext;
use Slimfony\Core\Observability\MetricsController;
use Slimfony\Core\Observability\MetricsMiddleware;
use Slimfony\Core\Observability\MetricsRegistry;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

return static function (ContainerBuilder $c): void {
    // Built at boot from the environment (they carry secrets or addresses, checked at boot), so the compiled cache holds none of them.
    $c->register(LoggerInterface::class)->setSynthetic(true)->setPublic(true);
    $c->register(RequestContext::class)->setSynthetic(true)->setPublic(true);
    $c->register(MetricsRegistry::class)->setSynthetic(true)->setPublic(true);
    $c->register(Connection::class)->setSynthetic(true)->setPublic(true);
    $c->register(ConnectionLifecycle::class)->setSynthetic(true)->setPublic(true);
    $c->register(Retry::class)->setSynthetic(true)->setPublic(true);
    $c->register(MetricsController::class)->setSynthetic(true)->setPublic(true);
    $c->register(ChaosSwitch::class)->setSynthetic(true)->setPublic(true);
    $c->register(PrometheusQuery::class)->setSynthetic(true)->setPublic(true);
    $c->register(HttpTokenSource::class)->setSynthetic(true)->setPublic(true);
    $c->register('demo.check.nats', HttpReadinessCheck::class)->setSynthetic(true)->setPublic(true);
    $c->register('demo.check.prometheus', HttpReadinessCheck::class)->setSynthetic(true)->setPublic(true);
    // one budget per kind of route, so a flood of one kind does not use up another; the limits come from the environment
    foreach (['sandbox', 'upload', 'token', 'rotate'] as $kind) {
        $c->register('demo.limit.' . $kind, RateLimiter::class)->setSynthetic(true)->setPublic(true);
    }

    // The middleware chain, outermost first.
    $c->register(MetricsMiddleware::class)->setAutowired(true);
    $c->register(RequestIdMiddleware::class)->setAutowired(true);
    $c->register(SecurityHeadersMiddleware::class);
    $c->register(ConnectionLifecycleMiddleware::class)->setAutowired(true);
    $c->register(BodySizeLimitMiddleware::class)->setArguments([1_048_576]); // the largest upload; the sandbox route is held to less by its own limits

    // Authentication: deny by default. The authenticator (built at boot from the identity provider's settings) checks the token.
    $c->register(Authenticator::class)->setSynthetic(true)->setPublic(true);
    $c->register(JwksKeyProvider::class)->setSynthetic(true)->setPublic(true); // the authenticator's keys: as a service they are renewed between requests
    $c->register(AuthMiddleware::class)->setAutowired(true);
    $c->setParameter('slimfony.middleware', [
        MetricsMiddleware::class,
        RequestIdMiddleware::class,
        SecurityHeadersMiddleware::class,
        AuthMiddleware::class,
        ConnectionLifecycleMiddleware::class,
        BodySizeLimitMiddleware::class,
    ]);

    // Health: liveness never touches a dependency, readiness checks the database only (the hard dependency).
    $c->register(DatabaseReadinessCheck::class)->setAutowired(true);
    $c->register(LivenessController::class);
    $c->register(ReadinessController::class)->setArguments([[new Reference(DatabaseReadinessCheck::class)], new Reference(LoggerInterface::class)]);

    // Status of everything the page shows.
    $c->register(SharedCache::class);
    $c->register(StatusController::class)->setArguments([[
        new Reference(DatabaseReadinessCheck::class),
        new Reference('demo.check.nats'),
        new Reference('demo.check.prometheus'),
    ], new Reference(SharedCache::class)]);
    $c->register(StatsController::class)->setAutowired(true);
    $c->register(RuntimeController::class);

    // Imports: the upload (two routes), the state of a batch, and the demo tokens for the page.
    $c->register(ArchiveInspector::class);
    $c->register(BatchRepository::class);
    $c->register(RunRepository::class);
    $c->register(LoadRunRepository::class);
    $c->register(UuidGenerator::class);
    $c->register(LoadRunController::class)->setAutowired(true);
    $c->register(StartRunController::class)->setAutowired(true);
    $c->register(LatestRunController::class)->setAutowired(true);
    $c->register(UploadController::class)->setAutowired(true)
        ->setArgument('$sandboxLimit', new Reference('demo.limit.sandbox'))
        ->setArgument('$uploadLimit', new Reference('demo.limit.upload'));
    $c->register(BatchController::class)->setAutowired(true);
    $c->register(DemoTokenController::class)->setAutowired(true)->setArgument('$limit', new Reference('demo.limit.token'));
    $c->register(DemoRotateController::class)->setAutowired(true)->setArgument('$limit', new Reference('demo.limit.rotate'));
    $c->register(KillTokens::class)->setAutowired(true);
    $c->register(ChaosController::class)->setAutowired(true);
    $c->register(ImportSummaryController::class)->setAutowired(true);
    $c->register(ImportRunController::class)->setAutowired(true);
    $c->register(BatchListController::class)->setAutowired(true);
    $c->register(StatementGenerator::class);
    $c->register(SampleArchiveController::class)->setAutowired(true);
};
