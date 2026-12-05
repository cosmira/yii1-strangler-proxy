<?php

declare(strict_types=1);

namespace Cosmira\Strangler\Tests;

use CController;
use CFilterChain;
use Cosmira\Strangler\InlineMapping;
use Cosmira\Strangler\ResponseEmitter;
use Cosmira\Strangler\RouteOptions;
use Cosmira\Strangler\Strangler;
use Cosmira\Strangler\StranglerFilter;
use Cosmira\Strangler\StranglerProxy;
use Cosmira\Strangler\Tests\Fixtures\ApplicationEnded;
use Cosmira\Strangler\Tests\Fixtures\Controller;
use Cosmira\Strangler\Tests\Fixtures\NativeControllerContract;
use Cosmira\Strangler\Tests\Fixtures\Request;
use Cosmira\Strangler\Tests\Fixtures\User;
use Cosmira\Strangler\Tests\Fixtures\WebApplication;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as HttpRequest;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Yii;

#[PreserveGlobalState(false)]
final class StranglerProxyTest extends TestCase
{
    /** @var list<array{request: RequestInterface, options: array<array-key, mixed>}> */
    private array $history = [];

    private Controller $controller;

    private WebApplication $application;

    private Request $request;

    protected function setUp(): void
    {
        if (! defined('YII_DEBUG')) {
            define('YII_DEBUG', in_array($this->name(), ['testDebugLoggingAndRoundedTiming', 'testGeneratedErrorsExposeZeroUpstreamTimeInDebug'], true));
        }
        foreach (array_keys($_SERVER) as $key) {
            if (str_starts_with($key, 'HTTP_')) {
                unset($_SERVER[$key]);
            }
        }
        $_GET = [];
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST'] = 'legacy.test';
        $_SERVER['SCRIPT_FILENAME'] = __DIR__.'/bootstrap.php';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['REQUEST_URI'] = '/index.php';
        Yii::setApplication(null);
        $logger = Yii::getLogger();
        self::assertInstanceOf(\CLogger::class, $logger);
        $logger->flush(false);
        $this->application = new WebApplication([
            'basePath'    => __DIR__,
            'runtimePath' => __DIR__,
            'language'    => 'ru',
            'components'  => [
                'request' => ['class' => Request::class],
                'user'    => ['class' => User::class],
            ],
            'params' => ['strangler' => [
                'base_uri' => 'https://backend.test',
                'features' => ['example' => true],
            ]],
        ]);
        $request = $this->application->getRequest();
        self::assertInstanceOf(Request::class, $request);
        $this->request = $request;
        $this->controller = new Controller('example');
        http_response_code(200);
    }

    #[TestWith(['export', 200, 502])]
    #[TestWith(['export', 206, 206])]
    #[TestWith(['export', 204, 502])]
    #[TestWith(['export', 299, 502])]
    #[TestWith(['export', 199, 199])]
    #[TestWith(['export', 300, 300])]
    #[TestWith(['export', 403, 403])]
    #[TestWith(['preview', 206, 502])]
    #[TestWith(['inspect', 204, 204])]
    public function testExpectedStatusesApplyOnlyToDeclaredActions(
        string $action, int $status, int $expected,
    ): void {
        $config = Strangler::proxy('example')
            ->get('export', '/file', binary: true, expects: 206)
            ->get('preview', '/file', expects: 200)->get('inspect', '/file')->build()['config'];
        $bytes = $status === 204 ? '' : "file\x00bytes";
        $client = $this->client([new Response($status, ['Content-Type' => 'application/octet-stream'], $bytes)]);
        $result = $this->capture(fn () => $this->proxy($client)->handle($this->controller, $config, $action));

        self::assertSame($expected, http_response_code());
        self::assertSame($expected === 502 ? '{"state":"error","error":"invalid_upstream_response"}' : $bytes, $result);
        self::assertCount(1, $this->history);
    }

    public function testUnexpectedStatusOnALaterPageDiscardsTheCollection(): void
    {
        $config = Strangler::proxy('example')
            ->query(complete: ['get' => 20])->get('get', '/items', expects: 200)->build()['config'];
        $client = $this->client([$this->collectionPage(1), $this->collectionPage(2, 206)]);

        $result = $this->capture(fn () => $this->proxy($client)->handle($this->controller, $config, 'get'));

        self::assertSame(502, http_response_code());
        self::assertSame('{"state":"error","error":"invalid_upstream_response"}', $result);
        self::assertCount(2, $this->history);
    }

    public function testUnexpectedWriteSuccessUsesTheErrorMapperWithoutReplayingTheWrite(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $config = Strangler::proxy('example')
            ->mapJsonErrors(static fn (mixed $json, ResponseInterface $response): ResponseInterface => new Response($response->getStatusCode(), [], 'mapped:'.json_encode($json, JSON_THROW_ON_ERROR)))
            ->post('create', '/items', expects: 201)->build()['config'];
        $client = $this->client([new Response(200, [], '{"data":{"id":1}}')]);

        $result = $this->capture(fn () => $this->proxy($client)->handle($this->controller, $config, 'create'));

        self::assertSame(502, http_response_code());
        self::assertSame('mapped:{"state":"error","error":"invalid_upstream_response"}', $result);
        self::assertCount(1, $this->history);
        self::assertFalse($this->controller->ran);
    }

    public function testEveryVerbCarriesItsDeclaredStatusToTheTransport(): void
    {
        $config = Strangler::proxy('example')->put('edit', '/items', expects: 200)
            ->patch('rename', '/items', expects: 202)->delete('remove', '/items', expects: 204)
            ->route('inspect', 'HEAD', '/items', expects: 203)->build()['config'];
        $client = $this->client(array_fill(0, 4, new Response(201)));
        foreach (['edit', 'rename', 'remove', 'inspect'] as $action) {
            $this->capture(fn () => $this->proxy($client)->handle($this->controller, $config, $action));
            self::assertSame(502, http_response_code());
        }
        self::assertCount(4, $this->history);
    }

