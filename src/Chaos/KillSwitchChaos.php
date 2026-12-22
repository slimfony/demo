<?php

declare(strict_types=1);

namespace Demo\Chaos;

use Psr\Log\LoggerInterface;

/** Dies the way a crashed process dies, in the middle of a batch: no clean-up, no acknowledgement. The container restarts it. */
final readonly class KillSwitchChaos implements Chaos
{
    /**
     * @param \Closure(): never $die ends the process at once (exit code 137, what a SIGKILL looks like)
     */
    public function __construct(
        private KillTokens $tokens,
        private LoggerInterface $logger,
        private \Closure $die = static function (): never {
            exit(137);
        },
    ) {}

    #[\Override]
    public function strike(): void
    {
        if ($this->tokens->take()) {
            $this->logger->critical('Chaos: this importer is being killed in the middle of a batch', ['worker' => (string) gethostname()]);
            ($this->die)();
        }
    }
}
