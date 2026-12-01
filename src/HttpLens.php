<?php

namespace Afsunday\HttpLens;

use Afsunday\HttpLens\Models\HttpLog;
use Afsunday\HttpLens\Support\Domain;
use Afsunday\HttpLens\Support\Masker;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

class HttpLens
{
    protected const BINARY_TYPES = [
        'multipart/',
        'image/',
        'audio/',
        'video/',
        'font/',
        'application/octet-stream',
        'application/pdf',
        'application/zip',
        'application/gzip',
    ];

    /**
     * True while a log is being saved, so requests made by that work are not logged.
     */
    protected static bool $logging = false;

    /**
     * Log every request made with Laravel's HTTP client.
     */
    public static function boot(): void
    {
        Http::globalMiddleware(self::middleware());
    }

    /**
     * Get the Guzzle middleware that logs each request and passes its result on unchanged.
     */
    public static function middleware(): callable
    {
        return static function (callable $handler): callable {
            return static function (RequestInterface $request, array $options) use ($handler) {
                $httpLog = self::handleRequest($request);

                if (! $httpLog) {
                    return $handler($request, $options);
                }

                $startedAt = microtime(true);

                try {
                    $promise = $handler($request, $options);
                } catch (Throwable $e) {
                    self::handleFailure($request, $e, $httpLog, $startedAt);

                    throw $e;
                }

                return $promise->then(
                    static function (ResponseInterface $response) use ($request, $options, $httpLog, $startedAt) {
                        self::handleResponse($request, $response, ! empty($options['stream']), $httpLog, $startedAt);

                        return $response;
                    },
                    static function (mixed $reason) use ($request, $httpLog, $startedAt) {
                        self::handleFailure($request, $reason, $httpLog, $startedAt);

                        return Create::rejectionFor($reason);
                    }
                );
            };
        };
    }

    /**
     * Get a Guzzle handler stack that logs requests.
     */
    public static function handlerStack(): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(self::middleware(), 'laravel-http-lens');

