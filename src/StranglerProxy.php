<?php

declare(strict_types=1);

namespace Cosmira\Strangler;

use CController;
use Closure;
use Cosmira\Strangler\Internal\Payload\BodyParameters;
use Cosmira\Strangler\Internal\Payload\NativeRequestGuard;
use Cosmira\Strangler\Response\Json;
use CWebApplication;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Message\ResponseInterface;

/**
 * @phpstan-import-type Config from Strangler
 * @phpstan-import-type Action from Strangler
 * @phpstan-import-type Choice from Strangler
 * @phpstan-import-type Route from Strangler
 * @phpstan-import-type PayloadReader from Strangler
 * @phpstan-import-type Prepared from UpstreamRequest
 *
 * @phpstan-type Snapshot array{payload: array<array-key, mixed>, body: string|null}
 */
final class StranglerProxy
{
    /**
     * Log when the original request data keeps an action in Yii.
     */
    private const BYPASS_PAYLOAD = 'bypass_payload';

    /**
     * Send upstream attempts through the HTTP transport boundary.
     */
    private readonly UpstreamTransport $transport;

    /**
     * Send responses through the Yii output boundary.
     */
    private readonly ResponseEmitter $emitter;

    /**
     * Carry the owning filter's observer into the action's individual HTTP attempts.
     *
     * @var Config
     */
    private array $requestConfig = [];

    /**
     * Attribute intermediate failures to the originating action in Yii diagnostics.
     */
    private string $requestAction = 'request';

    /**
     * Supply a client and optional output/clock adapters.
     *
     * @param Closure(): float|null $clock
     */
    public function __construct(
        ?ClientInterface $client = null,
        ?ResponseEmitter $emitter = null,
        ?Closure $clock = null,
    ) {
        $this->emitter = $emitter ?? new ResponseEmitter();
        $this->transport = new UpstreamTransport(
            $client, $this->emitter, $clock ?? static fn (): float => microtime(true),
        );
    }

    /**
     * Send one application-defined step to the configured upstream without ending the Yii request.
     *
     * @param array<array-key, mixed>      $query
     * @param array<array-key, mixed>|null $body
     */
    public function request(
        string $method, string $path, array $query = [], ?array $body = null,
        ?int $expects = null,
    ): ResponseInterface {
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PATCH', 'PUT', 'DELETE'], true)
            || ! preg_match('~^/(?!/)[^?#\\\\\x00-\x20]*$~D', $path)
            || preg_match('~(?:^|/)[.]{1,2}(?:/|$)~', rawurldecode($path))) {
            throw new InvalidArgumentException(
                'Expected a local upstream resource path and HTTP method.',
            );
        }

