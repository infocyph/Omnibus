<?php

declare(strict_types=1);

/**
 * Exercise the validator using controlled evidence, not production certification.
 *
 * @return array{
 *     environment: array{stable: bool, runner_environment: string, release: string,
 *         http_server_workers: int, source_revision: string, fingerprint: string},
 *     workloads: list<array{name: string, concurrency: int, duration_seconds: float,
 *         metadata: array{host_processes_peak: int, expected_http_status: int,
 *             validated_output: bool, queue_depth_after: int, connections: int},
 *         result: array{attempted_operations: int, successful_operations: int,
 *             failed_operations: int, timeouts: int, successful_rpm: int,
 *             latency_ms: array{p50: float, p95: float, p99: float},
 *             cpu: array{seconds_per_successful_operation: float},
 *             memory: array{peak_mb: float, growth_mb: float}}}>
 * }
 */
function acceptanceFixture(string $variant, bool $hosted = false): array
{
    $workloads = [];
    foreach ([
        'request_host_cold' => [1, 1],
        'request_host_warm_c1' => [1, 1_000],
        'request_host_warm_c2' => [2, 2_000],
        'request_host_warm_c4' => [4, 4_000],
        'request_host_expected_failure' => [1, 1_000],
        'durable_delivery' => [2, 2_000],
    ] as $name => [$concurrency, $attempted]) {
        $workloads[] = [
            'name' => $name,
            'concurrency' => $concurrency,
            'duration_seconds' => 5.0,
            'metadata' => [
                'host_processes_peak' => 5,
                'expected_http_status' => $name === 'request_host_expected_failure' ? 503 : 200,
                'validated_output' => true,
                'queue_depth_after' => 0,
                'connections' => 2,
            ],
            'result' => [
                'attempted_operations' => $attempted,
                'successful_operations' => $attempted,
                'failed_operations' => 0,
                'timeouts' => 0,
                'successful_rpm' => match ($variant) {
                    'candidate-unbound' => 297_000,
                    'candidate-host-only' => 250_000,
                    'candidate-bound' => 247_500,
                    default => 300_000,
                },
                'latency_ms' => ['p50' => 1.0, 'p95' => 2.0, 'p99' => 3.0],
                'cpu' => ['seconds_per_successful_operation' => 0.0001],
                'memory' => ['peak_mb' => 180.0, 'growth_mb' => 0.02],
            ],
        ];
    }
    $revision = str_starts_with($variant, 'candidate-') ? 'candidate-revision' : 'baseline-revision';

    return [
        'environment' => [
            'stable' => !$hosted,
            'runner_environment' => $hosted ? 'github-hosted' : 'self-hosted',
            'release' => $variant,
            'http_server_workers' => 4,
            'source_revision' => $revision,
            'fingerprint' => 'identical-test-machine',
        ],
        'workloads' => $workloads,
    ];
}

/**
 * @param array<string, mixed> $document
 * @throws JsonException
 * @throws RuntimeException
 */
function writeAcceptanceFixture(string $file, array $document): void
{
    if (file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot write release validator fixture: ' . $file);
    }
}

/**
 * @throws JsonException
 * @throws RuntimeException
 */
function acceptanceFixtures(string $directory, bool $hosted = false): void
{
    foreach (['baseline', 'dependency-only', 'candidate-unbound', 'candidate-host-only', 'candidate-bound'] as $variant) {
        $document = acceptanceFixture($variant, $hosted);
        for ($trial = 1; $trial <= 7; $trial++) {
            writeAcceptanceFixture("$directory/$variant-$trial.json", $document);
        }
    }
}

/**
 * @return array{exit:int,output:string}
 * @phpstan-impure
 * @psalm-impure
 * @throws RuntimeException
 */
function validateAcceptance(string $directory, string $mode = 'dedicated'): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/release-acceptance.php', '--selftest', $mode],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $directory,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run release validator.');
    }

    $output = (string) stream_get_contents($pipes[1]);
    $output .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'output' => $output];
}

/**
 * @param array<string, mixed> $document
 * @throws JsonException
 * @throws RuntimeException
 */
function assertRejected(string $directory, array $document, string $reason): void
{
    acceptanceFixtures($directory);
    writeAcceptanceFixture("$directory/candidate-unbound-1.json", $document);
    $result = validateAcceptance($directory);
    if ($result['exit'] === 0 || !str_contains($result['output'], $reason)) {
        throw new RuntimeException('Validator did not reject ' . $reason . ': ' . $result['output']);
    }
}

/**
 * @throws JsonException
 * @throws RuntimeException
 */
function setAcceptanceRpm(string $directory, string $variant, float $rpm): void
{
    $document = acceptanceFixture($variant);
    $document['workloads'][3]['result']['successful_rpm'] = $rpm;
    for ($trial = 1; $trial <= 7; $trial++) {
        writeAcceptanceFixture("$directory/$variant-$trial.json", $document);
    }
}

$directory = sys_get_temp_dir() . '/omnibus-release-selftest-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create release self-test directory.');
}

