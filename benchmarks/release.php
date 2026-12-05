<?php

declare(strict_types=1);

use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Envelope\Envelope;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerTransport;
use Infocyph\Omnibus\Integration\DBLayer\QueueSchema;
use Infocyph\Omnibus\Serialization\CallbackMessageCodec;
use Infocyph\Omnibus\Serialization\CoreStampCodecs;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Serialization\MessageCodecRegistry;
use Infocyph\Omnibus\Serialization\StampCodecRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

final readonly class ReleaseDurableMessage
{
    public function __construct(public int $sequence) {}
}

/**
 * Accept only the benchmark's loopback HTTP routes; reconstruct the URL from validated values.
 *
 * @throws InvalidArgumentException
 */
function benchmarkLoopbackUrl(string $url): string
{
    if (preg_match('~\\Ahttp://127\\.0\\.0\\.1:([1-9][0-9]{0,4})(/|/failure)\\z~D', $url, $matches) !== 1
        || (int) $matches[1] > 65535) {
        throw new InvalidArgumentException('Expected a loopback benchmark URL.');
    }

    return 'http://127.0.0.1:' . (int) $matches[1] . ($matches[2] === '/failure' ? '/failure' : '/');
}

/**
 * @throws InvalidArgumentException
 */
function benchmarkRequestCount(string $value): string
{
    $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    if (!is_int($count)) {
        throw new InvalidArgumentException('Invalid HTTP benchmark request count.');
    }

    return (string) (int) $value;
}

/**
 * Match the two supported evidence destinations and reconstruct their paths.
 * Reject symlink directories and output files.
 *
 * @throws InvalidArgumentException
 * @throws RuntimeException
 */
function benchmarkOutputPath(string $requested): string
{
    if ($requested === 'build/benchmark-result.json') {
        $directory = dirname(__DIR__) . '/build';
        $name = 'benchmark-result.json';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create benchmark output directory.');
        }
    } elseif (preg_match('~\\A\\.\\./results/(baseline|dependency-only|candidate-unbound|candidate-host-only|candidate-bound)-([1-7])\\.json\\z~D', $requested, $matches) === 1) {
        $directory = dirname(__DIR__, 2) . '/results';
        $variant = match ($matches[1]) {
            'baseline' => 'baseline',
            'dependency-only' => 'dependency-only',
            'candidate-unbound' => 'candidate-unbound',
            'candidate-host-only' => 'candidate-host-only',
            default => 'candidate-bound',
        };
        $name = $variant . '-' . (int) $matches[2] . '.json';
    } else {
        throw new InvalidArgumentException('Expected build/benchmark-result.json or a matched results trial path.');
    }
    $path = $directory . '/' . $name;
    if (!is_dir($directory) || is_link($directory) || is_link($path)) {
        throw new RuntimeException('Unsafe benchmark evidence destination.');
    }

    return $path;
}

/**
 * @return array{status:int,latency:float,body:array<mixed>|null}
 */
function httpRequest(string $url): array
{
    $started = hrtime(true);
    http_clear_last_response_headers();
    $body = file_get_contents($url, false, stream_context_create([
        'http' => ['ignore_errors' => true, 'timeout' => 5.0, 'follow_location' => 0, 'max_redirects' => 0],
    ]));
    $status = 0;
    foreach (http_get_last_response_headers() ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', $header, $match) === 1) {
            $status = (int) $match[1];

            break;
        }
    }

    $decoded = benchmarkResponseBody(is_string($body) ? json_decode($body, true) : null);

    return [
        'status' => $status,
        'latency' => (hrtime(true) - $started) / 1_000_000,
        'body' => $decoded,
    ];
}

/** @return array<array-key, mixed>|null */
function benchmarkResponseBody(mixed $value): ?array
{
    return is_array($value) ? $value : null;
}

/**
 * @param array<array-key, mixed> $body
 * @return array{attempted:int,successful:int,timeouts:int,latencies:list<float>}
 * @throws InvalidArgumentException
 */