    /** @param 'get'|'post'|'put'|'patch'|'delete' $verb */
    #[TestWith(['get'])]
    #[TestWith(['post'])]
    #[TestWith(['put'])]
    #[TestWith(['patch'])]
    #[TestWith(['delete'])]
    public function testIncomingVerbSelectsTheExecutorBeforeReadingThePayload(string $verb): void
    {
        $this->request->body = 'invalid JSON';
        $config = Strangler::proxy('catalog')->mapQuery([])
            ->{$verb}('save', '/stores/{storeId}', incoming: 'post')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200, [], 'saved')]));
        $_GET = ['storeId' => 'store:42'];

        self::assertTrue(StranglerProxy::shouldBypass($this->controller, $config, 'Save'));
        self::assertFalse($proxy->handle($this->controller, $config, 'Save'));
        self::assertCount(0, $this->history);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->request->body = '{}';
        self::assertSame('saved', $this->capture(fn () => $proxy->handle($this->controller, $config, 'Save')));
        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame(strtoupper($verb), $request->getMethod());
        self::assertSame('/stores/store%3A42', $request->getUri()->getPath());
        self::assertSame('', $request->getUri()->getQuery());
    }

    public function testExplicitIncomingVerbOverridesTheCrudDefaultAndPreservesItsQueryGuard(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $contract = new NativeControllerContract($this->createStub(\CActiveRecord::class));
        $config = Strangler::proxy('example')->using($contract)->uppercase('ITEM_ID')
            ->patch('edit', '/items/{id}', incoming: 'POST')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200, [], '{"data":{"id":4}}')]));

        $_GET = ['id' => '4', 'filter' => 'malformed'];
        self::assertFalse($proxy->handle($this->controller, $config, 'edit'));
        self::assertCount(0, $this->history);

        $_GET = ['id' => '4'];
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'edit'));
        self::assertCount(1, $this->history);
        self::assertSame('PATCH', $this->history[0]['request']->getMethod());
        self::assertSame('/items/4', $this->history[0]['request']->getUri()->getPath());
    }

    public function testIncomingVerbIsValidatedAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported incoming HTTP method.');

        Strangler::proxy('catalog')->put('save', '/settings', incoming: '');
    }

    #[TestWith([199])]
    #[TestWith([300])]
    public function testRoutesRequireAnExpectedSuccessStatus(int $status): void
    {
        $this->expectException(InvalidArgumentException::class);
        Strangler::proxy('example')->get('get', '/items', expects: $status);
    }

    #[TestWith([200, 201, 502])]
    #[TestWith([201, 201, 201])]
    #[TestWith([299, 299, 299])]
    #[TestWith([403, 201, 403])]
    #[TestWith([200, null, 200])]
    public function testIntermediateRequestsHonorTheirExpectedStatus(
        int $upstream, ?int $expects, int $expected,
    ): void {
        $proxy = $this->proxy($this->client([new Response($upstream, [], 'upstream')]));
        $response = $proxy->request('POST', '/items', body: ['name' => 'desk'], expects: $expects);

        self::assertSame($expected, $response->getStatusCode());
        self::assertSame($expected === 502 ? '{"state":"error","error":"invalid_upstream_response"}' : 'upstream',
            (string) $response->getBody());
        self::assertCount(1, $this->history);
    }

    public function testIntermediateWriteReportsUnavailableBackendWithoutRetrying(): void
    {
        $failure = new ConnectException('offline', new HttpRequest('POST', '/items'));
        $proxy = $this->proxy($this->client([$failure]));

        $response = $proxy->request('POST', '/items', expects: 201);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('{"error":"service_temporarily_unavailable"}', (string) $response->getBody());
        self::assertCount(1, $this->history);
    }

    public function testIntermediateRequestsRejectInvalidExpectationsBeforeTransport(): void
    {
        $proxy = $this->proxy($this->client([]));
        $this->expectException(InvalidArgumentException::class);
        $proxy->request('POST', '/items', expects: 400);
    }

    public function testPlainCollectionCombinesPagesWithoutAFieldNamingConvention(): void
    {
        $config = Strangler::proxy('example')->query(complete: ['get' => 1])
            ->get('get', '/items')->build()['config'];
        $pages = array_map(static fn (int $page): Response => new Response(200, [], json_encode([
            'data' => [['id' => $page]],
            'meta' => ['current_page' => $page, 'last_page' => 2, 'per_page' => 1, 'total' => 2],
        ], JSON_THROW_ON_ERROR)), [1, 2]);

        $body = $this->capture(fn () => $this->proxy($this->client($pages))
            ->handle($this->controller, $config, 'get'));

        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame([['id' => 1], ['id' => 2]], $json['data'] ?? null);
        self::assertCount(2, $this->history);
    }

    public function testApplicationStepsReturnEachResponseWithTheTrustedTransportOptions(): void
    {
        $proxy = $this->proxy($this->client([new Response(201), new Response(404)]));
        self::assertSame(201, $proxy->request('POST', '/parents/a/items', ['_method' => 'DELETE'], ['id' => 'b'])->getStatusCode());
        self::assertSame(404, $proxy->request('DELETE', '/parents/a/items/b')->getStatusCode());
        self::assertCount(2, $this->history);
        $first = $this->history[0]['request'];
        self::assertSame('7', $first->getHeaderLine('X-User-Id'));
        self::assertSame('POST', $first->getHeaderLine('X-Http-Method-Override'));
        self::assertSame('{"id":"b"}', (string) $first->getBody());
        self::assertSame('', (string) $this->history[1]['request']->getBody());
        $this->expectException(InvalidArgumentException::class);
        $proxy->request('GET', '//another-host/path');
    }

    public function testInjectedClientSuppliesTheResponseWithoutOpeningANetworkConnection(): void
    {
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'http://127.0.0.1:1', 'timeout' => 0.05, 'connect_timeout' => 0.05,
        ]);
        $proxy = $this->proxy($this->client([new Response(200, [], 'injected')]));
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];

        self::assertSame('injected', $this->capture(
            fn () => $proxy->handle($this->controller, $config, 'get'),
        ));
        self::assertCount(1, $this->history);
    }

    #[RunInSeparateProcess]
    public function testConfiguredFilterForwardsInsteadOfRunningTheLegacyAction(): void
    {
        $filter = Strangler::proxy('example')->get('get', '/api/items')->build();
        $filter['client'] = $this->client([new Response(200, [], 'upstream')]);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$filter]);

        $body = $this->capture(static fn () => $chain->run());

        self::assertSame('upstream', $body);
        self::assertFalse($this->controller->ran);
        self::assertCount(1, $this->history);
    }

    #[DataProvider('legacyCases')]
    public function testDisabledUnmappedAndUnsupportedRequestsRunInYii(string $kind): void
    {
        $builder = Strangler::proxy('example')->get($kind === 'unmapped' ? 'view' : 'get', '/api/items');
        if ($kind === 'disabled') {
            $this->application->getParams()->add('strangler', ['features' => ['example' => false]]);
        }
        if ($kind === 'unsupported') {
            $builder->bypassUsing(static fn () => true);
        }
        $filter = $builder->build();
        $filter['client'] = $this->client([]);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$filter]);

        $chain->run();

        self::assertTrue($this->controller->ran);
        self::assertCount(0, $this->history);
    }

    /** @return list<array{string}> */
    public static function legacyCases(): array
    {
        return [['disabled'], ['unmapped'], ['unsupported']];
    }

    public function testBypassSeesControllerActionAndTheOriginalQuery(): void
    {
        $_GET = ['filter' => ['unsupported' => '*']];
        $received = [];
        $config = Strangler::proxy('example')
            ->bypassUsing(static function (CController $controller, string $action, array $query) use (&$received): bool {
                $received = [$controller, $action, $query];

                return true;
            })->build()['config'];

        self::assertTrue(StranglerProxy::shouldBypass($this->controller, $config, 'GET'));
        self::assertSame([$this->controller, 'get', $_GET], $received);
    }

    public function testBypassRetainsFieldsWhoseValueIsNull(): void
    {
        $config = Strangler::proxy('example')
            ->request(reader: static fn () => ['special' => null])
            ->request(bypass: static fn (array $payload, string $action): bool => $action === 'put' && array_intersect_key($payload, array_flip(['special'])) !== [])
            ->build()['config'];

        self::assertTrue(StranglerProxy::shouldBypass($this->controller, $config, 'put'));
        self::assertFalse(StranglerProxy::shouldBypass($this->controller, $config, 'post'));
    }

    public function testTransformsRequestAndResponseAndKeepsTheBodyIdentifier(): void
    {
        $_GET = ['r' => 'example/update', 'start' => 10];
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer token';
        $_SERVER['HTTP_CONNECTION'] = 'keep-alive';
        $_SERVER['HTTP_CONTENT_LENGTH'] = '99';
        $transformed = false;
        $events = [];
        $config = Strangler::proxy('example')
            ->mapQuery(static fn (array $query): array => ['page' => $query['start'] ?? 0])
            ->mapPayload(static fn (array $payload): array => ['name' => $payload['NAME'] ?? null])
            ->mapJsonResponse(static function (mixed $json, ResponseInterface $response) use (&$transformed): ResponseInterface {
                $transformed = true;

                return new Response(202, $response->getHeaders(), 'mapped:'.(is_string($json) ? $json : json_encode($json, JSON_THROW_ON_ERROR)));
            })
            ->request(reader: static fn () => ['ID' => 'a/b c', 'NAME' => 'Alice'])
            ->request(parameters: static fn (array $context): array => ['id' => $context['query']['id'] ?? $context['payload']['ID'] ?? null])
            ->put('update', '/api/items/{id}')
            ->afterAttempt(static function (string $method, string $path) use (&$events, &$transformed): void {
                $events[] = [$method, $path, $transformed];
            })->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201, ['X-Upstream' => 'yes'], '"saved"')]));

        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'UPDATE'));

        self::assertSame('mapped:saved', $body);
        self::assertSame(202, http_response_code());
        self::assertSame([['PUT', '/api/items/a%2Fb%20c', false]], $events);
        $request = $this->history[0]['request'];
        self::assertSame('https://backend.test/api/items/a%2Fb%20c?page=10', (string) $request->getUri());
        self::assertSame(['name' => 'Alice'], json_decode((string) $request->getBody(), true));
        self::assertFalse($request->hasHeader('Authorization'));
        self::assertSame('7', $request->getHeaderLine('X-User-Id'));
        self::assertSame('ru', $request->getHeaderLine('X-Strangler-Locale'));
        self::assertSame('1', $request->getHeaderLine('X-Strangler'));
        self::assertFalse($request->hasHeader('Connection'));
        self::assertNotSame('99', $request->getHeaderLine('Content-Length'));
    }

    public function testUrlIdentifierTakesPrecedenceOverPayload(): void
    {
        $_GET = ['id' => 'url-id'];
        $config = Strangler::proxy('example')->request(parameters: static fn (array $context): array => ['id' => $context['query']['id'] ?? $context['payload']['ID'] ?? null])
            ->request(reader: static fn () => ['ID' => 'body-id'])
            ->put('update', '/api/items/{id}')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(204)]));

        $this->capture(fn () => $proxy->handle($this->controller, $config, 'update'));

        self::assertSame('/api/items/url-id', $this->history[0]['request']->getUri()->getPath());
    }

    #[DataProvider('upstreamStatuses')]
    public function testUpstreamErrorsAndRedirectsAreReturnedWithoutRetry(int $status): void
    {
        $proxy = $this->proxy($this->client([new Response($status, ['Location' => '/next'], 'unchanged')]));
        $config = Strangler::proxy('example')->get('get', '/api/items')->build()['config'];

        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));

        self::assertSame($status, http_response_code());
        self::assertSame('unchanged', $body);
        self::assertCount(1, $this->history);
    }

    /** @return list<array{int}> */
    public static function upstreamStatuses(): array
    {
        return [[302], [422], [500]];
    }

    public function testTransportFailureCallsTheHookOnceAndReturns503(): void
    {
        $events = [];
        $config = Strangler::proxy('example')->post('create', '/api/items')
            ->afterAttempt(static function (string $method, string $path) use (&$events): void {
                $events[] = [$method, $path];
            })->build()['config'];
        $failure = new ConnectException('Connection refused', new HttpRequest('POST', '/api/items'));
        $proxy = $this->proxy($this->client([$failure]));

        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

        self::assertSame(503, http_response_code());
        self::assertSame(['state' => 'error', 'error' => 'service_temporarily_unavailable'], json_decode($body, true));
        self::assertSame([['POST', '/api/items']], $events);
        self::assertCount(1, $this->history);
    }

    public function testUnmappedFileResponseNeverMaterializesItsBody(): void
    {
        $reads = 0;
        $source = Utils::streamFor("file\x00bytes");
        $stream = FnStream::decorate($source, [
            '__toString' => static function () use ($source, &$reads): string {
                $reads++;

                return (string) $source;
            },
        ]);
        $source->seek(4);
        $config = Strangler::proxy('example')
            ->mapQuery(static fn (): array => [])
            ->get('download', '/file')
            ->build()['config'];
        $proxy = $this->proxy($this->client([
            new Response(200, ['Content-Type' => 'application/octet-stream'], $stream),
        ]));

        self::assertSame("file\x00bytes", $this->capture(
            fn () => $proxy->handle($this->controller, $config, 'download'),
        ));
        self::assertSame(0, $reads);
        self::assertCount(1, $this->history);
    }

    public function testNonSeekableJsonResponseRemainsReadableAfterMapping(): void
    {
        $body = '{"data":{"id":42}}';
        $stream = new NoSeekStream(Utils::streamFor($body));
        $config = Strangler::proxy('example')
            ->mapJsonResponse(static function ($json, ResponseInterface $response): ResponseInterface {
                self::assertEquals((object) ['data' => (object) ['id' => 42]], $json);

                return $response->withHeader('X-Mapped', '1');
            })
            ->get('get', '/file')
            ->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200, [], $stream)]));

        self::assertSame($body, $this->capture(
            fn () => $proxy->handle($this->controller, $config, 'get'),
        ));
        self::assertCount(1, $this->history);
    }

    public function testMappedResponseCanTransformAReadOnlyUpstreamStream(): void
    {
        $config = Strangler::proxy('example')
            ->mapJsonResponse(static function ($json, ResponseInterface $response): ResponseInterface {
                $response->getBody()->rewind();
                $response->getBody()->write('{"data":2}');

                return $response;
            })
            ->get('get', '/file')
            ->build()['config'];
        $stream = Utils::streamFor(
            Utils::tryFopen('data://text/plain,{"data":1}', 'rb'),
        );
        self::assertFalse($stream->isWritable());
        $proxy = $this->proxy($this->client([new Response(200, [], $stream)]));

        self::assertSame('{"data":2}', $this->capture(
            fn () => $proxy->handle($this->controller, $config, 'get'),
        ));
    }

    public function testRouteConfigurationOnlyOverridesMappingsAndFallbackForItsAction(): void
    {
        $config = Strangler::proxy('example')
            ->mapQuery(['value' => 'shared'])
            ->bypassUsing(static fn (CController $controller, string $action, array $query): bool => isset($query['legacy']))
            ->get('Search', '/search', configure: static fn (RouteOptions $route) => $route
                ->query(['value' => 'term'])
                ->response(static fn () => new Response(200, [], '{"matched":true}'))
                ->errors(static fn () => new Response(404, [], '{"error":"search_failed"}'))
                ->fallbackWhen(static fn (array $query): bool => isset($query['native_search'])))
            ->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([
            new Response(200, [], '{"data":[]}'),
            new Response(200, [], '{"data":[]}'),
            new Response(404, [], '{"message":"Missing"}'),
        ]));

        $_GET = ['legacy' => 'yes'];
        self::assertFalse($proxy->handle($this->controller, $config, 'search'));

        $_GET = ['native_search' => 'yes'];
        self::assertTrue(StranglerProxy::shouldBypass($this->controller, $config, 'search'));
        self::assertFalse(StranglerProxy::shouldBypass($this->controller, $config, 'get'));
        self::assertFalse($proxy->handle($this->controller, $config, 'search'));

        $_GET = ['value' => 'desk'];
        self::assertSame('{"matched":true}', $this->capture(fn () => $proxy->handle($this->controller, $config, 'search')));
        self::assertSame('{"data":[]}', $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame('{"error":"search_failed"}', $this->capture(fn () => $proxy->handle($this->controller, $config, 'search')));
        self::assertCount(3, $this->history);
        self::assertSame('term=desk', $this->history[0]['request']->getUri()->getQuery());
        self::assertSame('shared=desk', $this->history[1]['request']->getUri()->getQuery());
    }

    public function testMappedUploadAndFormFieldsReachOneMultipartRequest(): void
    {
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'https://backend.test', 'headers' => ['Content-Type' => 'application/json'],
        ]);
        $file = tempnam(sys_get_temp_dir(), 'strangler-upload-');
        self::assertIsString($file);
        file_put_contents($file, "photo\x00bytes");
        $_POST = ['caption' => 'Ignored by the local reader'];
        $_FILES = ['files' => [
            'name'  => ['profile.png'], 'type' => ['image/png'], 'tmp_name' => [$file],
            'error' => [UPLOAD_ERR_OK], 'size' => [11],
        ]];
        \CUploadedFile::reset();
        $config = Strangler::proxy('example')
            ->mapPayload(['caption' => 'note', 'enabled' => 'enabled'])
            ->request(reader: static fn (): array => ['caption' => 'Shared reader'])
            ->post('upload', '/photo', configure: static fn (RouteOptions $route) => $route
                ->reader(static fn (): array => ['caption' => 'Profile photo', 'enabled' => false])
                ->files(['files[0]' => 'photo']))
            ->post('create', '/items')
            ->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200, [], 'uploaded'), new Response(201, [], 'created')]));

        try {
            self::assertSame('uploaded', $this->capture(fn () => $proxy->handle($this->controller, $config, 'upload')));
            $request = $this->history[0]['request'];
            self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
            $body = (string) $request->getBody();
            self::assertStringContainsString('name="photo"; filename="profile.png"', $body);
            self::assertStringContainsString("photo\x00bytes", $body);
            self::assertStringContainsString('name="note"', $body);
            self::assertStringContainsString('Profile photo', $body);
            self::assertMatchesRegularExpression('/name="enabled"\r\n(?:[^\r\n]+\r\n)*\r\n0\r\n/', $body);
            self::assertSame('7', $request->getHeaderLine('X-User-Id'));
            self::assertSame('created', $this->capture(fn () => $proxy->handle($this->controller, $config, 'create')));
            self::assertCount(2, $this->history);
            self::assertSame('{"note":"Shared reader"}', (string) $this->history[1]['request']->getBody());
        } finally {
            $_FILES = [];
            \CUploadedFile::reset();
            unlink($file);
        }
    }

    #[DataProvider('failedUploadErrors')]
    public function testFailedUploadNeverForwardsThePartialFile(int $error): void
    {
        $_FILES = ['photo' => ['name' => 'partial.png', 'type' => 'image/png',
            'tmp_name'                => '/must-not-be-read', 'error' => $error, 'size' => 100]];
        \CUploadedFile::reset();
        $config = Strangler::proxy('example')->mapFiles(['photo' => 'photo'])
            ->post('upload', '/photo')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(422)]));

        try {
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'upload'));
            self::assertCount(1, $this->history);
            self::assertStringNotContainsString('partial.png', (string) $this->history[0]['request']->getBody());
        } finally {
            $_FILES = [];
            \CUploadedFile::reset();
        }
    }

    /** @return list<array{int}> */
    public static function failedUploadErrors(): array
    {
        return [[UPLOAD_ERR_PARTIAL], [UPLOAD_ERR_NO_FILE]];
    }

    public function testFileMappingsDoNotChangeOtherJsonActions(): void
    {
        $this->request->body = '{"name":"Document"}';
        $config = Strangler::proxy('example')->mapFiles(['photo' => 'photo'], ['upload'])
            ->post('create', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201)]));

        $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

        self::assertSame('application/json', $this->history[0]['request']->getHeaderLine('Content-Type'));
        self::assertSame('{"name":"Document"}', (string) $this->history[0]['request']->getBody());
    }

    #[DataProvider('invalidUploadNames')]
    public function testFileMappingsRejectInvalidNames(string $source, mixed $target): void
    {
        $this->expectException(InvalidArgumentException::class);
        Strangler::proxy('example')->mapFiles([$source => $target]);
    }

    /** @return list<array{string, mixed}> */
    public static function invalidUploadNames(): array
    {
        return [['', 'photo'], ['photo', ''], ['photo', null], ['photo', false], ['photo', []]];
    }

    public function testActionFilesOverrideSharedMappingsWithoutLosingOtherUploads(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'strangler-actions-');
        self::assertIsString($file);
        file_put_contents($file, 'file-content');
        $_FILES = ['photo' => ['name' => 'photo.png', 'type' => 'image/png',
            'tmp_name'                => $file, 'error' => UPLOAD_ERR_OK, 'size' => 12]];
        \CUploadedFile::reset();
        $config = Strangler::proxy('example')
            ->mapFiles(['missing' => 'unused', 'photo' => 'attachment'])
            ->mapFiles(['photo' => 'avatar'], ['upload'])
            ->post('upload', '/avatar')->post('create', '/document')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200), new Response(200)]));

        try {
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'upload'));
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

            $upload = (string) $this->history[0]['request']->getBody();
            $document = (string) $this->history[1]['request']->getBody();
            self::assertStringContainsString('name="avatar"', $upload);
            self::assertStringNotContainsString('name="attachment"', $upload);
            self::assertStringContainsString('name="attachment"', $document);
            self::assertStringContainsString('file-content', $document);
        } finally {
            $_FILES = [];
            \CUploadedFile::reset();
            unlink($file);
        }
    }

    public function testNestedMultipartFieldsFailBeforeAnyAttempt(): void
    {
        $config = Strangler::proxy('example')->mapFiles([])
            ->request(reader: static fn (): array => ['nested' => ['value']])
            ->post('upload', '/photo')->build()['config'];
        $proxy = $this->proxy($this->client([]));

        try {
            $proxy->handle($this->controller, $config, 'upload');
            self::fail('Nested multipart values must be rejected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Multipart form fields must be scalar values.', $exception->getMessage());
            self::assertSame([], $this->history);
        }
    }

    public function testUnreadableUploadFailsBeforeAnyAttempt(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'strangler-missing-');
        self::assertIsString($file);
        unlink($file);
        $_FILES = ['photo' => ['name' => 'missing.png', 'type' => 'image/png',
            'tmp_name'                => $file, 'error' => UPLOAD_ERR_OK, 'size' => 1]];
        \CUploadedFile::reset();
        $config = Strangler::proxy('example')->mapFiles(['photo' => 'photo'])
            ->post('upload', '/photo')->build()['config'];
        $proxy = $this->proxy($this->client([]));

        try {
            $proxy->handle($this->controller, $config, 'upload');
            self::fail('Unreadable upload must be rejected.');
        } catch (RuntimeException) {
            self::assertSame([], $this->history);
        } finally {
            $_FILES = [];
            \CUploadedFile::reset();
        }
    }

    public function testMissingBackendReturns500WithoutSendingARequest(): void
    {
        $this->application->getParams()->add('strangler', []);
        $proxy = $this->proxy($this->client([]));
        $config = Strangler::proxy('example')->get('get', '/api/items')->build()['config'];

        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));

        self::assertSame(500, http_response_code());
        self::assertSame(['state' => 'error', 'error' => 'strangler_not_configured'], json_decode($body, true));
        $response = $proxy->request('POST', '/api/items');
        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"error":"strangler_not_configured"}', (string) $response->getBody());
        self::assertCount(0, $this->history);
    }

    public function testJsonPayloadIsReadWithoutAnApplicationSpecificController(): void
    {
        $this->request->body = '{"name":"Alice"}';
        $config = Strangler::proxy('example')->post('create', '/api/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201)]));

        $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

        self::assertSame(['name' => 'Alice'], json_decode((string) $this->history[0]['request']->getBody(), true));
    }

    #[DataProvider('verbatimJsonCases')]
    public function testUnmodifiedJsonReachesBackendWithoutChangingItsShape(string $body): void
    {
        $this->request->body = $body;
        $config = Strangler::proxy('example')->post('create', '/api/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

        self::assertSame($body, (string) $this->history[0]['request']->getBody());
        self::assertSame('application/json', $this->history[0]['request']->getHeaderLine('Content-Type'));
    }

    /** @return list<array{string}> */
    public static function verbatimJsonCases(): array
    {
        return [
            ['{}'],
            ['{"nested":{},"list":[],"numeric":{"0":"first","1":"second"}}'],
            ['{"id":922337203685477580812345,"decimal":1.00,"scientific":1e3}'],
            [' {"spaces": true} '],
        ];
    }

    public function testPayloadMappingReceivesBigIntegerIdentifiersWithoutRounding(): void
    {
        $this->request->body = '{"id":922337203685477580812345}';
        $config = Strangler::proxy('example')->mapPayload(static fn (array $payload): array => $payload)->post('create', '/api/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));

        self::assertSame('{"id":"922337203685477580812345"}', (string) $this->history[0]['request']->getBody());
    }

    public function testHookFailureIsVisible(): void
    {
        $config = Strangler::proxy('example')->get('get', '/api/items')
            ->afterAttempt(static function (): void {
                throw new RuntimeException('notification failed');
            })->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('notification failed');
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
    }

    public function testHookTransportExceptionIsNotMistakenForAnUpstreamFailure(): void
    {
        $calls = 0;
        $config = Strangler::proxy('example')->get('get', '/api/items')
            ->afterAttempt(static function () use (&$calls): void {
                $calls++;

                throw new ConnectException('hook failed', new HttpRequest('POST', '/notify'));
            })->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));

        try {
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
            self::fail('Hook exceptions must remain visible.');
        } catch (ConnectException $exception) {
            self::assertSame('hook failed', $exception->getMessage());
        }

        self::assertSame(1, $calls);
        self::assertCount(1, $this->history);
    }

    public function testInjectedClientKeepsProxyErrorAndRedirectPolicies(): void
    {
        $handler = HandlerStack::create(new MockHandler([new Response(422, [], 'invalid')]));
        $handler->push($this->historyMiddleware());
        $proxy = $this->proxy(new Client(['handler' => $handler]));
        $config = Strangler::proxy('example')->get('get', '/api/items')->build()['config'];

        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));

        self::assertSame(422, http_response_code());
        self::assertSame('invalid', $body);
        self::assertSame('https://backend.test/api/items', (string) $this->history[0]['request']->getUri());
        self::assertFalse($this->history[0]['options']['allow_redirects']);
    }

    public function testBackendUriIsTrimmedBeforeItIsUsedByTheClient(): void
    {
        $this->application->getParams()->add('strangler', ['base_uri' => '  https://backend.test/  ', 'log_requests' => true]);
        $proxy = $this->proxy($this->client([new Response(200)]));
        $config = Strangler::proxy('example')->get('get', '/api/items')->build()['config'];

        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));

        self::assertSame('https://backend.test/api/items', (string) $this->history[0]['request']->getUri());
        $logger = Yii::getLogger();
        self::assertInstanceOf(\CLogger::class, $logger);
        $logs = $logger->getLogs('info', 'strangler');
        self::assertIsArray($logs[0]);
        self::assertIsString($logs[0][0]);
        self::assertStringContainsString('path: /api/items | reason: forwarded', $logs[0][0]);
        self::assertSame('https://backend.test', $this->history[0]['options']['base_uri']);
    }

    public function testExplicitRoutesNormalizeSupportedMethods(): void
    {
        $config = Strangler::proxy('example')->route('edit', 'patch', '/items/{id}')->build()['config'];

        self::assertSame('PATCH', $config['routes']['edit']['method'] ?? null);
    }

    public function testExplicitRoutesRejectUnsupportedMethods(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported upstream HTTP method.');

        Strangler::proxy('example')->route('edit', 'TRACE', '/items/{id}');
    }

    public function testBuilderExportsAllHttpMethodsAndIndependentActions(): void
    {
        $config = Strangler::proxy('example')->get('GET', '/get')->post('CREATE', '/post')
            ->put('UPDATE', '/put')->delete('DELETE', '/delete')->route('PATCH', 'PATCH', '/patch')->route('HEAD', 'HEAD', '/head')
            ->build()['config'];

        self::assertSame('example', $config['feature'] ?? null);
        self::assertSame([
            'get'    => ['method' => 'GET', 'path' => '/get'],
            'create' => ['method' => 'POST', 'path' => '/post'],
            'update' => ['method' => 'PUT', 'path' => '/put'],
            'delete' => ['method' => 'DELETE', 'path' => '/delete'],
            'patch'  => ['method' => 'PATCH', 'path' => '/patch'],
            'head'   => ['method' => 'HEAD', 'path' => '/head'],
        ], $config['routes'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testUnconfiguredFilterContinuesAndHandledFilterStopsTheChain(): void
    {
        $action = $this->controller->createAction('get');
        $chain = CFilterChain::create($this->controller, $action, [[StranglerFilter::class]]);
        $chain->run();
        self::assertTrue($this->controller->ran);

        $this->controller->ran = false;
        $this->application->shouldEnd = false;
        $filter = Strangler::proxy('example')->get('get', '/get')->build();
        $filter['client'] = $this->client([new Response(200, [], 'handled')]);
        $chain = CFilterChain::create($this->controller, $action, [$filter]);
        ob_start();

        try {
            $chain->run();
            self::assertSame('handled', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertFalse($this->controller->ran);
    }

    public function testMissingRouteDoesNothing(): void
    {
        $proxy = $this->proxy($this->client([]));
        self::assertFalse($proxy->handle($this->controller, [], 'missing'));
        self::assertSame([], $this->history);
    }

    public function testRequiredForwardingDistinguishesMappingRejectionFromAnUpstreamError(): void
    {
        $proxy = $this->proxy($this->client([new Response(422, [], '{"message":"upstream"}')]));
        $config = Strangler::proxy('example')
            ->requireForwarding()
            ->get('get', '/items', configure: static fn (RouteOptions $route) => $route->query(
                static fn (array $query): array|false => isset($query['unsupported']) ? false : $query,
            ))
            ->build()['config'];

        self::assertFalse($proxy->handle($this->controller, $config, 'missing'));
        $_GET = ['unsupported' => 1];
        self::assertSame('{"state":"error","error":"strangler_native_fallback"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame(500, http_response_code());

        $_GET = [];
        self::assertSame('{"message":"upstream"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame(422, http_response_code());
        self::assertCount(1, $this->history);
    }

    #[TestWith([null])]
    #[TestWith(['unsupported://backend.test'])]
    public function testErrorGuardsReturnEvenIfAnApplicationOverrideDoesNotExit(?string $origin): void
    {
        $this->application->shouldEnd = false;
        $this->application->getParams()->add('strangler', $origin === null ? [] : ['base_uri' => $origin]);
        $config = Strangler::proxy('example')->get('get', '/get')->build()['config'];
        $proxy = $this->proxy($this->client([]));
        ob_start();

        try {
            self::assertTrue($proxy->handle($this->controller, $config, 'get'));
            self::assertSame('{"state":"error","error":"strangler_not_configured"}', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame([], $this->history);
    }

    public function testFeatureFlagsDefaultToDisabledAndNormalizeActionNames(): void
    {
        self::assertFalse(StranglerProxy::shouldHandle([], 'get'));
        self::assertFalse(StranglerProxy::shouldHandle(['feature' => ''], 'get'));
        self::assertFalse(StranglerProxy::shouldHandle(['feature' => 'unknown'], 'get'));
        self::assertFalse(StranglerProxy::shouldHandle(['feature' => 'example'], 'get'));
        $config = Strangler::proxy('example')->get('GET', '/get')->build()['config'];
        self::assertTrue(StranglerProxy::shouldHandle($config, 'GET'));
        self::assertFalse(StranglerProxy::shouldHandle($config, 'other'));
        $this->application->getParams()->add('strangler', ['features' => 'invalid']);
        self::assertFalse(StranglerProxy::shouldHandle($config, 'get'));
        $this->application->getParams()->add('strangler', 'invalid');
        self::assertFalse(StranglerProxy::shouldHandle($config, 'get'));
        $this->application->getParams()->remove('strangler');
        self::assertFalse(StranglerProxy::shouldHandle($config, 'get'));
    }

    public function testBypassCanDeclineAndFallsThroughToOtherPayloadFields(): void
    {
        $config = Strangler::proxy('example')->bypassUsing(static fn (): bool => false)
            ->request(reader: static fn (): array => ['second' => false])
            ->request(bypass: static fn (array $payload, string $action): bool => $action === 'get' && array_intersect_key($payload, array_flip(['first', 'second'])) !== [])->build()['config'];
        self::assertTrue(StranglerProxy::shouldBypass($this->controller, $config, 'GET'));
        $config['payloadReader'] = static fn (): array => [];
        self::assertFalse(StranglerProxy::shouldBypass($this->controller, $config, 'get'));
        self::assertFalse(StranglerProxy::shouldBypass($this->controller, [], 'get'));
        self::assertFalse(StranglerProxy::shouldBypass($this->controller, $config, 'unmapped'));
    }

    /** @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $payload
     */
    #[DataProvider('placeholderCases')]
    public function testPlaceholderPrecedenceAndEncoding(array $query, array $payload, string $path, string $expected): void
    {
        $_GET = $query;
        $config = Strangler::proxy('example')->request(reader: static fn (): array => $payload)
            ->put('update', $path)->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'update'));
        self::assertSame($expected, $this->history[0]['request']->getUri()->getPath());
    }

    /** @return list<array{array<array-key, mixed>, array<array-key, mixed>, string, string}> */
    public static function placeholderCases(): array
    {
        return [
            [['slug' => 'query', 'SLUG' => 'upper-query'], ['slug' => 'a/b c', 'SLUG' => 'upper-body'], '/{slug}', '/a%2Fb%20c'],
            [['slug' => 'query', 'SLUG' => 'upper-query'], ['SLUG' => 'upper/body'], '/{slug}', '/upper%2Fbody'],
            [['slug' => 'query', 'SLUG' => 'upper-query'], [], '/{slug}', '/upper-query'],
            [['SLUG' => 'upper/query'], [], '/{slug}', '/upper%2Fquery'],
            [[], ['slug' => 0], '/{slug}', '/0'],
            [[], ['slug' => true], '/{slug}', '/1'],
            [['id' => 42], [], '/{id}', '/42'],
            [['id' => ''], ['ID' => 'body'], '/{id}', '/body'],
            [['id' => []], ['id' => 'fallback'], '/{id}', '/fallback'],
            [[], ['ID' => false, 'id' => 'fallback'], '/{id}', '/fallback'],
            [['id' => 'ignored'], ['slug' => 'correct'], '/{slug}', '/correct'],
        ];
    }

    /** @param array<array-key, mixed> $expected */
    #[DataProvider('payloadCases')]
    public function testJsonObjectsListsAndInvalidPayloads(string $body, array $expected): void
    {
        $this->request->body = $body;
        $config = Strangler::proxy('example')->post('create', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(201)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));
        self::assertSame($expected, json_decode((string) $this->history[0]['request']->getBody(), true));
    }

    /** @return list<array{string, array<array-key, mixed>}> */
    public static function payloadCases(): array
    {
        return [['["one","two"]', ['one', 'two']], ['', []], ['{}', []], [" \t\r\n ", []]];
    }

    #[DataProvider('httpMethods')]
    public function testMethodsQueryAndPayloadPolicy(string $method, bool $hasBody): void
    {
        $_GET = ['r' => 'legacy/action', 'q' => 'a b', '_method' => 'DELETE'];
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
        $_SERVER['HTTP_X_STRANGLER'] = 'spoof';
        $_SERVER['HTTP_X_USER_ID'] = 'spoof';
        $_SERVER['HTTP_X_STRANGLER_LOCALE'] = 'spoof';
        $_SERVER['HTTP_X_CUSTOM_HEADER'] = 'custom';
        $_SERVER['HTTP_X_INVALID'] = [];
        $this->request->body = '{"value":42}';
        $proxy = $this->proxy($this->client([new Response(200)]));
        $config = ['routes' => ['get' => ['method' => strtolower($method), 'path' => '/get']]];
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'GET'));
        $request = $this->history[0]['request'];
        self::assertSame($method, $request->getMethod());
        self::assertSame('q=a%20b&_method=DELETE', $request->getUri()->getQuery());
        self::assertSame($method === 'POST' ? 'POST' : '', $request->getHeaderLine('X-Http-Method-Override'));
        self::assertSame($hasBody ? '{"value":42}' : '', (string) $request->getBody());
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertFalse($request->hasHeader('X-Custom-Header'));
        self::assertFalse($request->hasHeader('X-Invalid'));
        self::assertSame('backend.test', $request->getHeaderLine('Host'));
        self::assertSame('7', $request->getHeaderLine('X-User-Id'));
        self::assertSame('1', $request->getHeaderLine('X-Strangler'));
        self::assertSame('ru', $request->getHeaderLine('X-Strangler-Locale'));
        $options = $this->history[0]['options'];
        self::assertSame(10.0, $options['timeout']);
        self::assertSame(3.0, $options['connect_timeout']);
        self::assertTrue($options['verify']);
        self::assertFalse($options['http_errors']);
        self::assertFalse($options['allow_redirects']);
    }

    /** @return list<array{string, bool}> */
    public static function httpMethods(): array
    {
        return [['GET', false], ['HEAD', false], ['POST', true], ['PUT', true], ['PATCH', true], ['DELETE', true]];
    }

    public function testExplicitSettingsAndInvalidTimeoutFallbacks(): void
    {
        $this->application->getParams()->add('strangler', [
            'base_uri'   => 'https://backend.test', 'timeout' => '2.5', 'connect_timeout' => 0,
            'verify_ssl' => true, 'allow_redirects' => 1,
        ]);
        $config = Strangler::proxy('example')->get('get', '/get')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame(2.5, $this->history[0]['options']['timeout']);
        self::assertSame(3.0, $this->history[0]['options']['connect_timeout']);
        self::assertTrue($this->history[0]['options']['verify']);
        self::assertFalse($this->history[0]['options']['allow_redirects']);
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'https://backend.test', 'timeout' => [], 'connect_timeout' => 'invalid',
        ]);
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame(10.0, $this->history[1]['options']['timeout']);
        self::assertSame(3.0, $this->history[1]['options']['connect_timeout']);
    }

    #[DataProvider('invalidOrigins')]
    public function testBackendMustBeAnHttpOrigin(string $origin): void
    {
        $this->application->getParams()->add('strangler', ['base_uri' => $origin]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([]));
        self::assertSame('{"state":"error","error":"strangler_not_configured"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame(500, http_response_code());
        self::assertSame([], $this->history);
    }

    /** @return list<array{string}> */
    public static function invalidOrigins(): array
    {
        return [
            [''], ['http://'], ['https://backend.test:99999'], ['//backend.test'],
            ['ftp://backend.test'], ['https://bad host.test'],
            ['https://backend.test/api'], ['https://backend.test//'],
            ['https://user@backend.test'], ['https://user:secret@backend.test'],
            ['https://backend.test?target=other'], ['https://backend.test#fragment'],
            ['https://backend.test?'], ['https://backend.test#'],
        ];
    }

    #[DataProvider('validOrigins')]
    public function testBackendOriginKeepsItsSchemeHostAndPort(string $origin, string $expected): void
    {
        $this->application->getParams()->add('strangler', ['base_uri' => $origin]);
        $config = Strangler::proxy('example')->get('get', '/v2/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame($expected, (string) $this->history[0]['request']->getUri());
    }

    /** @return list<array{string, string}> */
    public static function validOrigins(): array
    {
        return [
            ['http://backend.test:8080', 'http://backend.test:8080/v2/items'],
            ['  https://backend.test/  ', 'https://backend.test/v2/items'],
            ['http://[::1]:8080/', 'http://[::1]:8080/v2/items'],
        ];
    }

    #[DataProvider('nonLocalRoutes')]
    public function testBuilderRejectsRoutesOutsideTheBackend(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        Strangler::proxy('example')->get('get', $path);
    }

    #[DataProvider('nonLocalRoutes')]
    public function testRawConfigurationCannotOverrideTheBackendOrigin(string $path): void
    {
        $config = ['routes' => ['get' => ['method' => 'GET', 'path' => $path]]];
        $proxy = $this->proxy($this->client([]));
        self::assertSame('{"state":"error","error":"strangler_route_parameter_missing"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame(400, http_response_code());
        self::assertSame([], $this->history);
    }

    /** @return list<array{string}> */
    public static function nonLocalRoutes(): array
    {
        return [['items'], ['https://other.test/items'], ['//other.test/items']];
    }

    #[DataProvider('dotSegments')]
    public function testPayloadPlaceholdersCannotNavigateToAnotherResource(string $value): void
    {
        $config = Strangler::proxy('example')->request(reader: static fn (): array => ['slug' => $value])
            ->delete('delete', '/items/{slug}')->build()['config'];
        $proxy = $this->proxy($this->client([]));
        self::assertSame('{"state":"error","error":"strangler_route_parameter_missing"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'delete')));
        self::assertSame(400, http_response_code());
        self::assertSame([], $this->history);
    }

    /** @return list<array{string}> */
    public static function dotSegments(): array
    {
        return [['.'], ['..']];
    }

    public function testRedirectResponseNeverReplaysTrustedHeadersToAnotherOrigin(): void
    {
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'https://backend.test', 'allow_redirects' => true,
            'headers'  => ['X-Strangler-Token' => 'server-secret'],
        ]);
        $config = Strangler::proxy('example')->post('create', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([
            new Response(302, ['Location' => 'https://other.test/items'], 'redirect'),
            new Response(200, [], 'should not be reached'),
        ]));
        self::assertSame('redirect', $this->capture(fn () => $proxy->handle($this->controller, $config, 'create')));
        self::assertSame(302, http_response_code());
        self::assertCount(1, $this->history);
        self::assertSame('POST', $this->history[0]['request']->getMethod());
        self::assertSame('backend.test', $this->history[0]['request']->getUri()->getHost());
    }

    public function testGuestIdentityAndInvalidBackendSettings(): void
    {
        $user = $this->application->getUser();
        self::assertInstanceOf(User::class, $user);
        $user->identifier = null;
        $config = Strangler::proxy('example')->get('get', '/get')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame('', $this->history[0]['request']->getHeaderLine('X-User-Id'));
        $this->application->getParams()->add('strangler', ['base_uri' => []]);
        self::assertSame('{"state":"error","error":"strangler_not_configured"}', $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
    }

    public function testWebApplicationIsRequired(): void
    {
        Yii::setApplication(null);
        $logger = Yii::getLogger();
        self::assertInstanceOf(\CLogger::class, $logger);
        $logger->flush(false);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Strangler requires a Yii web application.');
        StranglerProxy::application();
    }

    #[DataProvider('loggingCases')]
    public function testLoggingPolicyAndRoundedTiming(bool $logRequests): void
    {
        $this->assertLogging(false, $logRequests);
    }

    #[RunInSeparateProcess]
    public function testDebugLoggingAndRoundedTiming(): void
    {
        $this->assertLogging(true, false, 1.0014, 1001);
        $this->assertLogging(true, true, 1.0016, 1002);
    }

    private function assertLogging(bool $debug, bool $logRequests, float $elapsed = 1.0016, int $expectedMs = 1002): void
    {
        $logger = Yii::getLogger();
        self::assertInstanceOf(\CLogger::class, $logger);
        $logger->flush(false);
        $this->application->getParams()->add('strangler', ['base_uri' => 'https://backend.test', 'log_requests' => $logRequests]);
        $times = [100.0, 100.0 + $elapsed];
        $headers = [];
        $emitter = new ResponseEmitter(static function (string $header, bool $replace) use (&$headers): void {
            $headers[] = [$header, $replace];
        });
        $proxy = $this->proxy($this->client([new Response(201, [], 'body')]), $emitter,
            static function () use (&$times): float {
                return array_shift($times) ?? throw new RuntimeException('clock exhausted');
            });
        $config = Strangler::proxy('example')->get('GET', '/get')->build()['config'];
        self::assertSame('body', $this->capture(fn () => $proxy->handle($this->controller, $config, 'GET')));
        $logs = $logger->getLogs('info', 'strangler');
        if ($debug || $logRequests) {
            self::assertCount(1, $logs);
            self::assertIsArray($logs[0]);
            self::assertSame('Strangler attempt | feature: example | action: get | method: GET | path: /get | reason: forwarded | selected: true | upstream_status: 201 | client_status: 201 | time_ms: '.$expectedMs.' | request_id: ', $logs[0][0]);
        } else {
            self::assertSame([], $logs);
        }
        self::assertSame($debug ? [['X-Strangler: 1', true], ['X-Strangler-Time: '.$expectedMs, true]] : [['X-Strangler: 1', true]], $headers);
    }

    #[RunInSeparateProcess]
    public function testPayloadBypassKeepsTheOriginalActionAndNeverCallsTheBackend(): void
    {
        $filter = Strangler::proxy('example')->get('get', '/items')
            ->request(reader: static fn (): array => ['legacy_only' => true])
            ->request(bypass: static fn (array $payload, string $action): bool => $action === 'get' && array_intersect_key($payload, array_flip(['legacy_only'])) !== [])->build();
        $filter['client'] = $this->client([]);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$filter]);
        $chain->run();
        self::assertTrue($this->controller->ran);
        self::assertSame([], $this->history);
    }

    public function testBadRequestGuardsReturnWithoutSendingEvenWhenYiiEndDoesNotExit(): void
    {
        $this->application->shouldEnd = false;
        $proxy = $this->proxy($this->client([]));
        foreach ([['invalid', '/items', 'strangler_invalid_payload'], ['{}', '/items/{id}', 'strangler_route_parameter_missing']] as [$body, $path, $error]) {
            $this->request->body = $body;
            $config = Strangler::proxy('example')->post('create', $path)->build()['config'];
            ob_start();

            try {
                self::assertTrue($proxy->handle($this->controller, $config, 'create'));
                self::assertSame('{"state":"error","error":"'.$error.'"}', ob_get_contents());
            } finally {
                ob_end_clean();
            }
        }
        self::assertSame([], $this->history);
    }

    #[RunInSeparateProcess]
    #[DataProvider('filterErrorCases')]
    public function testFailedForwardingNeverExecutesTheLegacyActionEvenIfYiiEndReturns(string $kind, int $status, string $error): void
    {
        $this->application->shouldEnd = false;
        $builder = Strangler::proxy('example')->get('get', $kind === 'route' ? '/items/{id}' : '/items');
        if ($kind === 'payload') {
            $this->request->body = 'invalid';
        }

        if ($kind === 'backend') {
            $this->application->getParams()->add('strangler', ['features' => ['example' => true]]);
        }
        $filter = $builder->build();
        $responses = $kind === 'transport'
            ? [new ConnectException('offline', new HttpRequest('GET', '/items'))]
            : [];
        $filter['client'] = $this->client($responses);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$filter]);
        ob_start();

        try {
            $chain->run();
            self::assertSame('{"state":"error","error":"'.$error.'"}', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        self::assertSame($status, http_response_code());
        self::assertFalse($this->controller->ran);
        self::assertCount($kind === 'transport' ? 1 : 0, $this->history);
    }

    /** @return list<array{string, int, string}> */
    public static function filterErrorCases(): array
    {
        return [
            ['payload', 400, 'strangler_invalid_payload'],
            ['route', 400, 'strangler_route_parameter_missing'],
            ['backend', 500, 'strangler_not_configured'],
            ['transport', 503, 'service_temporarily_unavailable'],
        ];
    }

    #[DataProvider('tlsSettingsCases')]
    public function testTlsVerificationAcceptsExplicitBooleanAndCaBundle(mixed $setting, bool|string $expected): void
    {
        $this->application->getParams()->add('strangler', ['base_uri' => 'https://backend.test', 'verify_ssl' => $setting]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame($expected, $this->history[0]['options']['verify']);
    }

    /** @return list<array{mixed, bool|string}> */
    public static function tlsSettingsCases(): array
    {
        return [[true, true], [false, false], ['/etc/custom-ca.pem', '/etc/custom-ca.pem']];
    }

    #[DataProvider('invalidTlsSettingsCases')]
    public function testInvalidTlsSettingsCannotDisableVerification(mixed $setting): void
    {
        $this->application->getParams()->add('strangler', ['base_uri' => 'https://backend.test', 'verify_ssl' => $setting]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([]));
        $this->expectException(InvalidArgumentException::class);
        $proxy->handle($this->controller, $config, 'get');
    }

    /** @return list<array{mixed}> */
    public static function invalidTlsSettingsCases(): array
    {
        return [[''], [[]], [1]];
    }

    #[DataProvider('invalidRouteConfigurations')]
    public function testEmptyBuilderRoutesAreRejected(string $action, string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        Strangler::proxy('example')->get($action, $path);
    }

    /** @return list<array{string, string}> */
    public static function invalidRouteConfigurations(): array
    {
        return [['', '/items'], ['get', '']];
    }

    #[DataProvider('invalidTimeoutCases')]
    public function testUnboundedTimeoutSettingsFallBackToFiniteDefaults(mixed $timeout): void
    {
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'https://backend.test', 'timeout' => $timeout, 'connect_timeout' => $timeout,
        ]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame(10.0, $this->history[0]['options']['timeout']);
        self::assertSame(3.0, $this->history[0]['options']['connect_timeout']);
    }

    /** @return list<array{mixed}> */
    public static function invalidTimeoutCases(): array
    {
        return [[0], [-1], ['0'], ['-2.5'], [INF], [NAN], ['1e999'], ['bad'], [[]], [[1]]];
    }

    #[DataProvider('invalidPayloadCases')]
    public function testInvalidJsonIsRejectedWithoutCallingTheBackend(string $body): void
    {
        $this->request->body = $body;
        $config = Strangler::proxy('example')->post('create', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([]));

        self::assertSame('{"state":"error","error":"strangler_invalid_payload"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'create')));
        self::assertSame(400, http_response_code());
        self::assertSame([], $this->history);
    }

    /** @return list<array{string}> */
    public static function invalidPayloadCases(): array
    {
        return [['invalid'], ['null'], ['"scalar"'], ['42'], ['false']];
    }

    #[DataProvider('missingPlaceholderCases')]
    public function testInvalidRouteIdentifiersCannotTargetACollection(mixed $id): void
    {
        $_GET = ['id' => $id];
        $config = Strangler::proxy('example')->delete('delete', '/items/{id}')->build()['config'];
        $proxy = $this->proxy($this->client([]));

        self::assertSame('{"state":"error","error":"strangler_route_parameter_missing"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'delete')));
        self::assertSame(400, http_response_code());
        self::assertSame([], $this->history);
    }

    /** @return list<array{mixed}> */
    public static function missingPlaceholderCases(): array
    {
        return [[null], [''], [[]], [false], ['.'], ['..']];
    }

    public function testOnlyBooleanTrueEnablesAFeature(): void
    {
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        foreach ([false, 'false', 'true', '1', 1, [], null] as $value) {
            $this->application->getParams()->add('strangler', ['features' => ['example' => $value]]);
            self::assertFalse(StranglerProxy::shouldHandle($config, 'get'));
        }
        $this->application->getParams()->add('strangler', ['features' => ['example' => true]]);
        self::assertTrue(StranglerProxy::shouldHandle($config, 'get'));
    }

    public function testDuplicateActionsFailInsteadOfReplacingARoute(): void
    {
        $builder = Strangler::proxy('example')->get('GET', '/items');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate Strangler action: get');
        $builder->post('get', '/other');
    }

    public function testQueryMappingCanSupplyANewRouteParameter(): void
    {
        $_GET = ['legacy_slug' => 'a/b'];
        $mapper = static function (array $query): array {
            return ['slug' => $query['legacy_slug']];
        };
        $config = Strangler::proxy('example')->mapQuery($mapper)->get('get', '/items/{slug}')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame('/items/a%2Fb', $this->history[0]['request']->getUri()->getPath());
        self::assertSame('slug=a%2Fb', $this->history[0]['request']->getUri()->getQuery());
    }

    public function testTransformedQueryAliasesOverrideOriginalParametersIgnoringCase(): void
    {
        $_GET = ['item_id' => 'original', 'slug' => 'original'];
        $mapper = static function (array $query): array {
            return ['ITEM_ID' => 'mapped/id', 'SLUG' => 'mapped/slug'];
        };
        $config = Strangler::proxy('example')->mapQuery($mapper)->get('get', '/items/{item_id}/{SLUG}')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame('/items/mapped%2Fid/mapped%2Fslug', $this->history[0]['request']->getUri()->getPath());
    }

    public function testPayloadReaderProgrammingFailuresAreNotInvalidClientPayloads(): void
    {
        $config = Strangler::proxy('example')->get('get', '/items')
            ->request(reader: static function (): array {
                throw new InvalidArgumentException('Broken application reader');
            })->build()['config'];
        $proxy = $this->proxy($this->client([]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Broken application reader');
        $proxy->handle($this->controller, $config, 'get');
    }

    public function testAdaptedErrorStopsAfterANonTerminatingOutputBoundary(): void
    {
        $application = $this->createMock(\CWebApplication::class);
        $application->expects(self::once())->method('end');
        Yii::setApplication(null);
        Yii::setApplication($application);
        $headers = [];
        $status = null;
        $emitter = new ResponseEmitter(
            static function (string $header, bool $replace) use (&$headers): void {
                $headers[] = $header;
            },
            static function (int $code) use (&$status): void {
                $status = $code;
            },
        );
        $inline = new InlineMapping(['errors' => ['*' => static fn (): Response => new Response(409, ['X-Adapted' => ['yes']], 'adapted error')]], ['action' => 'get', 'query' => [], 'payload' => null]);

        ob_start();

        try {
            $emitter->error(500, 'original_error', $inline);
            $body = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('adapted error', $body);
        self::assertSame(409, $status);
        self::assertSame(['X-Adapted: yes', 'X-Strangler: 1'], $headers);
    }

    #[DataProvider('requestMappingSteps')]
    public function testRequestMappingExceptionsPropagate(string $step): void
    {
        $config = Strangler::proxy('example')
            ->mapQuery(static function (array $query) use ($step): array {
                if ($step === 'query') {
                    throw new InvalidArgumentException('Broken query mapping');
                }

                return $query;
            })
            ->mapPayload(static function (): array {
                throw new InvalidArgumentException('Broken payload mapping');
            })->get('get', '/api/items')->build();
        $proxy = $this->proxy($this->client([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Broken '.$step.' mapping');
        $proxy->handle($this->controller, $config['config'], 'get');
    }

    /** @return iterable<string, array{string}> */
    public static function requestMappingSteps(): iterable
    {
        yield 'query translation' => ['query'];
        yield 'payload translation' => ['payload'];
    }

    public function testOriginalQueryStillSuppliesRoutesAfterQueryMappingWhitelisting(): void
    {
        $_GET = ['ORIGINAL_ID' => 'a/b'];
        $config = Strangler::proxy('example')->mapQuery(static fn (): array => ['page' => 0])->get('get', '/items/{original_id}')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame('/items/a%2Fb', $this->history[0]['request']->getUri()->getPath());
        self::assertSame('page=0', $this->history[0]['request']->getUri()->getQuery());
    }

    public function testRequestHeadersReachTheActualUpstreamRequest(): void
    {
        $_SERVER['HTTP_X_REQUEST_ID'] = 'trace-123';
        $this->application->getParams()->add('strangler', [
            'base_uri' => 'https://backend.test', 'headers' => ['X-Strangler-Token' => 'server-secret'],
        ]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new Response(200)]));
        $this->capture(fn () => $proxy->handle($this->controller, $config, 'get'));
        self::assertSame('trace-123', $this->history[0]['request']->getHeaderLine('X-Request-Id'));
        self::assertSame('server-secret', $this->history[0]['request']->getHeaderLine('X-Strangler-Token'));
    }

    public function testArrayLikeFeatureConfigurationCannotEnableAFeature(): void
    {
        $this->application->getParams()->add('strangler', ['features' => new \ArrayObject(['example' => true])]);
        $config = Strangler::proxy('example')->get('get', '/items')->build()['config'];
        self::assertFalse(StranglerProxy::shouldHandle($config, 'get'));
    }

    #[DataProvider('jsonDepthCases')]
    public function testJsonDepthBoundaryRejectsUnprocessableBodiesBeforeHttp(int $depth, bool $accepted): void
    {
        $this->request->body = str_repeat('[', $depth).'0'.str_repeat(']', $depth);
        $config = Strangler::proxy('example')->post('create', '/items')->build()['config'];
        $proxy = $this->proxy($this->client($accepted ? [new Response(200, [], 'ok')] : []));
        $body = $this->capture(fn () => $proxy->handle($this->controller, $config, 'create'));
        self::assertSame($accepted ? 'ok' : '{"state":"error","error":"strangler_invalid_payload"}', $body);
        self::assertCount($accepted ? 1 : 0, $this->history);
    }

    /** @return list<array{int, bool}> */
    public static function jsonDepthCases(): array
    {
        return [[511, true], [512, false]];
    }

    #[RunInSeparateProcess]
    public function testGeneratedErrorsExposeZeroUpstreamTimeInDebug(): void
    {
        $headers = [];
        $emitter = new ResponseEmitter(static function (string $header) use (&$headers): void {
            $headers[] = $header;
        });
        $config = Strangler::proxy('example')->mapJsonErrors(static fn (mixed $json, ResponseInterface $response): ResponseInterface => $response)
            ->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new ConnectException('offline', new HttpRequest('GET', '/items'))]), $emitter);
        self::assertSame('{"state":"error","error":"service_temporarily_unavailable"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertContains('Content-Type: application/json; charset=utf-8', $headers);
        self::assertContains('X-Strangler-Time: 0', $headers);
        $headers = [];
        $config = Strangler::proxy('example')->mapJsonErrors(static fn (mixed $json, ResponseInterface $response): ResponseInterface => $response)
            ->get('get', '/items/{id}')->build()['config'];
        $proxy = $this->proxy($this->client([]), $emitter);
        self::assertSame('{"state":"error","error":"strangler_route_parameter_missing"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertSame(400, http_response_code());
        self::assertContains('Content-Type: application/json; charset=utf-8', $headers);
        self::assertContains('X-Strangler-Time: 0', $headers);
        self::assertCount(1, $this->history);
    }

    public function testTransportErrorsUseErrorMapping(): void
    {
        $transformed = false;
        $config = Strangler::proxy('example')->mapQuery(static fn (array $query): array => ['page' => $query['start'] ?? 0])
            ->mapPayload(static fn (array $payload): array => ['name' => $payload['NAME'] ?? null])
            ->mapJsonErrors(static function (mixed $json, ResponseInterface $response) use (&$transformed): ResponseInterface {
                $transformed = true;

                return new Response(202, $response->getHeaders(), 'mapped:'.(is_string($json) ? $json : json_encode($json, JSON_THROW_ON_ERROR)));
            })->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([new ConnectException('offline', new HttpRequest('GET', '/items'))]));
        self::assertSame('mapped:{"state":"error","error":"service_temporarily_unavailable"}',
            $this->capture(fn () => $proxy->handle($this->controller, $config, 'get')));
        self::assertTrue($transformed);
        self::assertSame(202, http_response_code());
        self::assertCount(1, $this->history);
    }

    #[RunInSeparateProcess]
    public function testPayloadReaderRunsOnceAcrossBypassAndForwarding(): void
    {
        $reads = 0;
        $filter = Strangler::proxy('example')->get('get', '/items')
            ->request(reader: static function () use (&$reads): array {
                $reads++;

                return ['name' => 'first'];
            })->request(bypass: static fn (array $payload, string $action): bool => $action === 'get' && array_intersect_key($payload, array_flip(['legacy_only'])) !== [])->build();
        $filter['client'] = $this->client([new Response(200, [], 'upstream')]);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$filter]);
        self::assertSame('upstream', $this->capture(static fn () => $chain->run()));
        self::assertSame(1, $reads);
        self::assertFalse($this->controller->ran);
    }

    #[RunInSeparateProcess]
    public function testDeniedPrecedingFilterNeverCallsTheBackend(): void
    {
        $denied = new class extends \CFilter
        {
            protected function preFilter(mixed $filterChain): bool
            {
                return false;
            }
        };
        $filter = Strangler::proxy('example')->get('get', '/items')->build();
        $filter['client'] = $this->client([]);
        $chain = CFilterChain::create($this->controller, $this->controller->createAction('get'), [$denied, $filter]);
        $chain->run();
        self::assertFalse($this->controller->ran);
        self::assertSame([], $this->history);
    }

    /** @return list<array{bool}> */
    public static function loggingCases(): array
    {
        return [[false], [true]];
    }

    /**
     * @param array<string, int> $query
     * @param list<int>          $expected
     * @param list<int>          $pages
     */
    #[DataProvider('completeCollectionQueries')]
    public function testCollectionWindowsPreserveNativeOffsetAndTotal(array $query, array $expected, array $pages): void
    {
        $_GET = $query + ['sort' => ['ID' => 'ASC']];
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['GET' => 20])
            ->get('get', '/items')->build()['config'];
        $responses = array_map($this->collectionPage(...), $pages);
        $body = $this->capture(fn () => $this->proxy($this->client($responses))
            ->handle($this->controller, $config, 'get'));
        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data']);
        self::assertIsArray($json['meta']);

        self::assertSame($expected, array_column($json['data'], 'ID'));
        self::assertSame(45, $json['meta']['totalCount']);
        self::assertCount(count($pages), $this->history);
        foreach ($this->history as $index => $attempt) {
            self::assertSame('backend.test', $attempt['request']->getUri()->getHost());
            self::assertSame('/items', $attempt['request']->getUri()->getPath());
            parse_str($attempt['request']->getUri()->getQuery(), $sent);
            self::assertSame((string) $pages[$index], $sent['page']);
            self::assertSame('20', $sent['per_page']);
            self::assertSame('id', $sent['sort']);
            self::assertArrayNotHasKey('start', $sent);
            self::assertArrayNotHasKey('limit', $sent);
        }
    }

    /** @return list<array{array<string, int>, list<int>, list<int>}> */
    public static function completeCollectionQueries(): array
    {
        return [
            [[], range(1, 45), [1, 2, 3]],
            [['limit' => -1], range(1, 45), [1, 2, 3]],
            [['start' => -1], range(1, 45), [1, 2, 3]],
            [['start' => 23], range(24, 45), [2, 3]],
            [['start' => 23, 'limit' => -1], range(24, 45), [2, 3]],
            [['start' => 100], [], [6]],
            [['start' => 3, 'limit' => 20], range(4, 23), [1, 2]],
            [['start' => 0, 'limit' => 25], range(1, 25), [1, 2]],
            [['start' => 21, 'limit' => 25], range(22, 45), [2, 3]],
            [['start' => -1, 'limit' => 20], range(1, 20), [1]],
            [['start' => 27, 'limit' => 20], range(28, 45), [2, 3]],
            [['start' => 43, 'limit' => 20], [44, 45], [3]],
            [['start' => 101, 'limit' => 20], [], [6]],
        ];
    }

    public function testInvalidNativeCollectionOffsetStaysInYiiBeforeTransport(): void
    {
        $_GET = ['start' => -2];
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])->get('get', '/items')->build()['config'];

        self::assertFalse($this->proxy($this->client([]))->handle($this->controller, $config, 'get'));
        self::assertSame([], $this->history);
    }

    #[DataProvider('malformedCollectionBodies')]
    public function testMalformedCollectionResponsesFailBeforeEmittingRecords(string $body): void
    {
        $config = Strangler::proxy('example')->query(complete: ['get' => 1])
            ->get('get', '/items')->build()['config'];
        $result = $this->capture(fn () => $this->proxy($this->client([new Response(200, [], $body)]))
            ->handle($this->controller, $config, 'get'));

        self::assertSame(502, http_response_code());
        self::assertSame(['state' => 'error', 'error' => 'invalid_upstream_response'],
            json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->history);
    }

    /** @return array<string, array{string}> */
    public static function malformedCollectionBodies(): array
    {
        return [
            'invalid JSON'        => ['invalid JSON'],
            'non-object envelope' => ['[]'],
            'non-list data'       => ['{"data":{}}'],
            'negative total'      => ['{"data":[],"meta":{"current_page":1,"last_page":1,"per_page":1,"total":-1}}'],
        ];
    }

    public function testChangedCollectionTotalsDiscardEarlierPages(): void
    {
        $config = Strangler::proxy('example')->query(complete: ['get' => 1])
            ->get('get', '/items')->build()['config'];
        $responses = array_map(static fn (int $page, int $total): Response => new Response(200, [], json_encode([
            'data' => [['id' => $page]],
            'meta' => ['current_page' => $page, 'last_page' => $total, 'per_page' => 1, 'total' => $total],
        ], JSON_THROW_ON_ERROR)), [1, 2], [2, 3]);
        $result = $this->capture(fn () => $this->proxy($this->client($responses))
            ->handle($this->controller, $config, 'get'));

        self::assertSame(502, http_response_code());
        self::assertSame(['state' => 'error', 'error' => 'invalid_upstream_response'],
            json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(2, $this->history);
    }

    public function testConventionalOffsetWindowKeepsTheBoundedDefault(): void
    {
        $config = Strangler::proxy('example')->uppercase('ID')->get('get', '/items')->build()['config'];
        $client = $this->client(array_map($this->collectionPage(...), [1, 1, 2]));
        foreach ([[[], range(1, 20)], [['start' => 3, 'limit' => 20], range(4, 23)]] as [$query, $expected]) {
            $_GET = $query;
            $body = $this->capture(fn () => $this->proxy($client)->handle($this->controller, $config, 'get'));
            $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($json);
            self::assertIsArray($json['data']);
            self::assertIsArray($json['meta']);
            self::assertSame($expected, array_column($json['data'], 'ID'));
            self::assertSame(45, $json['meta']['totalCount']);
        }
        self::assertCount(3, $this->history);
    }

    public function testCompleteCollectionsKeepExplicitPaginationInOneRequest(): void
    {
        $_GET = ['start' => 20, 'limit' => 20];
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])->get('get', '/items')->build()['config'];
        $body = $this->capture(fn () => $this->proxy($this->client([$this->collectionPage(2)]))
            ->handle($this->controller, $config, 'get'));

        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data']);
        self::assertSame(range(21, 40), array_column($json['data'], 'ID'));
        self::assertCount(1, $this->history);
    }

    #[DataProvider('failedCollectionPages')]
    public function testCompleteCollectionsNeverEmitPartialSuccess(Response|ConnectException $failure, int $status): void
    {
        $attempts = 0;
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])
            ->afterAttempt(static function () use (&$attempts): void {
                $attempts++;
            })
            ->get('get', '/items')->build()['config'];
        $body = $this->capture(fn () => $this->proxy($this->client([$this->collectionPage(1), $failure]))
            ->handle($this->controller, $config, 'get'));

        self::assertSame($status, http_response_code());
        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertArrayNotHasKey('data', $json);
        self::assertSame(2, $attempts);
        self::assertCount(2, $this->history);
        self::assertFalse($this->controller->ran);
    }

    /** @return list<array{Response|ConnectException, int}> */
    public static function failedCollectionPages(): array
    {
        return [
            [new Response(403, [], '{"error":"denied"}'), 403],
            [new Response(200, [], 'invalid json'), 502],
            [new Response(200, [], '{"data":[],"meta":{}}'), 502],
            [new Response(200, [], '{"data":[],"meta":{"current_page":1,"last_page":3,"per_page":20,"total":45}}'), 502],
            [new Response(200, [], '{"data":[],"meta":{"current_page":2,"last_page":3,"per_page":20,"total":45}}'), 502],
            [new Response(200, [], '{"data":[]}'), 502],
            [new ConnectException('offline', new HttpRequest('GET', 'https://backend.test/items')), 503],
        ];
    }

    public function testCompleteCollectionsShareOneTransportDeadline(): void
    {
        $ticks = [0.0, 0.0, 6.0, 11.0, 11.0];
        $clock = static function () use (&$ticks): float {
            return array_shift($ticks) ?? throw new \LogicException('Unexpected clock read.');
        };
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([$this->collectionPage(1)]), clock: $clock);
        $this->application->shouldEnd = false;
        ob_start();

        try {
            self::assertTrue($proxy->handle($this->controller, $config, 'get'));
            $body = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(503, http_response_code());
        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('service_temporarily_unavailable', $json['error']);
        self::assertCount(1, $this->history);
    }

    #[DataProvider('singleCollectionRoutes')]
    public function testCompleteCollectionsDoNotRepeatOtherMethodsOrActions(string $method, string $action): void
    {
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])->route($action, $method, '/items')->build()['config'];
        $this->capture(fn () => $this->proxy($this->client([$this->collectionPage(1)]))
            ->handle($this->controller, $config, $action));

        self::assertCount(1, $this->history);
    }

    /** @return list<array{string, string}> */
    public static function singleCollectionRoutes(): array
    {
        return [['POST', 'get'], ['PUT', 'get'], ['DELETE', 'get'], ['GET', 'view']];
    }

    /**
     * @param array<string, int> $query
     * @param list<int>          $expected
     */
    #[DataProvider('plainCollectionQueries')]
    public function testCompleteCollectionsAcceptPlainListsWithoutPaginationMetadata(array $query, array $expected): void
    {
        $_GET = $query;
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 100])->get('get', '/items')->build()['config'];
        $body = $this->capture(fn () => $this->proxy($this->client([
            new Response(200, [], '{"data":[{"id":1},{"id":2}]}'),
        ]))->handle($this->controller, $config, 'get'));

        $json = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data']);
        self::assertIsArray($json['meta']);
        self::assertSame($expected, array_column($json['data'], 'ID'));
        self::assertSame(2, $json['meta']['totalCount']);
        self::assertCount(1, $this->history);
    }

    /** @return list<array{array<string, int>, list<int>}> */
    public static function plainCollectionQueries(): array
    {
        return [[[], [1, 2]], [['start' => 1], [2]], [['start' => 100], []]];
    }

    #[DataProvider('invalidCompleteCollectionConfiguration')]
    public function testCompleteCollectionsRejectInvalidConfiguration(string $action, int $size): void
    {
        $this->expectException(InvalidArgumentException::class);

        Strangler::proxy('example')->query(complete: [$action => $size]);
    }

    /** @return list<array{string, int}> */
    public static function invalidCompleteCollectionConfiguration(): array
    {
        return [['', 20], ['get', 0], ['get', -1]];
    }

    public function testCompleteCollectionsAcceptUpstreamPageSizesAboveOneHundred(): void
    {
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 101])->get('get', '/items')->build()['config'];
        $this->capture(fn () => $this->proxy($this->client([
            new Response(200, [], '{"data":[]}'),
        ]))->handle($this->controller, $config, 'get'));

        parse_str($this->history[0]['request']->getUri()->getQuery(), $sent);
        self::assertSame('101', $sent['per_page']);
        self::assertCount(1, $this->history);
    }

    #[DataProvider('invalidPlainCollectionLinks')]
    public function testCompleteCollectionsRejectMalformedPlainListLinks(string $links): void
    {
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 100])->get('get', '/items')->build()['config'];
        $body = $this->capture(fn () => $this->proxy($this->client([
            new Response(200, [], '{"data":[],"links":'.$links.'}'),
        ]))->handle($this->controller, $config, 'get'));

        self::assertSame(502, http_response_code());
        self::assertSame([
            'state' => 'error', 'error' => 'invalid_upstream_response',
        ], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->history);
    }

    /** @return list<array{string}> */
    public static function invalidPlainCollectionLinks(): array
    {
        return [['[]'], ['1'], ['"invalid"'], ['{"next":"/items?page=2"}']];
    }

    public function testCompleteCollectionsPreserveAttemptHookFailures(): void
    {
        $failure = new ConnectException('hook failed', new HttpRequest('GET', 'https://backend.test/items'));
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])
            ->afterAttempt(static function () use ($failure): void {
                throw $failure;
            })
            ->get('get', '/items')->build()['config'];
        $proxy = $this->proxy($this->client([$this->collectionPage(1)]));

        try {
            $proxy->handle($this->controller, $config, 'get');
            self::fail('Hook failures must propagate.');
        } catch (ConnectException $exception) {
            self::assertSame($failure, $exception);
            self::assertCount(1, $this->history);
        }
    }

    public function testCompleteCollectionsDoNotCollectANativePostRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $config = Strangler::proxy('example')->uppercase('ID')
            ->query(complete: ['get' => 20])->get('get', '/items')->build()['config'];

        try {
            $this->capture(fn () => $this->proxy($this->client([$this->collectionPage(1)]))
                ->handle($this->controller, $config, 'get'));
            self::assertCount(1, $this->history);
        } finally {
            unset($_SERVER['REQUEST_METHOD']);
        }
    }

    private function collectionPage(int $page, int $status = 200): Response
    {
        $first = ($page - 1) * 20 + 1;
        $ids = $first > 45 ? [] : range($first, min($page * 20, 45));

        return new Response($status, [], json_encode([
            'data'  => array_map(static fn (int $id): array => ['id' => $id], $ids),
            'meta'  => ['current_page' => $page, 'last_page' => 3, 'per_page' => 20, 'total' => 45],
            'links' => ['next' => 'https://untrusted.test/never-follow'],
        ], JSON_THROW_ON_ERROR));
    }

    /** @param (\Closure(): float)|null $clock */
    private function proxy(
        ?ClientInterface $client = null,
        ?ResponseEmitter $emitter = null,
        ?\Closure $clock = null,
    ): StranglerProxy {
        $emitter ??= new ResponseEmitter(static function (string $header, bool $replace): void {});

        return new StranglerProxy($client, $emitter, $clock);
    }

    /**
     * @return callable(callable): callable
     */
    private function historyMiddleware(): callable
    {
        return Middleware::tap(function (RequestInterface $request, array $options): void {
            $this->history[] = ['request' => $request, 'options' => $options];
        });
    }

    /** @param list<Response|ConnectException> $responses */
    private function client(array $responses): Client
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push($this->historyMiddleware());

        return new Client(['handler' => $handler, 'base_uri' => 'https://backend.test',
            'http_errors'            => false, 'allow_redirects' => false]);
    }

    /** @param callable(): mixed $operation */
    private function capture(callable $operation): string
    {
        ob_start();

        try {
            $operation();
            self::fail('The proxy must end the Yii request.');
        } catch (ApplicationEnded) {
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