try {
    acceptanceFixtures($directory);
    $pass = validateAcceptance($directory);
    if ($pass['exit'] !== 0) {
        throw new RuntimeException('Valid certification evidence rejected: ' . $pass['output']);
    }
    $report = json_decode($pass['output'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($report)
        || ($report['passed'] ?? false) !== true
        || !is_array($workloads = $report['workloads'] ?? null)
        || !is_array($unboundWorkloads = $workloads['candidate-unbound'] ?? null)
        || count($unboundWorkloads) !== 6
        || !is_array($comparisons = $report['comparisons'] ?? null)
        || !is_array($unbound = $comparisons[0] ?? null)
        || !is_array($bound = $comparisons[1] ?? null)
        || !is_array($unboundLimits = $unbound['limits'] ?? null)
        || !is_array($boundLimits = $bound['limits'] ?? null)
        || ($unboundLimits['rpm_regression_percent'] ?? null) !== 2
        || ($boundLimits['rpm_regression_percent'] ?? null) !== 3
        || ($report['budget_policy'] ?? null) !== 'omnibus-3.1-scoped-runwire-2026-11-02') {
        throw new RuntimeException('Release report lost per-workload evidence.');
    }
    setAcceptanceRpm($directory, 'candidate-bound', 243_750);
    $acceptedCost = validateAcceptance($directory);
    if ($acceptedCost['exit'] !== 0) {
        throw new RuntimeException('Approved 2.5% binding overhead rejected: ' . $acceptedCost['output']);
    }
    setAcceptanceRpm($directory, 'candidate-unbound', 292_500);
    $unboundCost = validateAcceptance($directory);
    if ($unboundCost['exit'] === 0 || !str_contains($unboundCost['output'], 'exceeds 2.0%')) {
        throw new RuntimeException('Binding trade-off weakened unbound 2% budget: ' . $unboundCost['output']);
    }
    acceptanceFixtures($directory);
    setAcceptanceRpm($directory, 'candidate-bound', 242_250);
    $excessBindingCost = validateAcceptance($directory);
    if ($excessBindingCost['exit'] === 0 || !str_contains($excessBindingCost['output'], 'exceeds 3.0%')) {
        throw new RuntimeException('Binding overhead exceeded its 3% cap: ' . $excessBindingCost['output']);
    }
    acceptanceFixtures($directory, true);
    $hosted = validateAcceptance($directory, 'hosted');
    if ($hosted['exit'] !== 0) {
        throw new RuntimeException('Valid matched hosted-runner evidence rejected: ' . $hosted['output']);
    }
    $hostedReport = json_decode($hosted['output'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($hostedReport)
        || ($hostedReport['certification_scope'] ?? null) !== 'github-hosted-matched'
        || ($hostedReport['environment_stable'] ?? null) !== false) {
        throw new RuntimeException('Hosted evidence incorrectly presented as dedicated certification.');
    }
    if (validateAcceptance($directory)['exit'] === 0) {
        throw new RuntimeException('Dedicated mode accepted hosted evidence.');
    }
    $short = "$directory/candidate-unbound-1.json";
    $shortDocument = acceptanceFixture('candidate-unbound', true);
    $shortDocument['workloads'][3]['duration_seconds'] = 0.45;
    writeAcceptanceFixture($short, $shortDocument);
    $shortResult = validateAcceptance($directory, 'hosted');
    if ($shortResult['exit'] === 0 || !str_contains($shortResult['output'], 'measurement window')) {
        throw new RuntimeException('Hosted mode accepted a sub-second throughput window.');
    }
    acceptanceFixtures($directory);
    if (validateAcceptance($directory, 'hosted')['exit'] === 0) {
        throw new RuntimeException('Hosted mode accepted dedicated evidence.');
    }
    $document = acceptanceFixture('candidate-unbound');
    array_pop($document['workloads']);
    assertRejected($directory, $document, 'Missing or unexpected benchmark workload');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][0] = $document['workloads'][1];
    assertRejected($directory, $document, 'Unknown or duplicate benchmark workload');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][2]['result']['timeouts'] = 1;
    assertRejected($directory, $document, 'Benchmark workload correctness');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][4]['metadata']['expected_http_status'] = 200;
    assertRejected($directory, $document, 'Expected-failure HTTP response');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][5]['metadata']['queue_depth_after'] = 1;
    assertRejected($directory, $document, 'Durable queue did not drain');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][3]['result']['latency_ms']['p95'] = -1;
    assertRejected($directory, $document, 'Invalid benchmark latency');
    $document = acceptanceFixture('candidate-unbound');
    $document['environment']['fingerprint'] = [];
    assertRejected($directory, $document, 'Incorrect runner mode');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][3]['result']['cpu'] = 'invalid';
    assertRejected($directory, $document, 'Missing Linux process-tree CPU/RSS measurements');
    $document = acceptanceFixture('candidate-unbound');
    $document['workloads'][3]['result']['latency_ms'] = ['p50' => 0, 'p95' => 0, 'p99' => 0];
    assertRejected($directory, $document, 'Missing positive warm c4 latency');
    acceptanceFixtures($directory);
    setAcceptanceRpm($directory, 'candidate-unbound', 270_000);
    $failed = validateAcceptance($directory);
    if ($failed['exit'] === 0 || !str_contains($failed['output'], 'rpm_regression_percent')) {
        throw new RuntimeException('2% release throughput budget was bypassed: ' . $failed['output']);
    }

    fwrite(STDOUT, 'Release validator self-test: passed (runner-mode separation, malformed evidence, scoped binding cost, and unbound throughput regression).' . PHP_EOL);
} finally {
    $files = glob($directory . '/*');
    foreach ($files === false ? [] : $files as $file) {
        unlink($file);
    }
    rmdir($directory);
}