        return $this->transport->request(
            $method, $path, $query, $body, $expects, $this->requestConfig, $this->requestAction,
        );
    }

    /**
     * Confirm one REST write before the action continues. A 204 receipt must be empty.
     *
     * @param array<array-key, mixed>      $query
     * @param array<array-key, mixed>|null $body
     * @param (callable(mixed): bool)|null $confirm Accept the decoded acknowledgement.
     */
    public function write(
        string $method, string $path, array $query = [], ?array $body = null,
        int $expects = 200, ?callable $confirm = null,
    ): ResponseInterface {
        if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('A write requires POST, PUT, PATCH or DELETE.');
        }
        $response = $this->request($method, $path, $query, $body, $expects);
        $status = $response->getStatusCode();
        if ($status >= 400) {
            return $response;
        }
        if ($status !== $expects) {
            return Json::invalidResponse($response);
        }
        if ($status === 204) {
            return (string) $response->getBody() === ''
                ? $response : Json::invalidResponse($response);
        }

        return $confirm === null ? $response : self::confirmJson($response, $confirm);
    }

    /**
     * Leave confirmed response bytes readable even when the upstream stream cannot rewind.
     *
     * @param callable(mixed): bool $confirm
     */
    private static function confirmJson(
        ResponseInterface $response, callable $confirm,
    ): ResponseInterface {
        $receipt = (string) $response->getBody();

        try {
            $json = json_decode($receipt, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return Json::invalidResponse($response);
        }

        return $confirm($json) === true
            ? $response->withBody(Utils::streamFor($receipt)) : Json::invalidResponse($response);
    }

    /**
     * Check whether the feature is enabled and the action has an upstream route.
     *
     * @param Config $config
     */
    public static function shouldHandle(array $config, string $actionId): bool
    {
        $actionKey = self::normalizeActionKey($actionId);
        if (! YiiRuntime::allowsFeature($config, $actionKey)) {

            return false;
        }

        if (self::declaration($config, $actionKey) === null) {
            YiiRuntime::logDecision($config, $actionKey, 'route_unmapped');

            return false;
        }

        return true;
    }

    /**
     * Find a Yii action's destination in the filter declaration.
     *
     * @param Config $config
     *
     * @return Action|Choice|Route|null
     */
    private static function declaration(array $config, string $action): ?array
    {
        $routes = $config['routes'] ?? [];
        $actions = $config['actions'] ?? [];
        $choices = $config['choices'] ?? [];

        return $routes[$action] ?? $actions[$action] ?? $choices[$action] ?? null;
    }

    /**
     * Check whether a callback or payload field requires legacy handling.
     *
     * @param Config                       $config
     * @param array<array-key, mixed>|null $payload
     */
    public static function shouldBypass(
        CController $controller,
        array $config,
        string $actionId,
        ?array $payload = null,
    ): bool {
        $actionKey = self::normalizeActionKey($actionId);
        $route = self::declaration($config, $actionKey);
        if (self::queryIsNative($controller, $config, $actionKey, $route)) {
            return true;
        }
        if (isset($route['choose'])) {
            $original = $payload === null
                ? self::readPayload(
                    $controller, $config['actionOptions'] ?? [], $actionKey, $route['incoming'],
                )
                : ['payload' => $payload, 'body' => null];
            $selected = $route['choose']($original['payload'], $_GET);
            if ($selected === null) {
                return true;
            }
            $destination = $selected->build()['config'];
            $form = self::readPayload($controller, $destination, $actionKey, snapshot: $original);

            return self::shouldBypass($controller, $destination, $actionKey, $form['payload']);
        }
        if (isset($route['run'])) {
            return self::actionIsNative(
                $controller, $config['actionOptions'] ?? [], $actionKey, $route, $payload,
            );
        }
        $bound = ControllerContract::resolveConfig($config, $controller);

        return self::payloadIsNative(
            $controller, $bound, $actionKey, $payload, ControllerContract::forModel($bound),
        );
    }

    /**
     * Resolve declared native searches and application bypasses before model binding.
     *
     * @param Config                   $config
     * @param Action|Choice|Route|null $route
     */
    private static function queryIsNative(
        CController $controller, array $config, string $action, ?array $route,
    ): bool {
        $method = self::application()->getRequest()->getRequestType();
        $incoming = $route['incoming'] ?? null;
        if (($incoming !== null && $incoming !== $method)
            || NativeRequestGuard::hasNativeFilter($config['nativeQueryFilters'] ?? [], $_GET)) {
            return true;
        }
        $bypass = $config['bypass'] ?? null;

        return ($bypass !== null && $bypass($controller, $action, $_GET))
            || (isset($route['fallback']) && $route['fallback']($_GET, $controller));
    }

    /**
     * Evaluate payload eligibility once against the original native request snapshot.
     *
     * @param Config                       $config
     * @param array<array-key, mixed>|null $payload
     */
    private static function payloadIsNative(
        CController $controller, array $config, string $actionKey, ?array $payload,
        ?ControllerContract $contract = null,
    ): bool {
        $predicate = $config['bypassPayload'] ?? null;
        $guards = $config['requestGuards'] ?? [];
        if ($predicate === null && $guards === [] && $contract === null) {
            return false;
        }
        $original = $payload ?? self::readPayload($controller, $config, $actionKey)['payload'];
        if (($predicate !== null && $predicate($original, $actionKey, $_GET))
            || self::requestGuardMatches(
                $guards, $original, $actionKey, $config['bodyIdentifier'] ?? null,
            )) {
            return true;
        }

        return $contract !== null
            && self::hasNativeRelationWrite($controller, $contract, $config, $actionKey, $original);
    }

    /**
     * Check the submitted fields against the configured native request guards.
     *
     * @param list<NativeRequestGuard> $guards
     * @param array<array-key, mixed>  $payload
     */
    private static function requestGuardMatches(
        array $guards, array $payload, string $action, ?string $identifier,
    ): bool {
        $method = self::application()->getRequest()->getRequestType();
        foreach ($guards as $guard) {
            if ($guard->bypass($payload, $action, $_GET, $method, $identifier)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep unadapted nested writes local after consuming declared route parameters.
     *
     * @param Config                  $config
     * @param array<array-key, mixed> $payload
     */
    private static function hasNativeRelationWrite(
        CController $controller, ControllerContract $contract, array $config,
        string $action, array $payload,
    ): bool {
        $relations = in_array($action, ['create', 'edit'], true)
            ? $contract->nativeRelations($controller) : [];
        if ($relations === []) {
            return false;
        }
        $routes = $config['routes'] ?? [];
        $route = $routes[$action] ?? [];
        $binding = BodyParameters::resolve($route['fromBody'] ?? [], $payload);
        if ($binding === false) {
            return true;
        }
        $adapted = $config['requestRelations'] ?? [];
        $native = array_diff(
            array_map(strtolower(...), $relations), $adapted['*'] ?? [], $adapted[$action] ?? [],
        );
        $fields = array_map(strtolower(...), array_keys((array) $binding['payload']));

        return array_intersect($fields, $native) !== [];
    }

    /**
     * Forward a mapped action unless a bypass keeps it on the legacy controller.
     *
     * @param Config $config
     */
    public function handle(CController $controller, array $config, string $actionId): bool
    {
        $action = self::normalizeActionKey($actionId);
        if ($this->dispatch($controller, $config, $action)) {
            return true;
        }

        $required = $config['requiredActions'] ?? [];
        if (! in_array($action, $required, true) && ! in_array('*', $required, true)) {
            return false;
        }
        $route = self::declaration($config, $action);
        if ($route === null) {
            return false;
        }

        $error = 'strangler_native_fallback';
        YiiRuntime::logRejection($config, $action, $route['path'] ?? '', $error);
        $this->emitter->error(500, $error);

        return true;
    }

    /**
     * A chosen destination consumes the same native form and raw body as its selector.
     *
     * @param Config        $config
     * @param Snapshot|null $snapshot
     */
    private function dispatch(
        CController $controller, array $config, string $actionKey, ?array $snapshot = null,
    ): bool {
        $route = self::declaration($config, $actionKey);
        if ($route === null) {
            YiiRuntime::logDecision($config, $actionKey, 'route_unmapped');

            return false;
        }

        if (self::queryIsNative($controller, $config, $actionKey, $route)) {
            YiiRuntime::logDecision($config, $actionKey, 'bypass_callback');

            return false;
        }
        $bound = isset($route['method']) ? ControllerContract::resolveConfig($config, $controller)
            : ($config['actionOptions'] ?? []);
        unset($bound['bypass'], $bound['nativeQueryFilters']);

        $inline = self::routeMapping($bound, $route, $actionKey);

        try {
            $original = self::readPayload(
                $controller, $bound, $actionKey,
                isset($route['choose']) ? $route['incoming'] : null, $snapshot,
            );
        } catch (JsonException) {
            $this->emitter->error(400, 'strangler_invalid_payload', $inline);

            return true;
        }
        if (isset($route['choose'])) {
            return $this->dispatchChoice($controller, $config, $actionKey, $route, $original);
        }
        if (isset($route['run'])) {
            return $this->runAction(
                $controller, $bound, $actionKey, $route, $original['payload'],
                $inline?->withPayload($original['payload'], $original['body']),
            );
        }

        return $this->forward($controller, $bound, $actionKey, $route, $inline, $original);
    }

    /**
     * Keep the outgoing route method and the actual Yii request method available to mappings.
     *
     * @param Config              $config
     * @param Route|Action|Choice $route
     */
    private static function routeMapping(
        array $config, array $route, string $action,
    ): ?InlineMapping {
        $context = [
            'action'        => $action, 'query' => $_GET, 'payload' => null,
            'method'        => $route['method'] ?? $route['incoming'],
            'requestMethod' => self::application()->getRequest()->getRequestType(),
        ];
        if (! isset($route['method'])) {
            $context['plainJson'] = true;
        }
        if ($route['singleResponse'] ?? false) {
            $context['singleResponse'] = true;
        }
        if (isset($config['bodyIdentifier'])) {
            $context['identifier'] = $config['bodyIdentifier'];
        }

        return isset($config['mappings']) ? new InlineMapping($config['mappings'], $context) : null;
    }

    /**
     * Dispatch the selected destination with the original request snapshot.
     *
     * @param Config   $config
     * @param Choice   $route
     * @param Snapshot $original
     */
    private function dispatchChoice(
        CController $controller, array $config, string $action, array $route, array $original,
    ): bool {
        $selected = $route['choose']($original['payload'], $_GET);
        if ($selected === null) {
            YiiRuntime::logDecision($config, $action, self::BYPASS_PAYLOAD);

            return false;
        }

        return $this->dispatch($controller, $selected->build()['config'], $action, $original);
    }

    /**
     * Run application requests only after native guards and mandatory checks have passed.
     *
     * @param Config                  $config
     * @param Action                  $route
     * @param array<array-key, mixed> $payload
     */
    private function runAction(
        CController $controller, array $config, string $action,
        array $route, array $payload, ?InlineMapping $inline,
    ): bool {
        if (self::actionIsNative($controller, $config, $action, $route, $payload)) {
            YiiRuntime::logDecision($config, $action, self::BYPASS_PAYLOAD);

            return false;
        }
        $before = $config['beforeRequest'] ?? null;
        if ($before !== null) {
            $before($payload, $action, $controller);
        }
        $api = clone $this;
        $api->requestConfig = $config;
        $api->requestAction = $action;
        $steps = $route['run']($api, $_GET, $payload);
        $this->transport->sendAction($config, $action, $steps, $inline);

        return true;
    }

    /**
     * Check action eligibility against the same original form used for dispatch.
     *
     * @param Config                       $config
     * @param Action                       $route
     * @param array<array-key, mixed>|null $payload
     */
    private static function actionIsNative(
        CController $controller, array $config, string $action, array $route, ?array $payload,
    ): bool {
        $contract = isset($route['checkNative']) ? ControllerContract::forModel($config) : null;
        $original = $payload;
        if ($contract !== null) {
            $incoming = $route['incoming'];
            $original ??= self::readPayload($controller, $config, $action, $incoming)['payload'];
            $identifier = $config['bodyIdentifier'] ?? null;
            if ($contract->shouldBypass(
                $controller, $action, $_GET, $original, $identifier, $incoming,
            )) {
                return true;
            }
        }

        return self::payloadIsNative($controller, $config, $action, $original, $contract);
    }

    /**
     * Resolve the upstream route and prepare the native payload for transport.
     *
     * @param Config                                                     $config
     * @param Route                                                      $route
     * @param array{payload: array<array-key, mixed>, body: string|null} $snapshot
     */
    private function forward(
        CController $controller,
        array $config,
        string $actionKey,
        array $route,
        ?InlineMapping $inline,
        array $snapshot,
    ): bool {
        $payload = $snapshot['payload'];
        $contract = ControllerContract::forModel($config);
        $nativeBypass = $contract !== null
            && $contract->shouldBypass(
                $controller, $actionKey, $_GET, $payload, $config['bodyIdentifier'] ?? null,
                $route['incoming'] ?? null,
            );
        if ($nativeBypass
            || self::payloadIsNative($controller, $config, $actionKey, $payload, $contract)) {
            YiiRuntime::logDecision($config, $actionKey, self::BYPASS_PAYLOAD);

            return false;
        }
        $mapping = $inline?->withPayload($payload, $snapshot['body']);

        $prepared = UpstreamRequest::prepare(
            $controller, $config, $actionKey, $route, $snapshot, $mapping,
        );
        if ($prepared === false) {
            YiiRuntime::logDecision($config, $actionKey, 'mapping_unsupported');

            return false;
        }
        $check = $config['beforeRequest'] ?? null;

        return $this->sendPrepared(
            $config, $actionKey, $route['path'], $prepared, $mapping,
            $check === null ? null : static fn () => $check($payload, $actionKey, $controller),
        );
    }

    /**
     * Resolve route parameters and execute one prepared upstream attempt.
     *
     * @param Config   $config
     * @param Prepared $prepared
     */
    private function sendPrepared(
        array $config,
        string $actionKey,
        string $routeTemplate,
        array $prepared,
        ?InlineMapping $inline,
        ?Closure $beforeRequest,
    ): bool {
        $outgoing = $prepared['outgoing'];

        try {
            $outgoing['path'] = UpstreamRequest::resolvePath(
                $routeTemplate, $prepared['pathQuery'],
                $outgoing['payload'], $prepared['routeId'], $prepared['parameters'],
            );
        } catch (InvalidArgumentException) {
            if (isset($config['controllerContract'])) {
                return false;
            }
            YiiRuntime::logRejection(
                $config, $actionKey, $routeTemplate, 'strangler_route_parameter_missing',
            );
            $this->emitter->error(
                400, 'strangler_route_parameter_missing', $inline,
            );

            return true;
        }
        if ($beforeRequest !== null) {
            $beforeRequest();
        }
        $this->transport->send($config, $actionKey, $outgoing, $routeTemplate, $inline);

        return true;
    }

    /**
     * Normalize legacy action names for route lookup.
     */
    private static function normalizeActionKey(string $actionId): string
    {
        return strtolower($actionId);
    }

    /**
     * Read one payload snapshot while preserving the original JSON body.
     *
     * @param Config        $config
     * @param Snapshot|null $snapshot
     *
     * @return Snapshot
     */
    private static function readPayload(
        CController $controller,
        array $config,
        string $actionKey,
        ?string $incoming = null,
        ?array $snapshot = null,
    ): array {
        $mappings = $config['mappings'] ?? [];
        $routes = $config['routes'] ?? [];
        $route = $routes[$actionKey] ?? [];
        $plain = isset($mappings['jsonFields']);
        $method = $incoming ?? $route['method'] ?? null;
        if ($plain && in_array($method, ['GET', 'HEAD'], true)) {
            return ['payload' => [], 'body' => null];
        }
        if ($snapshot !== null) {
            return $plain && $snapshot['body'] !== null
                ? self::plainJsonPayload($snapshot['body']) : $snapshot;
        }
        $reader = $route['payloadReader'] ?? $config['payloadReader'] ?? null;
        $native = self::nativePayload($controller, $config, $actionKey, $reader);
        if ($native !== null) {
            return $native;
        }

        $body = self::application()->getRequest()->getRawBody();

        return $plain ? self::plainJsonPayload($body) : self::legacyJsonPayload($body);
    }

    /**
     * Use configured Yii form readers before falling back to the raw JSON body.
     *
     * @param Config             $config
     * @param PayloadReader|null $reader
     *
     * @return Snapshot|null
     */
    private static function nativePayload(
        CController $controller, array $config, string $actionKey, ?callable $reader,
    ): ?array {
        if ($reader === null && isset($config['controllerContract'])) {
            return [
                'payload' => $config['controllerContract']->payload($controller),
                'body'    => null,
            ];
        }

        if ($reader !== null) {
            return ['payload' => $reader($controller, $actionKey), 'body' => null];
        }

        return YiiRuntime::fileMappings($config, $actionKey) !== null
            ? ['payload' => $_POST, 'body' => null] : null;
    }

    /**
     * Decode the default JSON body while retaining the original bytes for forwarding.
     *
     * @return Snapshot
     */
    private static function legacyJsonPayload(string $body): array
    {
        if (trim($body) === '') {
            return ['payload' => [], 'body' => $body];
        }

        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! is_array($decoded)) {
            throw new JsonException('Strangler requires a JSON object or array.');
        }

        return ['payload' => $decoded, 'body' => $body];
    }

    /**
     * Keep JSON objects and numbers distinct from lists and strings for typed fields.
     *
     * @return Snapshot
     */
    private static function plainJsonPayload(string $body): array
    {
        $decoded = trim($body) === '' ? null : json_decode($body, flags: JSON_THROW_ON_ERROR);

        return [
            'payload' => is_array($decoded) || $decoded instanceof \stdClass
                ? (array) $decoded : [],
            'body'    => null,
        ];
    }

    /**
     * Require the web application used by this Yii controller adapter.
     */
    public static function application(): CWebApplication
    {
        return YiiRuntime::application();
    }
}
