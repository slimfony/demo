<?php

declare(strict_types=1);

namespace Demo\Api;

use Demo\Chaos\ChaosSwitch;
use Demo\Imports\RateLimiter;
use Demo\Infrastructure\ApcuWindowCounter;
use Demo\Infrastructure\Http\HttpReadinessCheck;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Demo\Infrastructure\ProcessSetup;
use Demo\Infrastructure\Prometheus\HttpPrometheusQuery;
use Demo\Infrastructure\Prometheus\PrometheusQuery;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Slimfony\Core\Auth\Authenticator;
use Slimfony\Core\Auth\Jwt\JwksKeyProvider;
use Slimfony\Core\Auth\Jwt\JwtAuthenticator;
use Slimfony\Core\Auth\Jwt\JwtConfiguration;
use Slimfony\Core\Config\Env;
use Slimfony\Core\Database\ConnectionLifecycle;
use Slimfony\Core\Database\Retry;
use Slimfony\Core\Kernel;
use Slimfony\Core\Log\JsonStdoutLogger;
use Slimfony\Core\Log\RequestContext;
use Slimfony\Core\Observability\ApcuStorage;
use Slimfony\Core\Observability\MetricsController;
use Slimfony\Core\Observability\MetricsRegistry;

/**
 * The composition root of the api. Everything that needs a secret or an environment value is built here, at boot,
 * and handed to the container as a synthetic service: the compiled container (built at image build time) holds no secrets
 * and no addresses, and a wrong setting stops the worker at boot instead of failing a request later.
 */
final readonly class ApiKernelFactory
{
    public function __construct(
        private Env $env,
        private string $projectDir,
    ) {}

    public function create(): Kernel
    {
        $setup = new ProcessSetup($this->env);
        $context = new RequestContext();
        $logger = new JsonStdoutLogger($this->env->string('LOG_LEVEL', 'info'), $context);
        $metrics = new MetricsRegistry(new ApcuStorage());
        $connection = $setup->connection('demo-api');
        $lifecycle = new ConnectionLifecycle(
            $connection,
            $logger,
            leakedTransactions: $metrics->counter('db_transactions_leaked_total', 'Transactions a request left open and that were rolled back.'),
        );
        $retry = new Retry(
            $connection,
            $logger,
            retries: $metrics->counter('db_retries_total', 'Database operations that were retried.', ['reason']),
            exhausted: $metrics->counter('db_retries_exhausted_total', 'Database operations that failed after all attempts.', ['reason']),
        );

        $prometheus = $setup->url('PROMETHEUS_URL');
        $keys = new JwksKeyProvider($this->env->string('JWKS_URI'), $logger, minRefetchSeconds: 2); // a new key id is looked up at once (at most every two seconds)
        $keys->warmUp(); // the first requests must not find the key list empty while another thread is still fetching it
        $authenticator = new JwtAuthenticator(
            new JwtConfiguration($this->env->string('JWT_ISSUER'), $this->env->string('JWT_AUDIENCE'), ['EdDSA']), // only the algorithm the identity provider signs with
            $keys,
            $logger,
        );

        apcu_add('demo.started', time()); // the first worker thread wins: the uptime of the process

        return new Kernel(
            $this->projectDir . '/config/api/services.php',
            $this->projectDir . '/config/api/routes.php',
            debug: $this->env->bool('APP_DEBUG'),
            logger: $logger,
            cacheDir: $this->projectDir . '/var/cache/api',
            synthetic: [
                LoggerInterface::class => $logger,
                RequestContext::class => $context,
                MetricsRegistry::class => $metrics,
                Connection::class => $connection,
                ConnectionLifecycle::class => $lifecycle,
                Retry::class => $retry,
                Authenticator::class => $authenticator,
                JwksKeyProvider::class => $keys,
                ChaosSwitch::class => new ChaosSwitch($this->env->bool('CHAOS_ENABLED')),
                PrometheusQuery::class => new HttpPrometheusQuery($prometheus),
                HttpTokenSource::class => new HttpTokenSource($setup->url('IDP_URL')),
                'demo.check.nats' => new HttpReadinessCheck('nats', $setup->url('NATS_MONITOR_URL')->to('/healthz')),
                'demo.check.prometheus' => new HttpReadinessCheck('prometheus', $prometheus->to('/-/ready')),
                ...$this->limiters(),
                MetricsController::class => new MetricsController($metrics, $this->env->string('METRICS_TOKEN')),
            ],
        );
    }

    /**
     * One limiter per kind of route, each with its own budget per minute and client (the environment can change them).
     * A token upload is not meant to be slow (the page's own import sends thousands), the token and rotate routes are used by hand.
     *
     * @return array<string, RateLimiter>
     */
    private function limiters(): array
    {
        $counter = new ApcuWindowCounter();

        return [
            'demo.limit.sandbox' => new RateLimiter($counter, $this->env->int('SANDBOX_RATE_LIMIT', 1200), name: 'sandbox'),
            'demo.limit.upload' => new RateLimiter($counter, $this->env->int('UPLOAD_RATE_LIMIT', 3000), name: 'upload'),
            'demo.limit.token' => new RateLimiter($counter, $this->env->int('TOKEN_RATE_LIMIT', 60), name: 'token'),
            'demo.limit.rotate' => new RateLimiter($counter, $this->env->int('ROTATE_RATE_LIMIT', 10), name: 'rotate'),
        ];
    }
}
