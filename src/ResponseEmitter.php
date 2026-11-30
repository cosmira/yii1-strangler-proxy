<?php

declare(strict_types=1);

namespace Cosmira\Strangler;

use Closure;
use Cosmira\Strangler\Internal\Http\HttpHeaders;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Yii's HTTP output boundary; injectable writers make header effects observable.
 */
final readonly class ResponseEmitter
{
    /**
     * Stable state value used in the legacy JSON error contract.
     */
    private const ERROR_STATE = 'error';

    /**
     * Write one response header through the configured output boundary.
     *
     * @var Closure(string, bool): void
     */
    private Closure $writeHeader;

    /**
     * Write the HTTP status through the configured output boundary.
     *
     * @var Closure(int): mixed
     */
    private Closure $writeStatus;

    /**
     * Use PHP's native writers by default, or supply an alternate HTTP boundary.
     *
     * @param (callable(string, bool): void)|null $writeHeader
     * @param (callable(int): mixed)|null         $writeStatus
     */
    public function __construct(?callable $writeHeader = null, ?callable $writeStatus = null)
    {
        $this->writeHeader = Closure::fromCallable($writeHeader ?? 'header');
        $this->writeStatus = Closure::fromCallable($writeStatus ?? 'http_response_code');
    }

    /**
     * Forward end-to-end response headers, then complete the Yii request.
     *
     * @param array<string, array<string>> $headers
     */
    public function send(int $status, string $body, array $headers, int $timeMs): void
    {
        $this->headers($status, $headers, $timeMs, strlen($body));
        echo $body;
        StranglerProxy::application()->end();
    }

    /**
     * Consume a body from its current position with bounded memory, leaving its stream open.
     *
     * @param array<string, array<string>> $headers
     */
    public function sendStream(
        int $status, StreamInterface $body, array $headers, int $timeMs,
    ): void {
        $length = isset(array_change_key_case($headers)['content-length'])
            ? self::remainingLength($body)
            : null;
        $this->headers($status, $headers, $timeMs, $length);
        while (true) {
            $chunk = $body->read(65536);
            if ($chunk === '') {
                break;
            }
            echo $chunk;
        }
        if (! $body->eof()) {
            throw new RuntimeException('The upstream response stream stopped before EOF.');
        }
        StranglerProxy::application()->end();
    }

    /**
     * A readable stream may not be able to report the current position.
     */
    private static function remainingLength(StreamInterface $body): ?int
    {
        $size = $body->isSeekable() ? $body->getSize() : null;
        if ($size === null) {
            return null;
        }

        try {
            return max(0, $size - $body->tell());
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Apply the same end-to-end header and diagnostic policy to both output paths.
     *
     * @param array<string, array<string>> $headers
     */
    private function headers(int $status, array $headers, int $timeMs, ?int $bodyLength): void
    {
        $responseLength = $status < 200 || in_array($status, [204, 304], true) ? null : $bodyLength;
        $written = [];
        foreach (HttpHeaders::response($headers, $responseLength) as $name => $values) {
            $normalized = strtolower($name);
            foreach ($values as $value) {
                $replace = ! ($written[$normalized] ?? false);
                ($this->writeHeader)(sprintf('%s: %s', $name, $value), $replace);
                $written[$normalized] = true;
            }
        }

        ($this->writeHeader)('X-Strangler: 1', true);
        if (YII_DEBUG) {
            ($this->writeHeader)('X-Strangler-Time: '.$timeMs, true);
        }

        ($this->writeStatus)($status);
    }

    /**
     * Emit the package's stable JSON error contract.
     */
    public function error(
        int $status,
        string $code,
        ?InlineMapping $inline = null,
    ): void {
        if ($inline !== null) {
            $response = $inline->response(new Response(
                $status, ['Content-Type' => ['application/json; charset=utf-8']],
                json_encode(['state' => self::ERROR_STATE, 'error' => $code], JSON_THROW_ON_ERROR),
            ));
            $this->send(
                $response->getStatusCode(),
                (string) $response->getBody(),
                $response->getHeaders(),
                0,
            );

            return;
        }

        ($this->writeStatus)($status);
        ($this->writeHeader)('Content-Type: application/json; charset=utf-8', true);
        ($this->writeHeader)('X-Strangler: 1', true);
        echo json_encode(['state' => self::ERROR_STATE, 'error' => $code], JSON_UNESCAPED_UNICODE);
        StranglerProxy::application()->end();
    }
}