function httpClient(string $url, int $requests, int $status, array $body): array
{
    $url = benchmarkLoopbackUrl($url);
    $successful = $timeouts = 0;
    $latencies = [];
    for ($i = 0; $i < $requests; $i++) {
        $response = httpRequest($url);
        $latencies[] = $response['latency'];
        if ($response['status'] === $status && $response['body'] === $body) {
            $successful++;
        } elseif ($response['status'] === 0) {
            $timeouts++;
        }
    }

    return [
        'attempted' => $requests,
        'successful' => $successful,
        'timeouts' => $timeouts,
        'latencies' => $latencies,
    ];
}

if (($argv[1] ?? '') === 'http-client') {
    $expectedBody = json_decode($argv[5], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($expectedBody)) {
        throw new InvalidArgumentException('Expected an HTTP response object or array.');
    }
    fwrite(STDOUT, json_encode(httpClient(
        $argv[2],
        (int) $argv[3],
        (int) $argv[4],
        $expectedBody,
    ), JSON_THROW_ON_ERROR));

    exit(0);
}

/** @param list<float> $values */
function percentile(array $values, float $fraction): ?float
{
    if ($values === []) {
        return null;
    }
    sort($values, SORT_NUMERIC);

    return $values[max(0, (int) ceil((float) count($values) * $fraction) - 1)];
}

/**
 * @param list<float> $latencies
 * @param array<string,mixed> $metadata
 * @return array{
 *     name:string, type:string, metadata:array<string,mixed>, repetitions:int,
 *     warmup_operations:int, duration_seconds:float, concurrency:int,
 *     result:array{attempted_operations:int, successful_operations:int,
 *         failed_operations:int, timeouts:int, successful_rpm:float, error_rate:float,
 *         latency_ms:array{minimum:float|null,average:float|null,p50:float|null,p95:float|null,p99:float|null,maximum:float|null},
 *         cpu:array<string,float|null>,memory:array<string,float|null>,
 *         stability:array{status:string,spread_percent:float}}
 * }
 */
function workload(
    string $name,
    string $type,
    int $concurrency,
    int $attempted,
    int $successful,
    int $timeouts,
    float $seconds,
    array $latencies,
    array $metadata = [],
    int $warmup = 0,
): array {
    $failed = $attempted - $successful;
    $average = $latencies === [] ? null : array_sum($latencies) / (float) count($latencies);

    return [
        'name' => $name,
        'type' => $type,
        'metadata' => ['source_revision' => benchmarkSetting(getenv('OMNIBUS_BENCHMARK_REVISION'), 'unlabeled')] + $metadata,
        'repetitions' => max(1, $attempted),
        'warmup_operations' => $warmup,
        'duration_seconds' => $seconds,
        'concurrency' => $concurrency,
        'result' => [
            'attempted_operations' => $attempted,
            'successful_operations' => $successful,
            'failed_operations' => $failed,
            'timeouts' => $timeouts,
            'successful_rpm' => $seconds > 0.0 ? (float) $successful / $seconds * 60.0 : 0.0,
            'error_rate' => $attempted > 0 ? $failed / $attempted : 0.0,
            'latency_ms' => [
                'minimum' => $latencies === [] ? null : min($latencies),
                'average' => $average,
                'p50' => percentile($latencies, 0.50),
                'p95' => percentile($latencies, 0.95),
                'p99' => percentile($latencies, 0.99),
                'maximum' => $latencies === [] ? null : max($latencies),
            ],
            'cpu' => ['average_percent' => null, 'peak_percent' => null],
            'memory' => [
                'average_mb' => null,
                'peak_mb' => null,
                'growth_mb' => null,
            ],
            'stability' => ['status' => 'unverified', 'spread_percent' => 0.0],
        ],
    ];
}

/**
 * @return array{resource:resource,port:int}
 * @throws RuntimeException When a benchmark port cannot be reserved or resolved.
 */
function reservePort(): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $error);
    if (!is_resource($socket)) {
        throw new RuntimeException("Unable to reserve benchmark port: $error ($code).");
    }
    $name = stream_socket_get_name($socket, false);
    if (!is_string($name) || preg_match('/:(\d+)$/', $name, $match) !== 1) {
        throw new RuntimeException('Unable to resolve benchmark port.');
    }

    return ['resource' => $socket, 'port' => (int) $match[1]];
}

/**
 * @param resource $process
 * @param array{1: resource, 2: resource} $pipes
 * @return array{attempted:int,successful:int,timeouts:int,latencies:list<float>}
 * @throws JsonException
 * @throws RuntimeException
 */
