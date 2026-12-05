<?php

declare(strict_types=1);

/** @param list<float> $numbers */
function benchmarkMedian(array $numbers): float
{
    sort($numbers, SORT_NUMERIC);

    return $numbers[intdiv(count($numbers), 2)];
}

/** @param list<float> $numbers */
function benchmarkCv(array $numbers): float
{
    $mean = array_sum($numbers) / (float) count($numbers);
    $variance = 0.0;
    foreach ($numbers as $number) {
        $variance += ($number - $mean) ** 2;
    }

    return sqrt($variance / (float) count($numbers)) / $mean;
}

/** @throws RuntimeException */
function benchmarkNumber(mixed $value, string $message): float
{
    if (!is_numeric($value) || !is_finite((float) $value)) {
        throw new RuntimeException($message);
    }

    return (float) $value;
}

/**
 * Accept only the matched evidence directory or the isolated self-test directory.
 *
 * @throws InvalidArgumentException
 */
function benchmarkEvidenceDirectory(string $requested): string
{
    if ($requested === 'results') {
        $directory = dirname(__DIR__, 2) . '/results';
    } elseif ($requested === '--selftest') {
        $directory = getcwd();
        if ($directory === false || dirname($directory) !== rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            || preg_match('/\Aomnibus-release-selftest-[a-f0-9]{16}\z/D', basename($directory)) !== 1) {
            throw new InvalidArgumentException('Expected an isolated self-test working directory.');
        }
    } else {
        throw new InvalidArgumentException('Expected results or --selftest.');
    }
    if (!is_dir($directory) || is_link($directory)) {
        throw new InvalidArgumentException('Unsafe benchmark evidence directory.');
    }

    return $directory;
}

