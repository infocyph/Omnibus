<?php

declare(strict_types=1);

/** @return list<int> */
function observedPids(int $root): array
{
    $pending = [$root];
    $visited = [];
    while ($pending !== []) {
        $pid = array_pop($pending);
        if (isset($visited[$pid]) || !is_dir('/proc/' . $pid)) {
            continue;
        }
        $visited[$pid] = true;
        foreach (observedChildPids($pid) as $child) {
            $pending[] = $child;
        }
    }

    return array_keys($visited);
}

/** @return list<int> */
function observedChildPids(int $pid): array
{
    $path = sprintf('/proc/%d/task/%d/children', $pid, $pid);
    $text = is_readable($path) ? file_get_contents($path) : false;
    if (!is_string($text) || trim($text) === '') {
        return [];
    }
    $children = [];
    $tokens = preg_split('/\s+/', trim($text));
    foreach ($tokens === false ? [] : $tokens as $child) {
        if (ctype_digit($child)) {
            $children[] = (int) $child;
        }
    }

    return $children;
}

/** @return array{rss_bytes:int,cpu_nanoseconds:int,processes:int} */
function processSample(int $root): array
{
    $rss = $cpu = 0;
    $pids = observedPids($root);
    foreach ($pids as $pid) {
        $statusPath = sprintf('/proc/%d/status', $pid);
        $status = is_readable($statusPath) ? file_get_contents($statusPath) : false;
        if (is_string($status) && preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $match) === 1) {
            $rss += (int) $match[1] * 1024;
        }
        $schedPath = sprintf('/proc/%d/schedstat', $pid);
        $sched = is_readable($schedPath) ? file_get_contents($schedPath) : false;
        if (is_string($sched) && preg_match('/^(\d+)/', $sched, $match) === 1) {
            $cpu += (int) $match[1];
        }
    }

    return ['rss_bytes' => $rss, 'cpu_nanoseconds' => $cpu, 'processes' => count($pids)];
}

/**
 * Confine monitor markers to the tempnam-generated files for this benchmark.
 *
 * @psalm-taint-escape file
 * @throws InvalidArgumentException
 */
function monitorPath(string $requested, string $prefix): string
{
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
    $name = basename($requested);
    if (dirname($requested) !== $directory || !str_starts_with($name, $prefix)
        || preg_match('/\\Aomnibus-monitor-(?:stop|data)-[a-zA-Z0-9]+\\z/D', $name) !== 1
        || is_link($requested)) {
        throw new InvalidArgumentException('Invalid monitor marker path.');
    }

    return $directory . '/' . $name;
}

$root = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT);
$stopFile = monitorPath($argv[2] ?? '', 'omnibus-monitor-stop-');
$report = monitorPath($argv[3] ?? '', 'omnibus-monitor-data-');
if (!is_int($root) || $root < 1) {
    throw new InvalidArgumentException('Expected server PID, stop-marker and report file.');
}

$samples = [];
while (!is_file($stopFile)) {
    $samples[] = ['at' => hrtime(true)] + processSample($root);
    usleep(20_000);
}
$samples[] = ['at' => hrtime(true)] + processSample($root);
if (count($samples) < 2) {
    throw new RuntimeException('Host sampler did not capture two measurements.');
}
$first = $samples[0];
$last = $samples[count($samples) - 1];
$elapsed = max(0.000001, ($last['at'] - $first['at']) / 1_000_000_000);
$cpuSeconds = max(0, $last['cpu_nanoseconds'] - $first['cpu_nanoseconds']) / 1_000_000_000;
$peakRss = max(array_column($samples, 'rss_bytes'));
$averageRss = array_sum(array_column($samples, 'rss_bytes')) / count($samples);
$maxProcesses = max(array_column($samples, 'processes'));
if ($maxProcesses < 1 || $peakRss <= 0) {
    throw new RuntimeException('No live host process RSS was observed.');
}
file_put_contents($report, json_encode([
    'elapsed_seconds' => $elapsed,
    'cpu_seconds' => $cpuSeconds,
    'average_rss_bytes' => $averageRss,
    'peak_rss_bytes' => $peakRss,
    'rss_growth_bytes' => $last['rss_bytes'] - $first['rss_bytes'],
    'peak_process_count' => $maxProcesses,
    'sampling_interval_ms' => 20,
    'samples' => count($samples),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
