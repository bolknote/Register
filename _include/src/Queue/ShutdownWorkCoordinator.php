<?php
/**
 * @copyright 2026 Roman Parpalak
 * @license   https://opensource.org/license/mit MIT
 * @package   Register
 */

declare(strict_types = 1);

namespace Register\Core\Queue;

use Psr\Log\LoggerInterface;
use Register\Core\Monitoring\RequestPerformanceMonitor;
use Register\Core\Monitoring\RequestQueryProfiler;
use Register\Core\Pdo\PDO;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ShutdownWorkCoordinator
{
    /** Covers the longest built-in network handler without turning shutdown into an unbounded worker. */
    private const float ATTACHED_WORK_BUDGET_SECONDS = 4.5;

    private const float DETACHED_WORK_BUDGET_SECONDS = 5.0;

    /** Web traffic may wake the queue, but must never turn every page view into a worker. */
    private const int WEB_QUEUE_MAX_JOBS = 1;

    private const int WEB_QUEUE_COOLDOWN_SECONDS = 30;

    private const array FATAL_ERROR_TYPES = [
        E_ERROR,
        E_PARSE,
        E_CORE_ERROR,
        E_COMPILE_ERROR,
        E_USER_ERROR,
        E_RECOVERABLE_ERROR,
    ];

    private bool $registered = false;

    private bool $responseFinished = false;

    private bool $responseDetached = false;

    private bool $backgroundWorkSuppressed = false;

    /** @param \Closure(): BackgroundWorkRunnerInterface $runnerFactory */
    public function __construct(
        private readonly \PDO                    $pdo,
        private readonly LoggerInterface         $logger,
        private readonly ShutdownRuntimeInterface $runtime,
        private readonly \Closure                $runnerFactory,
        private readonly float                   $requestStartedAt,
        private readonly ?RequestPerformanceMonitor $performanceMonitor = null,
        private readonly ?RequestQueryProfiler      $queryProfiler = null,
        private readonly int                        $webQueueCooldownSeconds = self::WEB_QUEUE_COOLDOWN_SECONDS,
        private readonly ?WebQueueWakeupThrottle     $wakeupThrottle = null,
    ) {
        if ($this->webQueueCooldownSeconds < 0) {
            throw new \InvalidArgumentException('Web queue cooldown must not be negative.');
        }
    }

    public function register(): void
    {
        if ($this->registered || !$this->runtime->isWebSapi()) {
            return;
        }

        // This must be enabled before registering the callback: a disconnected client must not cancel queue recovery.
        $this->runtime->ignoreUserAbort();
        $this->runtime->registerShutdownFunction($this->runOnShutdown(...));

        $this->registered = true;
    }

    /** Saves the session and releases its lock before any background work can begin. */
    public function closeSession(): void
    {
        if (!$this->runtime->closeSession()) {
            $this->logger->warning('Unable to close the active session before background work.');
        }
    }

    /** Marks a sent response as detached from the PHP process whenever the SAPI supports it. */
    public function finishResponse(?Request $request = null, ?Response $response = null): void
    {
        if ($this->responseFinished) {
            return;
        }

        if ($response?->isNotFound() === true || ($this->pdo instanceof PDO && $this->pdo->isUnavailable())) {
            $this->suppressBackgroundWork();
        }

        $this->performanceMonitor?->record();
        $this->queryProfiler?->record(request: $request, response: $response);

        $this->closeSession();

        $this->responseDetached = $this->runtime->finishResponse();
        $this->responseFinished = true;
        try {
            $this->runtime->startApmBackgroundTransaction();
        } catch (\Throwable $throwable) {
            $this->logger->warning('Unable to start an APM background transaction.', ['exception' => $throwable]);
        }
    }

    /** Keep latency-sensitive service requests from waiting for attached shutdown jobs. */
    public function suppressBackgroundWork(): void
    {
        $this->backgroundWorkSuppressed = true;
    }

    private function runOnShutdown(): void
    {
        try {
            if (!$this->responseFinished || $this->backgroundWorkSuppressed || $this->hasFatalError()) {
                return;
            }

            if ($this->pdo->inTransaction()) {
                $this->logger->warning('Shutdown background work was skipped because a database transaction is still active.');
                return;
            }

            $detached = $this->responseDetached && !$this->runtime->isDevelopmentServer();
            // A one-second attached slice starves handlers whose bounded network step needs longer:
            // QueueConsumer excludes them before the first attempt, so their rows can never advance.
            $requestedBudget = $detached
                ? self::DETACHED_WORK_BUDGET_SECONDS
                : self::ATTACHED_WORK_BUDGET_SECONDS;
            $maxJobs         = self::WEB_QUEUE_MAX_JOBS;
            $safeBudget      = $this->runtime->remainingExecutionSeconds(
                $this->requestStartedAt,
                $requestedBudget,
            );
            if ($safeBudget < 0.05) {
                $this->logger->notice('Shutdown background work was skipped because the request time limit is exhausted.');
                return;
            }

            $run = fn(): int => ($this->runnerFactory)()->run($safeBudget, $maxJobs, $this->webQueueCooldownSeconds);
            if ($this->wakeupThrottle !== null) {
                $this->wakeupThrottle->run($this->webQueueCooldownSeconds, $run);
            } else {
                $run();
            }
        } catch (\Throwable $throwable) {
            try {
                $this->logger->error('Shutdown background work failed.', ['exception' => $throwable]);
            } catch (\Throwable) {
                // A shutdown callback must never emit another failure.
            }
        }
    }

    private function hasFatalError(): bool
    {
        $lastErrorType = $this->runtime->lastErrorType();
        return $lastErrorType !== null && \in_array($lastErrorType, self::FATAL_ERROR_TYPES, true);
    }
}