$directory = benchmarkEvidenceDirectory($argv[1] ?? '');
$mode = $argv[2] ?? 'dedicated';
if (!in_array($mode, ['dedicated', 'hosted'], true)) {
    throw new InvalidArgumentException('Expected dedicated or hosted benchmark mode.');
}
if (!is_dir($directory)) {
    throw new InvalidArgumentException('Expected directory containing matched benchmark trial JSON.');
}
$results = [];
$workloadSummaries = [];
$fingerprint = null;
$revisions = [];
$failures = [];
$requiredWorkloads = [
    'request_host_cold' => [1, 1],
    'request_host_warm_c1' => [1, 1_000],
    'request_host_warm_c2' => [2, 2_000],
    'request_host_warm_c4' => [4, 4_000],
    'request_host_expected_failure' => [1, 1_000],
    'durable_delivery' => [2, 2_000],
];
foreach (['baseline', 'dependency-only', 'candidate-unbound', 'candidate-host-only', 'candidate-bound'] as $variant) {
    $files = glob($directory . '/' . $variant . '-*.json');
    if (!is_array($files) || count($files) !== 7) {
        throw new RuntimeException('Exactly seven independent trials required for ' . $variant);
    }
    $trials = [];
    $workloadSamples = [];
    foreach ($files as $file) {
        if (is_link($file) || !is_file($file)) {
            throw new RuntimeException('Unsafe benchmark evidence file: ' . $file);
        }
        $json = file_get_contents($file);
        if ($json === false) {
            throw new RuntimeException('Cannot read benchmark evidence: ' . $file);
        }
        $document = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($document)) {
            throw new RuntimeException('Malformed benchmark evidence: ' . $file);
        }
        $env = $document['environment'] ?? null;
        $expectedStable = $mode === 'dedicated';
        $expectedRunner = $mode === 'hosted' ? 'github-hosted' : 'self-hosted';
        if (!is_array($env)
            || ($env['stable'] ?? null) !== $expectedStable
            || ($env['runner_environment'] ?? null) !== $expectedRunner
            || ($env['release'] ?? '') !== $variant
            || ($env['http_server_workers'] ?? null) !== 4
            || !is_string($env['source_revision'] ?? null)
            || $env['source_revision'] === ''
            || $env['source_revision'] === 'unlabeled'
            || !is_string($env['fingerprint'] ?? null)
            || $env['fingerprint'] === '') {
            throw new RuntimeException('Incorrect runner mode, unlabelled source, or host trial: ' . $file);
        }
        if ($fingerprint !== null && $fingerprint !== $env['fingerprint']) {
            throw new RuntimeException('Benchmark environment fingerprint changed between trials.');
        }
        $fingerprint = $env['fingerprint'];
        $revisions[$variant][$env['source_revision']] = true;
        $workloads = $document['workloads'] ?? null;
        if (!is_array($workloads) || count($workloads) !== count($requiredWorkloads)) {
            throw new RuntimeException('Missing or unexpected benchmark workload: ' . $file);
        }
        $seen = [];
        foreach ($workloads as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Unknown or duplicate benchmark workload: ' . $file);
            }
            $name = $entry['name'] ?? null;
            if (!is_string($name) || !isset($requiredWorkloads[$name]) || isset($seen[$name])) {
                throw new RuntimeException('Unknown or duplicate benchmark workload: ' . $file);
            }
            $seen[$name] = true;
            $result = $entry['result'] ?? null;
            [$concurrency, $minimum] = $requiredWorkloads[$name];
            if (!is_array($result) || ($entry['concurrency'] ?? null) !== $concurrency
                || !is_int($attempted = $result['attempted_operations'] ?? null)
                || $attempted < $minimum
                || ($result['successful_operations'] ?? null) !== $attempted
                || ($result['failed_operations'] ?? null) !== 0
                || ($result['timeouts'] ?? null) !== 0) {
                throw new RuntimeException('Benchmark workload correctness or depth failed: ' . $name);
            }
            $rpm = benchmarkNumber(
                $result['successful_rpm'] ?? null,
                'Benchmark workload correctness or depth failed: ' . $name,
            );
            if ($rpm <= 0.0) {
                throw new RuntimeException('Benchmark workload correctness or depth failed: ' . $name);
            }
            $latencies = $result['latency_ms'] ?? null;
            if (!is_array($latencies)) {
                throw new RuntimeException('Missing benchmark latencies: ' . $name);
            }
            $latencyError = 'Invalid benchmark latency: ' . $name;
            $p50 = benchmarkNumber($latencies['p50'] ?? null, $latencyError);
            $p95 = benchmarkNumber($latencies['p95'] ?? null, $latencyError);
            $p99 = benchmarkNumber($latencies['p99'] ?? null, $latencyError);
            if ($p50 < 0.0 || $p95 < 0.0 || $p99 < 0.0) {
                throw new RuntimeException($latencyError);
            }
            if ($p50 > $p95 || $p95 > $p99) {
                throw new RuntimeException('Out-of-order benchmark latency percentiles: ' . $name);
            }
            $metadata = $entry['metadata'] ?? null;
            if ($name === 'request_host_expected_failure'
                && (!is_array($metadata)
                    || ($metadata['expected_http_status'] ?? null) !== 503
                    || ($metadata['validated_output'] ?? null) !== true)) {
                throw new RuntimeException('Expected-failure HTTP response was not validated.');
            }
            if ($name === 'durable_delivery'
                && (!is_array($metadata)
                    || ($metadata['queue_depth_after'] ?? null) !== 0
                    || ($metadata['connections'] ?? null) !== 2)) {
                throw new RuntimeException('Durable queue did not drain on the expected connections.');
            }
            $workloadSamples[$name][] = [
                'rpm' => $rpm,
                'p50' => $p50,
                'p95' => $p95,
                'p99' => $p99,
            ];
            if ($name !== 'request_host_warm_c4') {
                continue;
            }

            if ($attempted < 4_000 || !is_array($metadata)
                || !is_int($metadata['host_processes_peak'] ?? null)
                || $metadata['host_processes_peak'] < 5) {
                throw new RuntimeException('Correct responses, throughput depth or live workers missing.');
            }
            $windowError = 'Hosted warm c4 measurement window must be at least three seconds: ' . $file;
            $window = benchmarkNumber($entry['duration_seconds'] ?? ($mode === 'hosted' ? null : 0.0), $windowError);
            if ($window < 0.0 || ($mode === 'hosted' && $window < 3.0)) {
                throw new RuntimeException($windowError);
            }
            $resourceError = 'Missing Linux process-tree CPU/RSS measurements.';
            $cpuMetrics = $result['cpu'] ?? null;
            $memory = $result['memory'] ?? null;
            if (!is_array($cpuMetrics) || !is_array($memory)) {
                throw new RuntimeException($resourceError);
            }
            $cpu = benchmarkNumber($cpuMetrics['seconds_per_successful_operation'] ?? null, $resourceError);
            $rss = benchmarkNumber($memory['growth_mb'] ?? null, $resourceError);
            $rssPeak = benchmarkNumber($memory['peak_mb'] ?? null, $resourceError);
            if ($cpu <= 0.0 || $rssPeak <= 0.0 || $p95 <= 0.0 || $p99 <= 0.0) {
                throw new RuntimeException('Missing positive warm c4 latency or Linux process-tree CPU/RSS measurements.');
            }
            $rssGrowth = max(0.0, $rss) * 10_000.0 / (float) $attempted;
            if ($rssGrowth > 4.0) {
                $failures[] = sprintf('%s grew %.3f MiB RSS per 10k correct requests', $variant, $rssGrowth);
            }
            $trials[] = [
                'rpm' => $rpm,
                'window_seconds' => $window,
                'p95' => $p95,
                'p99' => $p99,
                'cpu' => $cpu,
                'rss_peak' => $rssPeak,
                'rss_growth_10k' => $rssGrowth,
            ];
        }
        if (!isset($seen['request_host_warm_c4'])) {
            throw new RuntimeException('Exactly one warm c4 HTTP workload is required.');
        }
    }
    if (count($revisions[$variant]) !== 1) {
        throw new RuntimeException('Multiple source revisions in one trial variant.');
    }
    if (count($trials) !== 7) {
        throw new RuntimeException('Missing warm c4 benchmark trials: ' . $variant);
    }
    foreach ($workloadSamples as $name => $samples) {
        if (count($samples) !== 7) {
            throw new RuntimeException('Missing workload trials: ' . $name);
        }
        $workloadSummaries[$variant][$name] = [
            'rpm' => benchmarkMedian(array_column($samples, 'rpm')),
            'p50' => benchmarkMedian(array_column($samples, 'p50')),
            'p95' => benchmarkMedian(array_column($samples, 'p95')),
            'p99' => benchmarkMedian(array_column($samples, 'p99')),
        ];
    }
    $rpmSamples = array_column($trials, 'rpm');
    $cv = benchmarkCv($rpmSamples);
    if ($cv > 0.02) {
        $failures[] = sprintf('%s RPM CV %.2f%% exceeds matched-trial 2%%', $variant, $cv * 100.0);
    }
    $results[$variant] = [
        'rpm' => benchmarkMedian($rpmSamples),
        'window_seconds' => benchmarkMedian(array_column($trials, 'window_seconds')),
        'p95' => benchmarkMedian(array_column($trials, 'p95')),
        'p99' => benchmarkMedian(array_column($trials, 'p99')),
        'cpu' => benchmarkMedian(array_column($trials, 'cpu')),
        'rss_peak' => benchmarkMedian(array_column($trials, 'rss_peak')),
        'rss_growth_10k' => benchmarkMedian(array_column($trials, 'rss_growth_10k')),
        'rpm_cv_percent' => $cv * 100.0,
        'trial_rpm' => $rpmSamples,
        'trial_windows_seconds' => array_column($trials, 'window_seconds'),
    ];
}
if (array_keys($revisions['baseline']) !== array_keys($revisions['dependency-only'])
    || array_keys($revisions['candidate-unbound']) !== array_keys($revisions['candidate-host-only'])
    || array_keys($revisions['candidate-unbound']) !== array_keys($revisions['candidate-bound'])) {
    throw new RuntimeException('Source-revision mismatches between matched variants.');
}
$comparisons = [];
// The owner accepted the profiled Runwire guard cost on 2026-10-08.
// Scope the trade-off to binding overhead; ordinary dispatch retains 2%.
// Policy rationale and review conditions: docs/performance.rst.
foreach ([['baseline', 'candidate-unbound', 2], ['candidate-host-only', 'candidate-bound', 3]] as [$baseline, $candidate, $rpmLimit]) {
    $a = $results[$baseline];
    $b = $results[$candidate];
    $deltas = [
        'rpm_regression_percent' => 100.0 * (1.0 - $b['rpm'] / $a['rpm']),
        'p95_regression_percent' => 100.0 * ($b['p95'] / $a['p95'] - 1.0),
        'p99_regression_percent' => 100.0 * ($b['p99'] / $a['p99'] - 1.0),
        'cpu_regression_percent' => 100.0 * ($b['cpu'] / $a['cpu'] - 1.0),
    ];
    $limits = ['rpm_regression_percent' => $rpmLimit, 'p95_regression_percent' => 15, 'p99_regression_percent' => 20, 'cpu_regression_percent' => 5];
    foreach ($limits as $metric => $limit) {
        if ($deltas[$metric] > $limit) {
            $failures[] = sprintf('%s vs %s: %s %.3f%% exceeds %.1f%%', $candidate, $baseline, $metric, $deltas[$metric], $limit);
        }
    }
    $comparisons[] = ['baseline' => $baseline, 'candidate' => $candidate, 'limits' => $limits, 'deltas' => $deltas];
}
fwrite(STDOUT, json_encode([
    'passed' => $failures === [],
    'candidate_revision' => array_key_first($revisions['candidate-unbound']),
    'budget_policy' => 'omnibus-3.1-scoped-runwire-2026-11-02',
    'certification_scope' => $mode === 'hosted' ? 'github-hosted-matched' : 'isolated-dedicated',
    'environment_stable' => $mode === 'dedicated',
    'runner_environment' => $mode === 'hosted' ? 'github-hosted' : 'self-hosted',
    'environment_fingerprint' => $fingerprint,
    'variants' => $results,
    'workloads' => $workloadSummaries,
    'comparisons' => $comparisons,
    'failures' => $failures,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
if ($failures !== []) {
    throw new RuntimeException('Matched release performance failed its scoped budgets.');
}