function readBenchmarkClient($process, array $pipes): array
{
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || !is_string($output)) {
        throw new RuntimeException('Benchmark client failed: ' . trim((string) $error));
    }
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($result)) {
        throw new RuntimeException('Malformed benchmark client report.');
    }
    $attempted = $result['attempted'] ?? null;
    $successful = $result['successful'] ?? null;
    $timeouts = $result['timeouts'] ?? null;
    $samples = $result['latencies'] ?? null;
    if (!is_int($attempted) || !is_int($successful) || !is_int($timeouts) || !is_array($samples)) {
        throw new RuntimeException('Malformed benchmark client counters or latency samples.');
    }
    if ($attempted < 1 || $successful < 0 || $timeouts < 0
        || $successful + $timeouts > $attempted || count($samples) !== $attempted) {
        throw new RuntimeException('Inconsistent benchmark client counters or latency samples.');
    }
    $latencies = array_values(array_map(static function (mixed $sample): float {
        $latency = benchmarkHostNumber($sample);
        if ($latency < 0.0) {
            throw new RuntimeException('Negative benchmark client latency.');
        }

        return $latency;
    }, $samples));

    return ['attempted' => $attempted, 'successful' => $successful, 'timeouts' => $timeouts, 'latencies' => $latencies];
}

/** @throws RuntimeException */
function benchmarkHostNumber(mixed $value): float
{
    if (!is_numeric($value) || !is_finite((float) $value)) {
        throw new RuntimeException('Malformed benchmark measurement.');
    }

    return (float) $value;
}

/**
 * @param array<array-key,mixed> $body
 * @return array{
 *     name:string, type:string, metadata:array<string,mixed>, repetitions:int,
 *     warmup_operations:int, duration_seconds:float, concurrency:int,
 *     result:array{attempted_operations:int, successful_operations:int,
 *         failed_operations:int, timeouts:int, successful_rpm:float, error_rate:float,
 *         latency_ms:array{minimum:float|null,average:float|null,p50:float|null,p95:float|null,p99:float|null,maximum:float|null},
 *         cpu:array<string,float|null>,memory:array<string,float|null>,
 *         stability:array{status:string,spread_percent:float}}
 * }
 * @throws RuntimeException When a client fails or returns malformed measurements.
 * @throws JsonException When client JSON cannot be encoded or decoded.
 * @throws InvalidArgumentException When the HTTP benchmark request count is invalid.
 */
function concurrentHttp(string $name, string $url, int $concurrency, int $status, array $body): array
{
    $processes = [];
    $started = hrtime(true);
    for ($i = 0; $i < $concurrency; $i++) {
        $process = proc_open([
            PHP_BINARY, __FILE__, 'http-client', $url, benchmarkRequestCount(benchmarkSetting(getenv('OMNIBUS_BENCHMARK_REQUESTS_PER_CLIENT'), '100')), (string) $status,
            json_encode($body, JSON_THROW_ON_ERROR),
        ], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start benchmark client.');
        }
        $processes[] = [$process, [1 => $pipes[1], 2 => $pipes[2]]];
    }

    $attempted = $successful = $timeouts = 0;
    $latencies = [];
    foreach ($processes as [$process, $pipes]) {
        $result = readBenchmarkClient($process, $pipes);
        $attempted += $result['attempted'];
        $successful += $result['successful'];
        $timeouts += $result['timeouts'];
        array_push($latencies, ...$result['latencies']);
    }
    $seconds = (hrtime(true) - $started) / 1_000_000_000;

    return workload($name, 'http', $concurrency, $attempted, $successful, $timeouts, $seconds, $latencies, [
        'expected_http_status' => $status,
        'validated_output' => true,
        'server_implementation' => (int) benchmarkSetting(getenv('OMNIBUS_BENCHMARK_HTTP_WORKERS'), '1') > 1
            ? 'php-cli-built-in-multiworker'
            : 'php-cli-built-in-single-worker',
        'server_workers' => (int) benchmarkSetting(getenv('OMNIBUS_BENCHMARK_HTTP_WORKERS'), '1'),
        'client_processes' => $concurrency,
        'router_reconstructs_bus_per_request' => true,
    ], 25);
}

