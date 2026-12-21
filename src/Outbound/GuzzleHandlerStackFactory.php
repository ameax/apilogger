<?php

declare(strict_types=1);

namespace Ameax\ApiLogger\Outbound;

use Ameax\ApiLogger\Contracts\OutboundLoggerInterface;
use Ameax\ApiLogger\Support\CorrelationIdManager;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\App;
use Psr\Http\Message\RequestInterface;

class GuzzleHandlerStackFactory
{
    /**
     * Create a new Guzzle handler stack with API logging middleware.
     */
    public static function create(
        ?string $serviceClass = null,
        ?HandlerStack $stack = null,
        array $config = []
    ): HandlerStack {
        $stack = $stack ?? HandlerStack::create();

        // Check if outbound logging is enabled
        $appConfig = config('apilogger', []);
        if (! ($appConfig['features']['outbound']['enabled'] ?? false)) {
            return $stack;
        }

        // Check if service is registered and should be logged
        if ($serviceClass && ! ServiceRegistry::shouldLog($serviceClass)) {
            return $stack;
        }

        // Get the outbound logger
        $logger = App::make(OutboundLoggerInterface::class);

        // Create correlation ID manager if enabled
        $correlationIdManager = null;
        if ($appConfig['features']['correlation']['enabled'] ?? true) {
            $correlationIdManager = new CorrelationIdManager($appConfig);
        }

        // Create service detector
        $serviceDetector = $serviceClass ? null : new ServiceDetector;

        // Create and add the middleware
        $middleware = new GuzzleLoggerMiddleware(
            $logger,
            $correlationIdManager,
            $serviceDetector
        );

        // Add middleware to stack
        $stack->push(Middleware::tap(null, null), 'api_logger_prepare');
        $stack->push($middleware, 'api_logger');

        // Add retry middleware if configured
        if ($config['retry'] ?? false) {
            $stack->push(Middleware::retry(
                self::createRetryDecider($config),
                self::createRetryDelay($config)
            ), 'api_logger_retry');
        }

        return $stack;
    }

    /**
     * Create a handler stack for a specific service.
     */
    public static function createForService(
        string $serviceClass,
        ?HandlerStack $stack = null
    ): HandlerStack {
        // Get service-specific configuration
        $serviceConfig = ServiceRegistry::getConfig($serviceClass) ?? [];

        return self::create($serviceClass, $stack, $serviceConfig);
    }

    /**
     * Add logging middleware to an existing handler stack.
     */
    public static function addToStack(
        HandlerStack $stack,
        ?string $serviceClass = null
    ): HandlerStack {
        return self::create($serviceClass, $stack);
    }

    /**
     * HTTP methods that may be retried after a transport timeout.
     *
     * Only safe methods (RFC 9110 section 9.2.1): a timed-out request may already
     * have reached the server, so repeating a POST or PATCH could apply it twice.
     */
    public const TIMEOUT_RETRY_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Timeout exceptions introduced in Guzzle 8. They do not exist in Guzzle 7,
     * so they are referenced by name to keep this class loadable on both majors.
     */
    private const GUZZLE_TIMEOUT_EXCEPTIONS = [
        'GuzzleHttp\Exception\ConnectTimeoutException',
        'GuzzleHttp\Exception\NetworkTimeoutException',
        'GuzzleHttp\Exception\ResponseTimeoutException',
    ];

    /**
     * Create retry decider function.
     */
    private static function createRetryDecider(array $config): callable
    {
        $maxRetries = $config['retry_max_attempts'] ?? 3;
        $retryOnStatuses = $config['retry_on_statuses'] ?? [500, 502, 503, 504];

        return function (
            int $retries,
            $request,
            $response,
            $exception
        ) use ($maxRetries, $retryOnStatuses) {
            // Don't retry if we've exceeded max attempts
            if ($retries >= $maxRetries) {
                return false;
            }

            // Guzzle 8: retry connect and response timeouts for safe methods only
            if (self::isGuzzleTimeout($exception)) {
                return $request instanceof RequestInterface
                    && in_array(strtoupper($request->getMethod()), self::TIMEOUT_RETRY_METHODS, true);
            }

            // Retry on connection exceptions. On Guzzle 7 this also covers every
            // cURL timeout (connect and response), for any HTTP method.
            if ($exception instanceof ConnectException) {
                return true;
            }

            // Retry on specific status codes
            if ($response && in_array($response->getStatusCode(), $retryOnStatuses)) {
                return true;
            }

            return false;
        };
    }

    /**
     * Whether the exception is one of Guzzle 8's transport timeout exceptions.
     */
    private static function isGuzzleTimeout(mixed $exception): bool
    {
        if (! $exception instanceof \Throwable) {
            return false;
        }

        foreach (self::GUZZLE_TIMEOUT_EXCEPTIONS as $class) {
            if (is_a($exception, $class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create retry delay function.
     */
    private static function createRetryDelay(array $config): callable
    {
        $baseDelay = $config['retry_base_delay_ms'] ?? 1000;
        $multiplier = $config['retry_multiplier'] ?? 2;

        return function (int $numberOfRetries) use ($baseDelay, $multiplier) {
            return $baseDelay * pow($multiplier, $numberOfRetries - 1);
        };
    }

    /**
     * Create a basic handler stack without any middleware.
     */
    public static function createBasic(): HandlerStack
    {
        return HandlerStack::create();
    }

    /**
     * Check if logging is enabled for a given service.
     */
    public static function isLoggingEnabled(?string $serviceClass = null): bool
    {
        $config = config('apilogger', []);

        if (! ($config['features']['outbound']['enabled'] ?? false)) {
            return false;
        }

        if ($serviceClass) {
            return ServiceRegistry::shouldLog($serviceClass);
        }

        return true;
    }
}
