<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

/**
 * Runs the steps of one include level for the {@see RelatedIncludeBatcher}. A step loads
 * one relation and returns what the walk descends into next.
 *
 * A step that may read through a {@see DefersBatchesInterface} provider runs in a fiber, so
 * a {@see Deferred} it waits on pauses it. Every other step runs as a plain call. A step
 * that finishes without waiting returns its result at once. {@see settle()} then settles
 * every provider a paused step waits on, resumes the steps until they finish, and returns
 * their results in the order the steps started. After each step, every provider a step waits
 * on that implements {@see ProgressesDeferredInterface} moves its reads along, so reads it
 * started progress while the other steps run.
 *
 * @internal
 *
 * @template TNext
 */
final class IncludeLevelRun
{
    /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, true>|null */
    private static ?\WeakMap $steps = null;

    /** @var array<int, array{fiber: \Fiber<mixed, mixed, mixed, mixed>, waitsOn: Deferred<mixed>}> */
    private array $waiting = [];

    private int $started = 0;

    /**
     * Whether `$fiber` runs a step of an include level.
     *
     * @param \Fiber<mixed, mixed, mixed, mixed>|null $fiber
     */
    public static function isStep(?\Fiber $fiber): bool
    {
        return $fiber !== null && self::$steps !== null && isset(self::$steps[$fiber]);
    }

    /**
     * Runs `$step` and returns its result, or `null` when it waits on a deferred read and
     * {@see settle()} returns its result instead. Only a step that `$defers` can wait.
     *
     * @param \Closure(): list<TNext> $step
     *
     * @return list<TNext>|null
     */
    public function start(\Closure $step, bool $defers): ?array
    {
        $order = $this->started++;
        if (!$defers) {
            $result = $step();
            $this->progress();

            return $result;
        }

        /** @var \Fiber<mixed, mixed, mixed, mixed> $fiber */
        $fiber = new \Fiber($step);
        self::$steps ??= new \WeakMap();
        self::$steps[$fiber] = true;

        $suspended = $fiber->start();
        if ($fiber->isTerminated()) {
            $this->progress();

            return self::result($fiber);
        }

        $this->waiting[$order] = ['fiber' => $fiber, 'waitsOn' => self::deferred($suspended)];
        $this->progress();

        return null;
    }

    /**
     * Settles the reads the waiting steps wait on, resumes each step until it finishes, and
     * returns their results in the order the steps started.
     *
     * @return list<TNext>
     */
    public function settle(): array
    {
        $finished = [];
        while ($this->waiting !== []) {
            $providers = [];
            foreach ($this->waiting as $entry) {
                if (!$entry['waitsOn']->isSettled()) {
                    $provider = $entry['waitsOn']->provider();
                    $providers[\spl_object_id($provider)] = $provider;
                }
            }
            foreach ($providers as $provider) {
                $provider->settleDeferred();
            }

            $waiting = $this->waiting;
            $this->waiting = [];
            foreach ($waiting as $order => $entry) {
                $suspended = $entry['fiber']->resume();
                if ($entry['fiber']->isTerminated()) {
                    $finished[$order] = self::result($entry['fiber']);

                    continue;
                }
                $this->waiting[$order] = ['fiber' => $entry['fiber'], 'waitsOn' => self::deferred($suspended)];
                $this->progress();
            }
        }

        \ksort($finished);
        $next = [];
        foreach ($finished as $result) {
            foreach ($result as $item) {
                $next[] = $item;
            }
        }

        return $next;
    }

    /**
     * Moves along the reads of every provider a waiting step waits on that can.
     */
    private function progress(): void
    {
        $providers = [];
        foreach ($this->waiting as $entry) {
            $provider = $entry['waitsOn']->provider();
            if ($provider instanceof ProgressesDeferredInterface) {
                $providers[\spl_object_id($provider)] = $provider;
            }
        }
        foreach ($providers as $provider) {
            $provider->progressDeferred();
        }
    }

    /**
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     *
     * @return list<TNext>
     */
    private static function result(\Fiber $fiber): array
    {
        /** @var list<TNext> */
        return $fiber->getReturn();
    }

    /**
     * @return Deferred<mixed>
     */
    private static function deferred(mixed $suspended): Deferred
    {
        if (!$suspended instanceof Deferred) {
            throw new \LogicException('An include step was suspended by something other than a deferred read. A data provider read may wait only on a Deferred.');
        }

        return $suspended;
    }
}
