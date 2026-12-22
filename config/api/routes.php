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
use Demo\Chaos\ChaosAction;
use Demo\Imports\ImportSource;
use Slimfony\Core\Health\LivenessController;
use Slimfony\Core\Health\ReadinessController;
use Slimfony\Core\Http\Attributes;
use Slimfony\Core\Observability\MetricsController;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

return static function (RouteCollection $r): void {
    // Every route needs a verified token unless it says `_public` (deny by default).
    $public = static fn(string $controller, array $more = []): array => [Attributes::CONTROLLER => $controller, Attributes::PUBLIC => true] + $more;

    $r->add('healthz', new Route('/healthz', $public(LivenessController::class), methods: ['GET']));
    $r->add('readyz', new Route('/readyz', $public(ReadinessController::class), methods: ['GET']));
    $r->add('metrics', new Route('/metrics', $public(MetricsController::class), methods: ['GET'])); // protected by its own bearer token
    $r->add('api_runtime', new Route('/api/runtime', $public(RuntimeController::class), methods: ['GET']));
    $r->add('api_status', new Route('/api/status', $public(StatusController::class), methods: ['GET']));
    $r->add('api_stats', new Route('/api/stats', $public(StatsController::class), methods: ['GET']));
    $r->add('api_sample', new Route('/api/sample.zip', $public(SampleArchiveController::class), methods: ['GET']));
    $r->add('api_demo_token', new Route('/api/demo-token', $public(DemoTokenController::class), methods: ['POST']));

    $r->add('api_demo_rotate', new Route('/api/demo-rotate', $public(DemoRotateController::class), methods: ['POST']));

    $r->add('api_import_summary', new Route('/api/import/summary', $public(ImportSummaryController::class), methods: ['GET']));
    $r->add('api_import_run', new Route('/api/import/run', $public(ImportRunController::class), methods: ['GET']));
    $r->add('api_run_start', new Route('/api/import/runs', $public(StartRunController::class), methods: ['POST']));
    $r->add('api_run_latest', new Route('/api/import/runs/latest', $public(LatestRunController::class), methods: ['GET']));
    $r->add('api_load_run', new Route('/api/load/runs', $public(LoadRunController::class), methods: ['POST']));
    $r->add('api_load_run_latest', new Route('/api/load/runs/latest', $public(LoadRunController::class), methods: ['GET']));
    $r->add('api_batch_list', new Route('/api/batches', $public(BatchListController::class), methods: ['GET']));

    // Break things on purpose (needs the chaos:write scope, and CHAOS_ENABLED in the environment).
    $r->add('chaos_kill_importer', new Route('/api/chaos/kill-importer', [Attributes::CONTROLLER => ChaosController::class, '_action' => ChaosAction::KillImporter->value, Attributes::SCOPES => ['chaos:write']], methods: ['POST']));
    $r->add('chaos_cut_connections', new Route('/api/chaos/cut-connections', [Attributes::CONTROLLER => ChaosController::class, '_action' => ChaosAction::CutConnections->value, Attributes::SCOPES => ['chaos:write']], methods: ['POST']));

    // Two ways in: with a token (the caller is known) and anonymously (sandbox with tighter limits).
    $r->add('import_upload', new Route('/api/imports', [Attributes::CONTROLLER => UploadController::class, '_source' => ImportSource::Jwt->value, Attributes::SCOPES => ['import:write']], methods: ['POST']));
    $r->add('import_drop', new Route('/public/drop', $public(UploadController::class, ['_source' => ImportSource::Public->value]), methods: ['POST']));
    $r->add('import_show', new Route('/api/batches/{id}', [Attributes::CONTROLLER => BatchController::class, Attributes::SCOPES => ['import:read']], ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'], methods: ['GET']));
};
