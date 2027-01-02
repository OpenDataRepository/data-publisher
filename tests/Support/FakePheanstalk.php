<?php

namespace ODR\Tests\Support;

use Pheanstalk\Pheanstalk;

/**
 * Stands in for the beanstalkd client: records jobs, never opens a connection, so the tests can't
 * put work on the dev sites' queues.  reserve() never returns a job.
 */
class FakePheanstalk extends Pheanstalk
{
    /** @var array<int,array{tube:string,data:mixed,priority:int,delay:int,ttr:int}> */
    public static array $jobs = array();
    private static int $next_id = 1;
    private string $tube = 'default';

    public function __construct($host = null, $port = null, $connectTimeout = null)
    {
        // deliberately no parent constructor: there is no connection
    }

    public static function reset(): void
    {
        self::$jobs = array();
        self::$next_id = 1;
    }

    /** @return array */
    public static function jobsIn(string $tube): array
    {
        return array_values(array_filter(self::$jobs, static fn($j) => $j['tube'] === $tube));
    }

    public function useTube($tube)
    {
        $this->tube = (string)$tube;
        return $this;
    }

    public function watch($tube)
    {
        return $this;
    }

    public function ignore($tube)
    {
        return $this;
    }

    public function put($data, $priority = self::DEFAULT_PRIORITY, $delay = self::DEFAULT_DELAY, $ttr = self::DEFAULT_TTR)
    {
        $id = self::$next_id++;
        self::$jobs[$id] = array('tube' => $this->tube, 'data' => $data, 'priority' => (int)$priority, 'delay' => (int)$delay, 'ttr' => (int)$ttr);
        return $id;
    }

    public function reserve($timeout = null)
    {
        return false;
    }

    public function delete($job)
    {
    }

    public function release($job, $priority = self::DEFAULT_PRIORITY, $delay = self::DEFAULT_DELAY)
    {
        return $this;
    }

    public function bury($job, $priority = self::DEFAULT_PRIORITY)
    {
    }

    public function kick($max)
    {
        return 0;
    }

    public function touch($job)
    {
    }

    public function pauseTube($tube, $delay)
    {
    }

    public function listTubes()
    {
        return array_values(array_unique(array_merge(array('default'), array_column(self::$jobs, 'tube'))));
    }

    public function listTubesWatched()
    {
        return array('default');
    }

    public function listTubeUsed()
    {
        return $this->tube;
    }

    public function stats()
    {
        return array('current-jobs-ready' => count(self::$jobs));
    }

    public function statsTube($tube)
    {
        return array('name' => $tube, 'current-jobs-ready' => count(self::jobsIn((string)$tube)), 'current-jobs-reserved' => 0);
    }

    public function statsJob($job)
    {
        return array();
    }

    public function peek($jobId)
    {
        return false;
    }

    public function peekReady()
    {
        return false;
    }

    public function peekDelayed()
    {
        return false;
    }

    public function peekBuried()
    {
        return false;
    }
}
