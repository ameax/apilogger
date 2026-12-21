<?php

declare(strict_types=1);

use Ameax\ApiLogger\Contracts\OutboundLoggerInterface;
use Ameax\ApiLogger\Outbound\GuzzleHandlerStackFactory;
use Ameax\ApiLogger\Outbound\ServiceRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

/*
 * Real response timeouts against a local PHP server that answers too slowly.
 * This checks how the installed Guzzle major classifies the timeout and how
 * often the logging stack retries it.
 */

beforeEach(function () {
    if (! function_exists('curl_init') || ! function_exists('proc_open')) {
        $this->markTestSkipped('Needs ext-curl and proc_open');
    }

    ServiceRegistry::clear();

    config()->set('apilogger', [
        'features' => [
            'outbound' => ['enabled' => true],
            'correlation' => ['enabled' => false],
        ],
    ]);

    $logger = Mockery::mock(OutboundLoggerInterface::class);
    $logger->shouldReceive('shouldLog')->andReturn(false);
    app()->instance(OutboundLoggerInterface::class, $logger);

    $this->router = tempnam(sys_get_temp_dir(), 'apilogger-slow-').'.php';
    file_put_contents($this->router, '<?php usleep(600000); echo "late";');

    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $this->port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);

    $this->server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:'.$this->port, $this->router],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );

    $deadline = microtime(true) + 5;
    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.1);
        if ($probe) {
            fclose($probe);
            break;
        }
        usleep(50000);
    }
});

afterEach(function () {
    if (isset($this->server) && is_resource($this->server)) {
        proc_terminate($this->server);
        proc_close($this->server);
    }
    if (isset($this->router) && is_file($this->router)) {
        @unlink($this->router);
        @unlink(substr($this->router, 0, -4));
    }
    ServiceRegistry::clear();
});

/**
 * @return array{attempts: int, exception: ?Throwable}
 */
function sendThroughSlowServer(int $port, string $method): array
{
    $attempts = 0;
    $curl = new CurlHandler;
    $handler = function (RequestInterface $request, array $options) use (&$attempts, $curl) {
        $attempts++;

        return $curl($request, $options);
    };

    $stack = GuzzleHandlerStackFactory::create(null, HandlerStack::create($handler), [
        'retry' => true,
        'retry_max_attempts' => 2,
        'retry_base_delay_ms' => 0,
    ]);

    $exception = null;
    try {
        (new Client(['handler' => $stack, 'timeout' => 0.2]))
            ->request($method, "http://127.0.0.1:{$port}/slow", $method === 'GET' ? [] : ['body' => '{}']);
    } catch (Throwable $e) {
        $exception = $e;
    }

    return ['attempts' => $attempts, 'exception' => $exception];
}

it('retries a real response timeout for GET', function () {
    $result = sendThroughSlowServer($this->port, 'GET');

    expect($result['exception'])->not->toBeNull()
        ->and($result['attempts'])->toBe(3);
});

it('classifies the timeout and applies the method rule of the installed Guzzle major', function () {
    $result = sendThroughSlowServer($this->port, 'POST');

    if (ClientInterface::MAJOR_VERSION >= 8) {
        // Guzzle 8: NetworkTimeoutException, not retried for POST.
        expect($result['exception'])->toBeInstanceOf('GuzzleHttp\Exception\NetworkTimeoutException')
            ->and($result['attempts'])->toBe(1);
    } else {
        // Guzzle 7: ConnectException (cURL error 28), retried for every method as before.
        expect($result['exception'])->toBeInstanceOf(ConnectException::class)
            ->and($result['attempts'])->toBe(3);
    }
});
