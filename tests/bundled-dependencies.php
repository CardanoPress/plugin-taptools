<?php // phpcs:ignore PSR1.Files.SideEffects.FoundWithSymbols

/**
 * Loads only the shipped dependencies, the way the plugin does, and prints OK when they work on their own.
 *
 * Run standalone in a fresh PHP process: `php tests/bundled-dependencies.php`. WordPress is replaced by
 * the few stubs the Jetpack autoloader calls while loading. The TapTools client talks to a mock handler,
 * never to the live API.
 *
 * @package ThemePlate
 */

use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Handler\MockHandler;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Request;
use CardanoPress\Dependencies\GuzzleHttp\Psr7\Response;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use CardanoPress\Foundation\AbstractApplication;
use PBWebDev\CardanoPress\TapTools\Client;

$root = dirname(__DIR__);
$bundle = $root . '/dependencies/';
$expected = [
    'cardanopress/framework' => '2.19.3',
    'kermage/external-update-manager' => '3.1.0',
];

define('WP_PLUGIN_DIR', dirname($root));
define('WPMU_PLUGIN_DIR', WP_PLUGIN_DIR . '/mu-plugins');

function wp_normalize_path(string $path): string
{
    return str_replace('\\', '/', $path);
}

function trailingslashit(string $value): string
{
    return rtrim($value, '/\\') . '/';
}

/** @param mixed ...$args */
function add_action(...$args): bool
{
    return true;
}

/** @param mixed ...$args */
function add_filter(...$args): bool
{
    return true;
}

function did_action(string $hook): int
{
    return 1;
}

/**
 * @param mixed $fallback
 * @return mixed
 */
function get_option(string $option, $fallback = false)
{
    return [];
}

/**
 * @param mixed $fallback
 * @return mixed
 */
function get_site_option(string $option, $fallback = false)
{
    return [];
}

/** @return mixed */
function get_transient(string $transient)
{
    return false;
}

/** @param mixed $value */
function set_transient(string $transient, $value, int $expiration = 0): bool
{
    return true;
}

function is_multisite(): bool
{
    return false;
}

require $bundle . 'vendor/autoload_packages.php';

$failures = [];

$locked = [];

foreach (json_decode((string) file_get_contents($bundle . 'composer.lock'), true)['packages'] as $package) {
    $locked[$package['name']] = ltrim($package['version'], 'v');
}

$classmap = require $bundle . 'vendor/composer/jetpack_autoload_classmap.php';
$filemap = require $bundle . 'vendor/composer/jetpack_autoload_filemap.php';
$manifest = [
    'cardanopress/framework' => $classmap[AbstractApplication::class]['version'] ?? null,
];

foreach ($filemap as $file) {
    if (false !== strpos($file['path'], '/kermage/external-update-manager/')) {
        $manifest['kermage/external-update-manager'] = $file['version'];
    }
}

$eumClass = 'External_Update_Manager_' . str_replace('.', '_', $expected['kermage/external-update-manager']);
$sources = [
    'cardanopress/framework' => AbstractApplication::class,
    'kermage/external-update-manager' => $eumClass,
];

foreach ($expected as $name => $version) {
    if (($locked[$name] ?? null) !== $version) {
        $failures[] = sprintf('%s is locked at %s, not %s', $name, $locked[$name] ?? 'nothing', $version);
    }

    if (($manifest[$name] ?? null) !== $version . '.0') {
        $failures[] = sprintf('%s is %s in the autoloader manifest', $name, $manifest[$name] ?? 'missing');
    }

    if (! class_exists($sources[$name])) {
        $failures[] = sprintf('%s does not define %s', $name, $sources[$name]);
    } elseif (0 !== strpos((string) (new ReflectionClass($sources[$name]))->getFileName(), $bundle)) {
        $failures[] = sprintf('%s is not loaded from the bundle', $sources[$name]);
    }
}

echo sprintf(
    'Loaded: framework %s from %s, update manager %s, PHP %s',
    $manifest['cardanopress/framework'] ?? 'missing',
    (string) (new ReflectionClass(AbstractApplication::class))->getFileName(),
    EUM_Handler::get_latest(),
    PHP_VERSION
) . PHP_EOL;

if (EUM_Handler::get_latest() !== $expected['kermage/external-update-manager']) {
    $failures[] = 'The update manager runs version ' . EUM_Handler::get_latest();
}

/**
 * Returns one of the client's private retry closures.
 */
function clientClosure(string $method): Closure
{
    $reflection = new ReflectionMethod(Client::class, $method);

    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }

    return $reflection->invoke(new Client('tester'));
}

/**
 * Sends one request through a stack built like the client's own (the default middleware, then its retry
 * decider and delay), over a mock that counts requests. The mock records each wait the retry middleware
 * asks for and drops it, so the script does not sleep.
 *
 * @param array<int, mixed> $queue
 * @return array{0: int, 1: array<string, mixed>, 2: int[]}
 */