        return $stack;
    }

    /**
     * Read a body as an array or text. Binary and multipart content is not saved.
     */
    public static function parseContent(string $context, mixed $content, ?string $contentType = null): mixed
    {
        $content = (string) $content;
        $contentType = strtolower((string) $contentType);

        if ($content === '') {
            return null;
        }

        if (self::isExcluded($context, $contentType)) {
            return ['content excluded by configuration'];
        }

        $json = json_decode($content, true, 512, JSON_BIGINT_AS_STRING);

        if (is_array($json)) {
            return $json;
        }

        if (str_contains($content, "\0") || Str::contains($contentType, self::BINARY_TYPES)) {
            return 'Not saved: binary or multipart content (' . strlen($content) . ' bytes).';
        }

        // XML and broken JSON are sometimes sent as form data. Splitting those could expose hidden values.
        if (str_contains($contentType, 'application/x-www-form-urlencoded') && ! preg_match('~[<>{}"\s]~', trim($content))) {
            parse_str(trim($content), $data);

            return $data;
        }

        return mb_scrub($content, 'UTF-8');
    }

    /**
     * Hide the sensitive values that apply to every domain and to the given one.
     */
    public static function obfuscate(mixed $data, ?UriInterface $uri = null): mixed
    {
        if ($data instanceof UriInterface) {
            parse_str($data->getQuery(), $query);

            if ($data->getUserInfo() !== '') {
                $data = $data->withUserInfo((string) config('httplens.obfuscation_mask'));
            }

            return $data->withQuery(http_build_query(self::obfuscate($query, $uri ?? $data)));
        }

        return (new Masker(self::obfuscationKeys($uri), (string) config('httplens.obfuscation_mask')))->mask($data);
    }

    /**
     * Check that the request's domain is logged and its URL is not excluded.
     */
    protected static function shouldLog(RequestInterface $request): bool
    {
        $uri = $request->getUri();

        return Domain::matchesAny((array) config('httplens.domains', ['*']), $uri->getHost())
            && ! Str::contains((string) $uri, config('httplens.exclude_urls', []));
    }

    /**
     * Save the request before it is sent.
     */
    protected static function handleRequest(RequestInterface $request): ?HttpLog
    {
        return self::quietly(function () use ($request) {
            if (! config('httplens.enabled') || ! self::shouldLog($request)) {
                return null;
            }

            return HttpLog::create([
                'url' => self::url($request->getUri()),
                'method' => $request->getMethod(),
                'request_headers' => self::obfuscate($request->getHeaders(), $request->getUri()),
                'request_body' => self::body('request', $request),
            ]);
        });
    }

    /**
     * Save the response. If it cannot be saved in full, still save its status and duration.
     */
    protected static function handleResponse(RequestInterface $request, ResponseInterface $response, bool $streamed, HttpLog $httpLog, float $startedAt): void
    {
        $result = [
            'status' => $response->getStatusCode(),
            'duration_ms' => self::calculateDurationMs($startedAt),
        ];

        $saved = self::quietly(fn () => $httpLog->update($result + [
            'response_headers' => self::obfuscate($response->getHeaders(), $request->getUri()),
            'response_body' => self::body('response', $request, $response, $streamed),
        ]));

        if (! $saved) {
            self::quietly(fn () => $httpLog->update($result + [
                'response_headers' => null,
                'response_body' => 'Not saved: the response could not be stored.',
            ]));
        }
    }

    /**
     * Save a connection failure or timeout with status 0.
     */
    protected static function handleFailure(RequestInterface $request, mixed $reason, HttpLog $httpLog, float $startedAt): void
    {
        $durationMs = self::calculateDurationMs($startedAt);

        self::quietly(function () use ($request, $reason, $httpLog, $durationMs) {
            $message = match (true) {
                $reason instanceof Throwable => $reason->getMessage(),
                is_scalar($reason) => (string) $reason,
                default => get_debug_type($reason),
            };

            // Guzzle adds the full URL to its messages.
            $message = str_replace((string) $request->getUri(), $httpLog->url, $message);

            return $httpLog->update([
                'status' => 0,
                'duration_ms' => $durationMs,
                'response_body' => self::obfuscate($message, $request->getUri()),
            ]);
        });
    }

    /**
     * Get what to save from a request or response body, with sensitive values hidden.
     */
    protected static function body(string $context, RequestInterface $request, ?ResponseInterface $response = null, bool $streamed = false): mixed
    {
        try {
            $message = $response ?? $request;

            if (self::isExcluded($context, $message->getHeaderLine('Content-Type'))) {
                return ['content excluded by configuration'];
            }

            $content = $streamed ? null : self::readStreamContent($message->getBody());

            return match ($content) {
                null => 'Not saved: the body is streamed or too large.',
                '' => null,
                default => self::obfuscate(self::extract($content, $request, $response), $request->getUri()),
            };
        } catch (Throwable $e) {
            // The original message can contain the body, so only the error's type and location are reported.
            self::report(new RuntimeException(
                "Laravel HTTP Lens could not read a {$context} body: " . $e::class . " at {$e->getFile()}:{$e->getLine()}"
            ));

            return 'Not saved: the body could not be read.';
        }
    }

    /**
     * Read a body with the domain's extractor, or the default reader if it has none.
     */
    protected static function extract(string $content, RequestInterface $request, ?ResponseInterface $response): mixed
    {
        $class = Domain::first(config('httplens.extractors', []), $request->getUri()->getHost());

        if (! $class) {
            return self::parseContent(
                $response ? 'response' : 'request',
                $content,
                ($response ?? $request)->getHeaderLine('Content-Type')
            );
        }

        $data = $response
            ? app($class)->response($content, $response->withBody(Utils::streamFor($content)), $request->withBody(Utils::streamFor('')))
            : app($class)->request($content, $request->withBody(Utils::streamFor($content)));

        // Turn any objects into arrays, so their values can be hidden too.
        return json_decode(json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true);
    }

    /**
     * Read a body and put its position back. Returns null if that is not possible or it is too large.
     */
    protected static function readStreamContent(StreamInterface $stream): ?string
    {
        $maxSize = (int) config('httplens.max_body_size', 1048576);

        if ($stream->getSize() === 0) {
            return '';
        }

        if (! $stream->isSeekable() || ! $stream->isReadable() || $stream->getSize() > $maxSize) {
            return null;
        }

        $position = $stream->tell();

        try {
            $stream->rewind();
            $content = Utils::copyToString($stream, $maxSize + 1);
        } finally {
            $stream->seek($position);
        }

        return strlen($content) > $maxSize ? null : $content;
    }

    /**
     * Get the URL to save, with sensitive values hidden, short enough for its column.
     */
    protected static function url(UriInterface $uri): string
    {
        return Str::limit(self::obfuscate(urldecode((string) self::obfuscate($uri)), $uri), 2000);
    }

    /**
     * Check whether a content type is left out of the logs.
     */
    protected static function isExcluded(string $context, string $contentType): bool
    {
        return Str::contains($contentType, config('httplens.' . $context . '_body_exclude_content_types', []), true);
    }

    /**
     * Get the fields to hide for a domain.
     *
     * @return array<int, string>
     */
    protected static function obfuscationKeys(?UriInterface $uri): array
    {
        $keys = [];

        foreach (config('httplens.obfuscates', []) as $domain => $fields) {
            if (is_int($domain) || $domain === '*' || ($uri && Domain::matches($domain, $uri->getHost()))) {
                $keys = array_merge($keys, (array) $fields);
            }
        }

        return $keys;
    }

    /**
     * Get how long a request took, in milliseconds.
     */
    protected static function calculateDurationMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * Do logging work without letting it break the app's request.
     */
    protected static function quietly(callable $callback): mixed
    {
        if (self::$logging) {
            return null;
        }

        self::$logging = true;

        try {
            return $callback();
        } catch (Throwable $e) {
            self::report($e);

            return null;
        } finally {
            self::$logging = false;
        }
    }

    /**
     * Report a logging error, ignoring any error in the reporting itself.
     */
    protected static function report(Throwable $e): void
    {
        try {
            report($e);
        } catch (Throwable) {
            // Logging must never break the app's request.
        }
    }
}
