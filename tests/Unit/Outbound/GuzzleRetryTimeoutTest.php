<?php

declare(strict_types=1);

use Ameax\ApiLogger\Contracts\OutboundLoggerInterface;
use Ameax\ApiLogger\Outbound\GuzzleHandlerStackFactory;
use Ameax\ApiLogger\Outbound\ServiceRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/*
 * Retry decisions for transport timeouts.
 *
 * Guzzle 8 throws dedicated timeout exceptions; these are retried for safe
 * methods (GET, HEAD, OPTIONS) only. Guzzle 7 reports every cURL timeout as a
 * plain ConnectException, which keeps being retried for every method as before.
 */

beforeEach(function () {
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
});

afterEach(function () {
    ServiceRegistry::clear();
});

/**
 * Send one request through a retrying stack whose handler always fails with the
 * given exception, and return how many times the handler was called.
 *
 * @param  callable(RequestInterface): Throwable  $makeException
 */
function attemptsForFailure(string $method, callable $makeException, int $maxRetries = 3): int
{
    $attempts = 0;
    $handler = function (RequestInterface $request) use (&$attempts, $makeException) {
        $attempts++;

        return Create::rejectionFor($makeException($request));
    };

    $stack = GuzzleHandlerStackFactory::create(null, HandlerStack::create($handler), [
        'retry' => true,
        'retry_max_attempts' => $maxRetries,
        'retry_base_delay_ms' => 0,
    ]);

    try {
        (new Client(['handler' => $stack]))->request($method, 'https://api.example.com/resource');
    } catch (Throwable) {
        // The final failure is expected; only the number of attempts matters.
    }

    return $attempts;
}

/**
 * @return array<string, callable(RequestInterface): Throwable>
 */
function guzzle8Timeouts(): array
{
    return [
        'connect timeout' => fn (RequestInterface $r) => new ConnectTimeoutException('cURL error 28: Connection timed out', $r),
        'network timeout' => fn (RequestInterface $r) => new NetworkTimeoutException('cURL error 28: Operation timed out', $r),
        'response timeout' => fn (RequestInterface $r) => new ResponseTimeoutException('cURL error 28: Operation timed out', $r, new Response(200)),
    ];
}

describe('on Guzzle 8', function () {
    beforeEach(function () {
        if (ClientInterface::MAJOR_VERSION < 8) {
            $this->markTestSkipped('Requires guzzlehttp/guzzle ^8.0 (installed: '.ClientInterface::MAJOR_VERSION.')');
        }
    });

    it('retries timeouts for safe methods', function (string $method) {
        foreach (guzzle8Timeouts() as $name => $makeException) {
            expect(attemptsForFailure($method, $makeException))
                ->toBe(4, "{$method} {$name} should be retried 3 times");
        }
    })->with(['GET', 'HEAD', 'OPTIONS']);

    it('does not retry timeouts for unsafe methods', function (string $method) {
        foreach (guzzle8Timeouts() as $name => $makeException) {
            expect(attemptsForFailure($method, $makeException))
                ->toBe(1, "{$method} {$name} must not be retried");
        }
    })->with(['POST', 'PATCH', 'PUT', 'DELETE']);

    it('still retries refused connections for every method', function (string $method) {
        expect(attemptsForFailure($method, fn (RequestInterface $r) => new ConnectException('cURL error 7: Connection refused', $r)))
            ->toBe(4);
    })->with(['GET', 'POST']);

    it('respects the retry limit for timeouts', function () {
        $timeout = fn (RequestInterface $r) => new NetworkTimeoutException('timed out', $r);

        expect(attemptsForFailure('GET', $timeout, 1))->toBe(2);
    });
});

describe('on Guzzle 7', function () {
    beforeEach(function () {
        if (ClientInterface::MAJOR_VERSION !== 7) {
            $this->markTestSkipped('Requires guzzlehttp/guzzle ^7.0 (installed: '.ClientInterface::MAJOR_VERSION.')');
        }
    });

    // Guzzle 7 maps cURL error 28 (connect and response timeouts) to ConnectException.
    // The decider cannot tell a timeout from a refused connection there, so the
    // existing behaviour is kept: retried for every method, POST included.
    it('keeps retrying cURL timeouts for every method', function (string $method) {
        $timeout = fn (RequestInterface $r) => new ConnectException(
            'cURL error 28: Operation timed out after 100 milliseconds',
            $r,
            null,
            ['errno' => 28]
        );

        expect(attemptsForFailure($method, $timeout))->toBe(4);
    })->with(['GET', 'HEAD', 'OPTIONS', 'POST', 'PATCH', 'PUT', 'DELETE']);
});

it('retries configured status codes for every method on both majors', function (string $method) {
    $attempts = 0;
    $handler = function () use (&$attempts) {
        $attempts++;

        return Create::promiseFor(new Response(503));
    };

    $stack = GuzzleHandlerStackFactory::create(null, HandlerStack::create($handler), [
        'retry' => true,
        'retry_max_attempts' => 2,
        'retry_base_delay_ms' => 0,
    ]);

    $response = (new Client(['handler' => $stack, 'http_errors' => false]))
        ->request($method, 'https://api.example.com/resource');

    expect($response->getStatusCode())->toBe(503)
        ->and($attempts)->toBe(3);
})->with(['GET', 'POST']);

it('does not retry other request failures', function (string $method) {
    expect(attemptsForFailure($method, fn (RequestInterface $r) => new RequestException('boom', $r)))
        ->toBe(1);
})->with(['GET', 'POST']);