function requestThroughRetries(array $queue): array
{
    $requests = 0;
    $waits = [];
    $mock = new MockHandler($queue);

    $stack = HandlerStack::create(
        static function (RequestInterface $request, array $options) use ($mock, &$requests, &$waits) {
            $requests++;

            if (isset($options['delay'])) {
                $waits[] = $options['delay'];
                unset($options['delay']);
            }

            return $mock($request, $options);
        }
    );
    $stack->push(Middleware::retry(clientClosure('retryDecider'), clientClosure('retryDelay')));

    $response = (new Client('tester', $stack))->request('GET', 'token/quote/available');

    return [$requests, $response, $waits];
}

$quote = new Response(200, [], '["USD","EUR"]');
$tooMany = new Response(429, [], '{"error":"Too Many Requests"}');
$refused = new ConnectException('Connection refused', new Request('GET', 'token/quote/available'));

// Each queue holds one more failure than the retry budget allows, so an extra retry shows as a fifth request.
$retryCases = [
    '503 then 200' => [[new Response(503), $quote], 2, [1000], 200],
    '429 then 200' => [[$tooMany, $quote], 2, [1000], 200],
    '429 with Retry-After: 2, then 200' => [[new Response(429, ['Retry-After' => '2']), $quote], 2, [2000], 200],
    'ConnectException then 200' => [[$refused, $quote], 2, [1000], 200],
    '429 x4' => [array_fill(0, 5, $tooMany), 4, [1000, 2000, 3000], 429],
    'ConnectException x4' => [array_fill(0, 5, $refused), 4, [1000, 2000, 3000], 500],
    '500 then 200' => [[new Response(500), $quote], 1, [], 500],
];

foreach ($retryCases as $label => [$queue, $expectedRequests, $expectedWaits, $expectedStatus]) {
    [$requests, $response, $waits] = requestThroughRetries($queue);

    echo sprintf(
        '%s: %d requests, waits [%s] ms, %s',
        $label,
        $requests,
        implode(', ', $waits),
        json_encode($response)
    ) . PHP_EOL;

    if ($expectedRequests !== $requests) {
        $failures[] = sprintf('%s sent %d requests, not %d', $label, $requests, $expectedRequests);
    }

    if ($expectedWaits !== $waits) {
        $failures[] = sprintf(
            '%s waited [%s] ms, not [%s]',
            $label,
            implode(', ', $waits),
            implode(', ', $expectedWaits)
        );
    }

    if ($expectedStatus !== $response['status_code']) {
        $failures[] = sprintf('%s returned status %d, not %d', $label, $response['status_code'], $expectedStatus);
    }

    if (200 === $expectedStatus ? ['USD', 'EUR'] !== $response['data'] : empty($response['error'])) {
        $failures[] = sprintf('%s returned %s', $label, json_encode($response));
    }
}

$retryDelay = clientClosure('retryDelay');
$waits = [
    'retry 1' => [$retryDelay(1), 1000],
    'retry 2' => [$retryDelay(2), 2000],
    'retry 3' => [$retryDelay(3), 3000],
    'retry 4' => [$retryDelay(4), 3000],
    'Retry-After: 2' => [$retryDelay(1, new Response(429, ['Retry-After' => '2'])), 2000],
    'Retry-After: 120' => [$retryDelay(1, new Response(429, ['Retry-After' => '120'])), 3000],
];

foreach ($waits as $label => [$wait, $expected]) {
    echo sprintf('Wait before %s: %d ms', $label, $wait) . PHP_EOL;

    if ($expected !== $wait) {
        $failures[] = sprintf('The wait before %s is %d ms, not %d', $label, $wait, $expected);
    }
}

$log = (string) tempnam(sys_get_temp_dir(), 'taptools-log');
ini_set('error_log', $log);

[$requests, $response] = requestThroughRetries([new RuntimeException('unexpected'), $quote]);

ini_restore('error_log');
$logged = (string) file_get_contents($log);
unlink($log);

echo sprintf(
    'RuntimeException: %d requests, %s, logged: %s',
    $requests,
    json_encode($response),
    trim($logged)
) . PHP_EOL;

if (1 !== $requests || ['status_code' => 500, 'data' => []] !== $response) {
    $failures[] = sprintf('An unexpected error sent %d requests and returned %s', $requests, json_encode($response));
}

if (false === strpos($logged, 'RuntimeException: unexpected')) {
    $failures[] = 'An unexpected error was not logged';
}

foreach (get_included_files() as $file) {
    if (0 === strpos($file, $root . '/vendor/')) {
        $failures[] = 'Loaded from the development vendor: ' . $file;
    }
}

echo ([] === $failures ? 'OK' : implode(PHP_EOL, $failures)) . PHP_EOL;

exit([] === $failures ? 0 : 1);