/**
 * @param array<array-key,mixed> $expected
 * @return array<string,mixed>
 * @throws RuntimeException When monitoring fails or reports invalid data.
 * @throws JsonException When client or monitor JSON is malformed.
 * @throws InvalidArgumentException When benchmark configuration is invalid.
 * @throws \Random\RandomException When allocating the private monitor directory fails.
 */
function observedHttp(
    string $name,
    string $url,
    int $concurrency,
    int $status,
    array $expected,
    int $hostPid,
    int $workerCount,
): array {
    $directory = sys_get_temp_dir() . '/omnibus-monitor-' . bin2hex(random_bytes(16));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Unable to allocate private host metric directory.');
    }
    $stop = $directory . '/stop';
    $report = $directory . '/report.json';
    $monitor = proc_open([
        PHP_BINARY, __DIR__ . '/host-process-monitor.php', (string) $hostPid,
    ], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $directory);
    if (!is_resource($monitor)) {
        rmdir($directory);

        throw new RuntimeException('Unable to launch host RSS/CPU sampling process.');
    }

    try {
        $workload = concurrentHttp($name, $url, $concurrency, $status, $expected);
    } finally {
        touch($stop);
        $monitorExit = proc_close($monitor);
    }

    try {
        if ($monitorExit !== 0) {
            throw new RuntimeException('Host RSS/CPU sampling failed.');
        }
        $json = file_get_contents($report);
        if ($json === false) {
            throw new RuntimeException('Unable to read host sampling report.');
        }
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_int($peak = $data['peak_process_count'] ?? null) || $peak < $workerCount
            || !is_int($interval = $data['sampling_interval_ms'] ?? null) || $interval < 1) {
            throw new RuntimeException('Host workers were not all observed in the process tree.');
        }
        $cpu = benchmarkHostNumber($data['cpu_seconds'] ?? null);
        $elapsed = benchmarkHostNumber($data['elapsed_seconds'] ?? null);
        $averageRss = benchmarkHostNumber($data['average_rss_bytes'] ?? null);
        $peakRss = benchmarkHostNumber($data['peak_rss_bytes'] ?? null);
        $growthRss = benchmarkHostNumber($data['rss_growth_bytes'] ?? null);
        if ($cpu < 0.0 || $elapsed <= 0.0 || $averageRss < 0.0 || $peakRss <= 0.0) {
            throw new RuntimeException('Invalid host sampling report.');
        }
        $success = $workload['result']['successful_operations'];
        $cpuPerSuccess = $success > 0 ? $cpu / (float) $success : null;
        $workload['metadata']['host_processes_peak'] = $peak;
        $workload['metadata']['host_cpu_seconds_per_success'] = $cpuPerSuccess;
        $workload['metadata']['host_sampling_interval_ms'] = $interval;
        $workload['result']['cpu'] = [
            'average_percent' => $cpu / $elapsed * 100.0,
            'peak_percent' => null,
            'seconds_per_successful_operation' => $cpuPerSuccess,
        ];
        $workload['result']['memory'] = [
            'average_mb' => $averageRss / 1_048_576.0,
            'peak_mb' => $peakRss / 1_048_576.0,
            'growth_mb' => max(0.0, $growthRss) / 1_048_576.0,
        ];

        return $workload;
    } finally {
        if (is_file($stop)) {
            unlink($stop);
        }
        if (is_file($report)) {
            unlink($report);
        }
        rmdir($directory);
    }
}

