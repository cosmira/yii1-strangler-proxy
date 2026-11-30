<?php

declare(strict_types=1);

namespace Cosmira\Strangler;

use CController;
use Closure;

/**
 * Configure mappings and fallback for one Yii action.
 *
 * @phpstan-import-type QueryMapper from InlineMapping
 * @phpstan-import-type ResponseMapper from InlineMapping
 * @phpstan-import-type PayloadReader from Strangler
 *
 * @phpstan-type Fallback Closure(array<array-key, mixed>, CController): bool
 */
final class RouteOptions
{
    /**
     * Keep the action on Yii when the original query matches this condition.
     *
     * @var Fallback|null
     */
    private ?Closure $fallback = null;

    /**
     * Read the original form for this route before its payload guards.
     *
     * @var (Closure(CController, string): array<array-key, mixed>)|null
     */
    private ?Closure $reader = null;

    /**
     * Register overrides on the builder for the selected action only.
     *
     * @internal
     */
    public function __construct(
        /**
         * Own the route and its shared mappings.
         */
        private readonly Strangler $proxy,
        /**
         * Scope overrides to this native action name.
         */
        private readonly string $action,
    ) {}

    /**
     * Translate native query parameters before sending the request upstream.
     *
     * @param QueryMapper $mapper
     */
    public function query(array|callable $mapper): self
    {
        $this->proxy->mapQuery($mapper, [$this->action]);

        return $this;
    }

    /**
     * Adapt the upstream JSON success response to the native format.
     *
     * @param ResponseMapper $mapper
     */
    public function response(callable $mapper): self
    {
        $this->proxy->mapJsonResponse($mapper, [$this->action]);

        return $this;
    }

    /**
     * Adapt upstream JSON errors to the native format.
     *
     * @param ResponseMapper $mapper
     */
    public function errors(callable $mapper): self
    {
        $this->proxy->mapJsonErrors($mapper, [$this->action]);

        return $this;
    }

    /**
     * Translate native multipart field names to their upstream equivalents.
     *
     * @param array<string, string> $names
     */
    public function files(array $names): self
    {
        $this->proxy->mapFiles($names, [$this->action]);

        return $this;
    }

    /**
     * Use a custom reader for this route's original Yii payload.
     *
     * @param PayloadReader $reader
     */
    public function reader(callable $reader): self
    {
        $this->reader = $reader(...);

        return $this;
    }

    /**
     * Continue through Yii when this predicate matches the original query.
     *
     * @param callable(array<array-key, mixed>, CController): bool $condition
     */
    public function fallbackWhen(callable $condition): self
    {
        $this->fallback = $condition(...);

        return $this;
    }

    /**
     * Supply the native fallback predicate when the route is compiled.
     *
     * @internal
     *
     * @return Fallback|null
     */
    public function fallback(): ?Closure
    {
        return $this->fallback;
    }

    /**
     * Retrieve the reader registered for this route.
     *
     * @internal
     *
     * @return (Closure(CController, string): array<array-key, mixed>)|null
     */
    public function payloadReader(): ?Closure
    {
        return $this->reader;
    }
}
