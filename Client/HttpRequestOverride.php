<?php

/*
 * Copyright Amazon.com, Inc. or its affiliates. All Rights Reserved.
 * SPDX-License-Identifier: Apache-2.0
 */

declare(strict_types=1);

namespace Smithy\Http\Client;

use Smithy\Core\Transport\{
    TransportInterface,
    TransportOptionsInterface,
    TransportRequestInterface,
    TransportRequestOverrideInterface
};
use Smithy\Http\Client\Cancellation\CancellationInterface;
use Smithy\Http\Message\{
    HttpMessageExchange,
    HttpMessageValidator,
    HttpTransportRequest,
    Request
};

/**
 * Apply HTTP headers and request options to one client request.
 *
 * Every argument is optional. A null option keeps the client's value, so
 * only the options you set change for the call. `trailers` and
 * `cancellation` apply to one call only and cannot be cleared. Use
 * `clearProxy: true` to send the call directly when the client has a proxy.
 *
 * ```php
 * new HttpRequestOverride(headers: ['x-trace' => 'abc'], timeout: 10.0);
 * ```
 */
final readonly class HttpRequestOverride implements
    TransportRequestOverrideInterface
{
    public const KEY = '@http';

    /** @var array<string, string|list<string>> */
    public array $headers;

    /** @var array<string, array{0: string, 1: list<string>}> */
    private array $normalizedHeaders;

    /** @var array<string, mixed> */
    private array $optionOverrides;

    /**
     * @param array<string, string|list<string>> $headers Request headers.
     * @param float|null $timeout Request timeout in seconds.
     * @param string|null $proxy Proxy URL for this call.
     * @param bool|null $decodeContent Decode content-encoded responses.
     * @param RequestTrailers|null $trailers Request trailer fields.
     * @param CancellationInterface|null $cancellation Cancellation signal.
     * @param int|null $responseBufferSize Buffered response bytes before
     *        backpressure.
     * @param int|null $maxBufferedResponseBytes Largest response body
     *        buffered in memory.
     * @param float|null $readTimeout Response read inactivity timeout.
     * @param int|null $maxResponseBodyBytes Maximum decoded response bytes.
     * @param int|null $uploadBufferSize Upload buffer size in bytes.
     * @param int|null $bufferedDownloadBufferSize Buffered download size.
     * @param bool $clearProxy Send this call without the client's proxy.
     *
     * @throws \InvalidArgumentException If a header or option is invalid.
     */
    public function __construct(
        array $headers = [],
        ?float $timeout = null,
        ?string $proxy = null,
        ?bool $decodeContent = null,
        ?RequestTrailers $trailers = null,
        ?CancellationInterface $cancellation = null,
        ?int $responseBufferSize = null,
        ?int $maxBufferedResponseBytes = null,
        ?float $readTimeout = null,
        ?int $maxResponseBodyBytes = null,
        ?int $uploadBufferSize = null,
        ?int $bufferedDownloadBufferSize = null,
        bool $clearProxy = false
    ) {
        if ($proxy !== null && $clearProxy) {
            throw new \InvalidArgumentException(
                'proxy and clearProxy cannot both be provided.'
            );
        }

        $overrides = [];
        $typed = [
            'timeout' => $timeout,
            'proxy' => $proxy,
            'decode_content' => $decodeContent,
            'trailers' => $trailers,
            'cancellation' => $cancellation,
            'response_buffer_size' => $responseBufferSize,
            'max_buffered_response_bytes' => $maxBufferedResponseBytes,
            'read_timeout' => $readTimeout,
            'max_response_body_bytes' => $maxResponseBodyBytes,
            'upload_buffer_size' => $uploadBufferSize,
            'buffered_download_buffer_size' => $bufferedDownloadBufferSize
        ];
        foreach ($typed as $name => $value) {
            if ($value !== null) {
                $overrides[$name] = $value;
            }
        }
        if ($clearProxy) {
            $overrides['proxy'] = null;
        }

        $this->headers = self::validateHeaders($headers);
        $normalized = [];
        foreach ($this->headers as $name => $values) {
            HttpMessageValidator::validateHeaderName($name);
            $normalized[\strtolower($name)] = [
                $name,
                HttpMessageValidator::normalizeHeaderValues($values)
            ];
        }

        $this->normalizedHeaders = $normalized;
        $this->optionOverrides = $overrides;
    }

    /**
     * Create an HTTP override from its public request-override value.
     *
     * An array merges field by field onto the client's options. A null
     * `proxy` sends the call directly. A null `trailers` or `cancellation`
     * keeps the client's value, since both apply to one call only. An
     * HttpRequestOptions instance sets every option it holds, except null
     * `trailers` and `cancellation`.
     */
    public static function fromValue(mixed $value): self
    {
        if ($value instanceof HttpRequestOptions) {
            return new self(
                timeout: $value->timeout,
                proxy: $value->proxy,
                decodeContent: $value->decodeContent,
                trailers: $value->trailers,
                cancellation: $value->cancellation,
                responseBufferSize: $value->responseBufferSize,
                maxBufferedResponseBytes: $value->maxBufferedResponseBytes,
                readTimeout: $value->readTimeout,
                maxResponseBodyBytes: $value->maxResponseBodyBytes,
                uploadBufferSize: $value->uploadBufferSize,
                bufferedDownloadBufferSize: $value->bufferedDownloadBufferSize,
                clearProxy: $value->proxy === null
            );
        }

        if (!\is_array($value)) {
            throw new \InvalidArgumentException(
                self::KEY
                    . ' must be an array or '
                    . HttpRequestOptions::class
                    . '.'
            );
        }

        $options = $value;
        $headers = self::extractHeaders($options);
        self::validateOptionOverrides($options);
        $proxy = self::stringOption($options, 'proxy');

        return new self(
            headers: $headers,
            timeout: self::floatOption($options, 'timeout'),
            proxy: $proxy,
            decodeContent: self::boolOption($options, 'decode_content'),
            trailers: self::objectOption(
                $options,
                'trailers',
                RequestTrailers::class
            ),
            cancellation: self::objectOption(
                $options,
                'cancellation',
                CancellationInterface::class
            ),
            responseBufferSize: self::intOption(
                $options,
                'response_buffer_size'
            ),
            maxBufferedResponseBytes: self::intOption(
                $options,
                'max_buffered_response_bytes'
            ),
            readTimeout: self::floatOption($options, 'read_timeout'),
            maxResponseBodyBytes: self::intOption(
                $options,
                'max_response_body_bytes'
            ),
            uploadBufferSize: self::intOption(
                $options,
                'upload_buffer_size'
            ),
            bufferedDownloadBufferSize: self::intOption(
                $options,
                'buffered_download_buffer_size'
            ),
            clearProxy: $proxy === null && \array_key_exists('proxy', $options)
        );
    }

    /** @inheritDoc */
    public function resolveOptions(
        TransportInterface $transport
    ): ?TransportOptionsInterface
    {
        if ($this->optionOverrides === [] && $this->headers === []) {
            return null;
        }
        if (!HttpMessageExchange::instance()->isCompatibleWith(
            $transport->getMessageExchange()
        )) {
            throw new \InvalidArgumentException(
                'HTTP request overrides require an HTTP transport.'
            );
        }

        if ($this->optionOverrides === []) {
            return null;
        }

        $defaults = $transport->getDefaultOptions();
        if (!$defaults instanceof HttpRequestOptions) {
            throw new \InvalidArgumentException(
                'HTTP request option overrides require a transport that '
                    . 'supports ' . HttpRequestOptions::class . '.'
            );
        }

        return $this->resolveHttpOptions($defaults);
    }

    /** @inheritDoc */
    public function applyToRequest(
        TransportRequestInterface $request
    ): TransportRequestInterface
    {
        if ($this->headers === []) {
            return $request;
        }

        $transportRequest = HttpTransportRequest::expect($request);
        $httpRequest = $transportRequest->request;
        if ($httpRequest instanceof Request) {
            return $transportRequest->withRequest(
                $httpRequest->withNormalizedHeaders($this->normalizedHeaders)
            );
        }

        foreach ($this->normalizedHeaders as [$name, $values]) {
            $httpRequest = $httpRequest->withHeader($name, $values);
        }

        return $transportRequest->withRequest($httpRequest);
    }

    /**
     * Apply partial HTTP overrides to client defaults.
     *
     * @throws \InvalidArgumentException If an HTTP option is invalid.
     */
    public function resolveHttpOptions(
        HttpRequestOptions $defaults
    ): ?HttpRequestOptions
    {
        if ($this->optionOverrides === []) {
            return null;
        }

        $options = $this->optionOverrides;

        return new HttpRequestOptions(
            timeout: self::floatOption($options, 'timeout')
                ?? $defaults->timeout,
            proxy: \array_key_exists('proxy', $options)
                ? self::stringOption($options, 'proxy')
                : $defaults->proxy,
            decodeContent: self::boolOption($options, 'decode_content')
                ?? $defaults->decodeContent,
            trailers: self::objectOption(
                $options,
                'trailers',
                RequestTrailers::class
            ) ?? $defaults->trailers,
            cancellation: self::objectOption(
                $options,
                'cancellation',
                CancellationInterface::class
            ) ?? $defaults->cancellation,
            responseBufferSize: self::intOption(
                $options,
                'response_buffer_size'
            ) ?? $defaults->responseBufferSize,
            maxBufferedResponseBytes: self::intOption(
                $options,
                'max_buffered_response_bytes'
            ) ?? $defaults->maxBufferedResponseBytes,
            readTimeout: self::floatOption($options, 'read_timeout')
                ?? $defaults->readTimeout,
            maxResponseBodyBytes: self::intOption(
                $options,
                'max_response_body_bytes'
            ) ?? $defaults->maxResponseBodyBytes,
            uploadBufferSize: self::intOption(
                $options,
                'upload_buffer_size'
            ) ?? $defaults->uploadBufferSize,
            bufferedDownloadBufferSize: self::intOption(
                $options,
                'buffered_download_buffer_size'
            ) ?? $defaults->bufferedDownloadBufferSize
        );
    }

    /**
     * Extract request headers from HTTP overrides.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, string|list<string>>
     */
    private static function extractHeaders(array &$options): array
    {
        $headers = $options['headers'] ?? [];
        unset($options['headers']);

        return self::validateHeaders($headers);
    }

    /**
     * Validate request headers.
     *
     * @return array<string, string|list<string>>
     */
    private static function validateHeaders(mixed $headers): array
    {
        if (!\is_array($headers)) {
            throw new \InvalidArgumentException(
                self::KEY . '.headers must be an associative array.'
            );
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name) || $name === '') {
                throw new \InvalidArgumentException(
                    self::KEY
                        . '.headers names must be non-empty strings.'
                );
            }

            $values = \is_array($value) ? $value : [$value];
            if (!\array_is_list($values)) {
                throw new \InvalidArgumentException(
                    self::KEY
                        . ".headers['{$name}'] must be a list of strings."
                );
            }

            if ($values === []) {
                throw new \InvalidArgumentException(
                    self::KEY
                        . ".headers['{$name}'] must not be empty."
                );
            }

            foreach ($values as $headerValue) {
                if (!\is_string($headerValue)) {
                    throw new \InvalidArgumentException(
                        self::KEY
                            . ".headers['{$name}'] values must be strings."
                    );
                }
            }
        }

        return $headers;
    }

    /**
     * Validate partial HTTP option names.
     *
     * @param array<string, mixed> $options
     */
    private static function validateOptionOverrides(array $options): void
    {
        $known = [
            'timeout' => true,
            'proxy' => true,
            'decode_content' => true,
            'trailers' => true,
            'cancellation' => true,
            'response_buffer_size' => true,
            'max_buffered_response_bytes' => true,
            'read_timeout' => true,
            'max_response_body_bytes' => true,
            'upload_buffer_size' => true,
            'buffered_download_buffer_size' => true
        ];

        foreach ($options as $name => $_) {
            if (!\is_string($name) || !isset($known[$name])) {
                throw new \InvalidArgumentException(
                    'Unknown ' . self::KEY . " option '{$name}'."
                );
            }
        }
    }

    /** @param array<string, mixed> $options */
    private static function floatOption(array $options, string $name): ?float
    {
        if (!isset($options[$name])) {
            return null;
        }

        $value = $options[$name];
        if (!\is_int($value) && !\is_float($value)) {
            throw new \InvalidArgumentException(
                self::KEY . ".{$name} must be numeric."
            );
        }

        return (float) $value;
    }

    /** @param array<string, mixed> $options */
    private static function intOption(array $options, string $name): ?int
    {
        if (!isset($options[$name])) {
            return null;
        }

        if (!\is_int($options[$name])) {
            throw new \InvalidArgumentException(
                self::KEY . ".{$name} must be an integer."
            );
        }

        return $options[$name];
    }

    /** @param array<string, mixed> $options */
    private static function boolOption(array $options, string $name): ?bool
    {
        if (!isset($options[$name])) {
            return null;
        }

        if (!\is_bool($options[$name])) {
            throw new \InvalidArgumentException(
                self::KEY . ".{$name} must be a boolean."
            );
        }

        return $options[$name];
    }

    /** @param array<string, mixed> $options */
    private static function stringOption(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !\is_string($value)) {
            throw new \InvalidArgumentException(
                self::KEY . ".{$name} must be a string or null."
            );
        }

        return $value;
    }

    /**
     * Read an object-valued HTTP option.
     *
     * @template T of object
     *
     * @param array<string, mixed> $options
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private static function objectOption(
        array $options,
        string $name,
        string $class
    ): ?object
    {
        $value = $options[$name] ?? null;
        if ($value !== null && !$value instanceof $class) {
            throw new \InvalidArgumentException(
                self::KEY . ".{$name} must be an instance of {$class}."
            );
        }

        return $value;
    }
}