/** @throws RuntimeException */
function waitForBenchmarkHost(int $port): void
{
    $deadline = microtime(true) + 5.0;
    usleep(100_000);
    do {
        $probe = stream_socket_client("tcp://127.0.0.1:$port", $code, $error, 0.1);
        if (is_resource($probe)) {
            fclose($probe);

            return;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Benchmark host did not become ready.');
}

/**
 * @return list<array<string,mixed>>
 * @throws RuntimeException When the host or client validation fails.
 * @throws InvalidArgumentException When the configured worker count is invalid.
 * @throws JsonException When benchmark JSON cannot be processed.
 * @throws \Random\RandomException When allocating the private monitor directory fails.
 */
function httpBaselines(): array
{
    $reservation = reservePort();
    fclose($reservation['resource']);
    $port = $reservation['port'];
    $log = tempnam(sys_get_temp_dir(), 'omnibus-http-');
    if (!is_string($log)) {
        throw new RuntimeException('Unable to allocate benchmark host log.');
    }
    $workerCount = filter_var(benchmarkSetting(getenv('OMNIBUS_BENCHMARK_HTTP_WORKERS'), '1'), FILTER_VALIDATE_INT);
    if (!is_int($workerCount) || $workerCount < 1 || $workerCount > 16) {
        throw new InvalidArgumentException('HTTP benchmark worker count must be between 1 and 16.');
    }

    // PHP_CLI_SERVER_WORKERS creates actual independent accepting server processes.
    $environment = getenv();
    $environment['PHP_CLI_SERVER_WORKERS'] = (string) $workerCount;
    $process = proc_open([
        PHP_BINARY, '-S', "127.0.0.1:$port", 'benchmarks/release-host.php',
    ], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start benchmark host.');
    }

    try {
        waitForBenchmarkHost($port);

        $base = "http://127.0.0.1:$port";
        $started = hrtime(true);
        $cold = httpClient($base . '/', 1, 200, ['ok' => true, 'value' => 42]);
        $coldSeconds = (hrtime(true) - $started) / 1_000_000_000;
        if ($cold['successful'] !== 1) {
            throw new RuntimeException('Cold benchmark response was invalid.');
        }
        $warmup = httpClient($base . '/', 25, 200, ['ok' => true, 'value' => 42]);
        if ($warmup['successful'] !== 25) {
            throw new RuntimeException('Benchmark warmup response was invalid.');
        }

        $hostStatus = proc_get_status($process);
        $hostPid = $hostStatus['pid'];
        if ($hostPid < 1) {
            throw new RuntimeException('Unable to resolve benchmark server PID for monitoring.');
        }
        $workloads = [workload('request_host_cold', 'http', 1, 1, 1, 0, $coldSeconds, $cold['latencies'])];
        foreach ([1, 2, 4] as $concurrency) {
            $workloads[] = observedHttp("request_host_warm_c$concurrency", $base . '/', $concurrency, 200, ['ok' => true, 'value' => 42], $hostPid, $workerCount);
        }
        $workloads[] = observedHttp('request_host_expected_failure', $base . '/failure', 1, 503, ['ok' => false, 'error' => 'expected'], $hostPid, $workerCount);

        return $workloads;
    } finally {
        proc_terminate($process);
        proc_close($process);
        if (is_file($log)) {
            unlink($log);
        }
    }
}

/**
 * @return list<array<string,mixed>>
 * @throws RuntimeException When durable benchmark setup or validation fails.
 * @throws InvalidArgumentException When configuration or queue input is invalid.
 * @throws \Infocyph\DBLayer\Exceptions\ConnectionException When database connectivity fails.
 * @throws \Infocyph\DBLayer\Exceptions\QueryException When a database query fails.
 * @throws \Infocyph\DBLayer\Exceptions\SecurityException When DBLayer rejects a statement.
 * @throws \Infocyph\DBLayer\Exceptions\TransactionException When reservation transaction fails.
 * @throws \Infocyph\Runwire\Exception\CancelledException When a bound operation is cancelled.
 * @throws LogicException When durable queue state is inconsistent.
 * @throws UnexpectedValueException When a stored queue value is invalid.
 * @throws Exception When identifier generation fails.
 * @throws Throwable Propagated by DBLayer or a codec.
 */
function durableBaselines(): array
{
    $path = tempnam(sys_get_temp_dir(), 'omnibus-durable-');
    if (!is_string($path)) {
        throw new RuntimeException('Unable to allocate durable benchmark database.');
    }

    try {
        $config = ConnectionConfig::fromArray(['driver' => 'sqlite', 'database' => $path]);
        $first = new Connection($config);
        foreach (QueueSchema::statements('sqlite') as $statement) {
            $first->statement($statement);
        }
        $serializer = durableBenchmarkSerializer();
        $clock = new SystemClock();
        $transports = [
            new DBLayerTransport($first, $serializer, $clock),
            new DBLayerTransport(new Connection($config), $serializer, $clock),
        ];
        for ($i = 0; $i < 2_000; $i++) {
            $transports[0]->send(new Envelope(new ReleaseDurableMessage($i)), 'release');
        }

        $latencies = [];
        $handled = 0;
        $started = hrtime(true);
        while ($handled < 2_000) {
            $transport = $transports[intdiv($handled, 100) % 2 === 0 ? 0 : 1];
            $batchStarted = hrtime(true);
            $reservations = iterator_to_array($transport->receive('release', 100, 30.0), false);
            if ($reservations === []) {
                throw new RuntimeException('Durable benchmark stalled.');
            }
            $batchMs = (hrtime(true) - $batchStarted) / 1_000_000;
            foreach ($reservations as $reservation) {
                $transport->acknowledge($reservation);
                $latencies[] = (float) $batchMs / (float) count($reservations);
                $handled++;
            }
        }
        $seconds = (hrtime(true) - $started) / 1_000_000_000;
        if ($transports[0]->size('release') !== 0) {
            throw new RuntimeException('Durable benchmark left queued messages.');
        }

        return [workload('durable_delivery', 'queue-worker', 2, $handled, $handled, 0, $seconds, $latencies, [
            'driver' => 'sqlite',
            'batch_size' => 100,
            'queue_depth_after' => 0,
            'connections' => 2,
            'latency_phase' => 'receive',
        ])];
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/** @throws InvalidArgumentException When codec registration fails. */
function durableBenchmarkSerializer(): JsonEnvelopeSerializer
{
    return new JsonEnvelopeSerializer(
        new MessageCodecRegistry([new CallbackMessageCodec(
            'release.v1',
            ReleaseDurableMessage::class,
            static fn(ReleaseDurableMessage $message): array => ['sequence' => $message->sequence],
            static function (array $data): ReleaseDurableMessage {
                $sequence = $data['sequence'] ?? null;
                if (!is_int($sequence)) {
                    throw new UnexpectedValueException('Invalid durable benchmark message sequence.');
                }

                return new ReleaseDurableMessage($sequence);
            },
        )]),
        new StampCodecRegistry(CoreStampCodecs::all()),
    );
}

function benchmarkSetting(string|false $value, string $default): string
{
    return $value === false || $value === '' || $value === '0' ? $default : $value;
}

function cpuModel(): string
{
    $contents = is_readable('/proc/cpuinfo') ? file_get_contents('/proc/cpuinfo') : false;
    if (is_string($contents) && preg_match('/^model name\s*:\s*(.+)$/m', $contents, $match) === 1) {
        return trim($match[1]);
    }

    return php_uname('m');
}

$output = benchmarkOutputPath($argv[1] ?? 'build/benchmark-result.json');
$document = [
    'schema_version' => 1,
    'generated_at' => (new DateTimeImmutable())->format(DATE_ATOM),
    'environment' => [
        'stable' => getenv('OMNIBUS_BENCHMARK_STABLE') === '1',
        'fingerprint' => hash('sha256', PHP_VERSION . '|' . PHP_OS_FAMILY . '|' . php_uname('r') . '|' . cpuModel()),
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'operating_system' => php_uname('s') . ' ' . php_uname('r'),
        'cpu_model' => cpuModel(),
        'memory_limit' => benchmarkSetting(ini_get('memory_limit'), 'unknown'),
        'opcache' => extension_loaded('Zend OPcache') ? (string) ini_get('opcache.enable_cli') : false,
        'jit' => benchmarkSetting(ini_get('opcache.jit'), 'off'),
        'xdebug' => extension_loaded('xdebug'),
        'extensions' => get_loaded_extensions(),
        'runner' => getenv('GITHUB_ACTIONS') === 'true' ? 'github-actions' : 'local',
        'runner_environment' => benchmarkSetting(getenv('RUNNER_ENVIRONMENT'), 'local'),
        'release' => benchmarkSetting(getenv('OMNIBUS_BENCHMARK_RELEASE'), 'unlabeled'),
        'source_revision' => benchmarkSetting(getenv('OMNIBUS_BENCHMARK_REVISION'), 'unlabeled'),
        'http_server_implementation' => 'php-cli-built-in-multiworker-when-configured',
        'http_server_workers' => (int) benchmarkSetting(getenv('OMNIBUS_BENCHMARK_HTTP_WORKERS'), '1'),
    ],
    'workloads' => [...httpBaselines(), ...durableBaselines()],
];
file_put_contents($output, json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
fwrite(STDOUT, json_encode([$document], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
