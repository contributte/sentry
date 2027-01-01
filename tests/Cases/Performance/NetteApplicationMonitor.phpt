<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Exception\Runtime\PerformanceException;
use Contributte\Sentry\Performance\NetteApplicationMonitor;
use Contributte\Tester\Toolkit;
use Nette\Application\Application;
use Nette\Application\IPresenter;
use Nette\Application\IPresenterFactory;
use Nette\Application\Request;
use Nette\Application\Responses\ForwardResponse;
use Nette\Application\Responses\TextResponse;
use Nette\Application\Routers\SimpleRouter;
use Nette\Http\IResponse;
use Nette\Http\Request as HttpRequest;
use Nette\Http\Response as HttpResponse;
use Nette\Http\UrlScript;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Tester\Assert;
use Tests\Fixtures\DummyTransport;

require_once __DIR__ . '/../../bootstrap.php';

Toolkit::setUp(function (): void {
	SentrySdk::init(ClientBuilder::create(['traces_sample_rate' => 1, 'default_integrations' => false])->getClient());
});

/**
 * @param array<string, string> $headers
 */
function createMonitor(array $headers = []): NetteApplicationMonitor
{
	return new NetteApplicationMonitor(new HttpRequest(new UrlScript('https://example.com/foo'), headers: $headers, method: 'GET'));
}

function createApplication(): Application
{
	$reflection = new ReflectionClass(Application::class);

	return $reflection->newInstanceWithoutConstructor();
}

// Transaction lifecycle
Toolkit::test(function (): void {
	$monitor = createMonitor();
	$monitor->onRequest(createApplication(), new Request('Front:Home', 'GET', ['action' => 'default']));

	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::notNull($transaction);
	Assert::same('Front:Home default ', $transaction->getName());
	Assert::same('nette.request', $transaction->getOp());
	Assert::same('GET', $transaction->getTags()['http.method']);
	Assert::same('https://example.com/foo', $transaction->getTags()['http.url']);
	Assert::null($transaction->getEndTimestamp());

	$monitor->onShutdown();
	Assert::notNull($transaction->getEndTimestamp());
});

// Transaction name, parameters may be missing or arrays (e.g. ?do[]=foo)
$parametersByName = [
	['Front:Home detail comments-delete', ['action' => 'detail', 'do' => 'comments-delete']],
	['Front:Home unknown delete', ['do' => 'delete']],
	['Front:Home unknown ', []],
	['Front:Home detail ', ['action' => 'detail', 'do' => ['foo']]],
	['Front:Home unknown delete', ['action' => ['foo'], 'do' => 'delete']],
	['Front:Home unknown ', ['action' => ['foo'], 'do' => ['foo']]],
];

foreach ($parametersByName as [$name, $parameters]) {
	Toolkit::test(function () use ($name, $parameters): void {
		createMonitor()->onRequest(createApplication(), new Request('Front:Home', 'GET', $parameters));

		Assert::same($name, SentrySdk::getIsolationScope()->getTransaction()?->getName());
	});
}

// Incoming trace is continued (sentry-trace and baggage headers)
Toolkit::test(function (): void {
	$monitor = createMonitor([
		'sentry-trace' => '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
		'baggage' => 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-release=1.0.0,sentry-sample_rate=1,sentry-sampled=true',
	]);
	$monitor->onRequest(createApplication(), new Request('Front:Home', 'GET'));

	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::notNull($transaction);
	Assert::same('566e3688a61d4bc888951642d6f14a19', (string) $transaction->getTraceId());
	Assert::same('566e3688a61d4bc8', (string) $transaction->getParentSpanId());
	Assert::same('1.0.0', $transaction->getMetadata()->getDynamicSamplingContext()?->get('release'));

	$propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
	Assert::same('566e3688a61d4bc888951642d6f14a19', (string) $propagationContext->getTraceId());
	Assert::same('1.0.0', $propagationContext->getDynamicSamplingContext()?->get('release'));
});

// Transaction already started
Toolkit::test(function (): void {
	$monitor = createMonitor();
	$monitor->onRequest(createApplication(), new Request('Front:Home', 'GET'));

	Assert::exception(
		static fn () => $monitor->onRequest(createApplication(), new Request('Front:Home', 'GET')),
		PerformanceException::class,
		'Transaction already started'
	);
});

// Forward request is skipped
Toolkit::test(function (): void {
	createMonitor()->onRequest(createApplication(), new Request('Front:Home', 'FORWARD'));

	Assert::null(SentrySdk::getIsolationScope()->getTransaction());
});

// Shutdown without transaction
Toolkit::test(function (): void {
	Assert::noError(static fn () => createMonitor()->onShutdown());
});

// Hooks
Toolkit::test(function (): void {
	$application = createApplication();
	$monitor = createMonitor();
	$monitor->hook($application, 'onRequest');
	$monitor->hook($application, 'onShutdown');

	Assert::count(1, $application->onRequest);
	Assert::count(1, $application->onShutdown);

	$application->onRequest[0]($application, new Request('Front:Home', 'GET'));
	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::notNull($transaction);

	$application->onShutdown[0]($application);
	Assert::notNull($transaction->getEndTimestamp());

	Assert::exception(static fn () => $monitor->hook($application, 'onFoo'), LogicalException::class, 'Unknown hook');
});

/**
 * @return array{NetteApplicationMonitor, DummyTransport}
 */
function createMonitorWithResponse(int $code): array
{
	$transport = new DummyTransport();
	SentrySdk::init(ClientBuilder::create([
		'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
		'traces_sample_rate' => 1,
		'default_integrations' => false,
	])->setTransport($transport)->getClient());

	$response = Mockery::mock(IResponse::class);
	$response->shouldReceive('getCode')->andReturn($code);

	return [new NetteApplicationMonitor(new HttpRequest(new UrlScript('https://example.com/foo')), $response), $transport];
}

// Response status code is set, so the SDK sends successful transaction
Toolkit::test(function (): void {
	[$monitor, $transport] = createMonitorWithResponse(200);
	$monitor->onRequest(createApplication(), new Request('Front:Home', 'GET'));
	$monitor->onShutdown();

	Assert::count(1, $transport->events);
	Assert::same(200, $transport->events[0]->getContexts()['trace']['data']['http.response.status_code']);
});

// Transaction with ignored status code (trace_ignore_status_codes) is discarded
Toolkit::test(function (): void {
	[$monitor, $transport] = createMonitorWithResponse(404);
	$monitor->onRequest(createApplication(), new Request('Front:Error', 'GET'));
	$monitor->onShutdown();

	Assert::same(404, SentrySdk::getIsolationScope()->getTransaction()?->getData()['http.response.status_code']);
	Assert::count(0, $transport->events);
});

// URL and parameters are filtered (data_collection.url_query_params)
Toolkit::test(function (): void {
	$monitor = new NetteApplicationMonitor(new HttpRequest(new UrlScript('https://user:pass@example.com/sign?token=secret&page=2')));
	$monitor->onRequest(createApplication(), new Request('Front:Sign', 'GET', ['action' => 'reset', 'token' => 'secret']));

	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::notNull($transaction);
	Assert::same('https://[Filtered]:[Filtered]@example.com/sign?token=[Filtered]&page=2', $transaction->getTags()['http.url']);
	Assert::same(['action' => 'reset', 'token' => '[Filtered]'], $transaction->getData()['http.parameters']);
});

// Parameters are not collected
Toolkit::test(function (): void {
	SentrySdk::init(ClientBuilder::create([
		'traces_sample_rate' => 1,
		'default_integrations' => false,
		'data_collection' => ['url_query_params' => ['mode' => 'off']],
	])->getClient());

	createMonitor()->onRequest(createApplication(), new Request('Front:Home', 'GET', ['action' => 'default']));

	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::notNull($transaction);
	Assert::false(isset($transaction->getData()['http.parameters']));
	Assert::same('https://example.com/foo', $transaction->getTags()['http.url']);
});

// Requests forwarded with any method (e.g. by Presenter::restoreRequest()) are parts of the running transaction
Toolkit::test(function (): void {
	$forwarded = new Request('Front:Order', 'POST', flags: [Request::RESTORED => true]);
	$signPresenter = Mockery::mock(IPresenter::class);
	$signPresenter->shouldReceive('run')->andReturn(new ForwardResponse($forwarded));
	$presenter = Mockery::mock(IPresenter::class);
	$presenter->shouldReceive('run')->andReturn(new TextResponse(''));
	$presenterFactory = Mockery::mock(IPresenterFactory::class);
	$presenterFactory->shouldReceive('createPresenter')->with('Front:Sign')->andReturn($signPresenter);
	$presenterFactory->shouldReceive('createPresenter')->andReturn($presenter);

	$application = new Application(
		$presenterFactory,
		new SimpleRouter(),
		new HttpRequest(new UrlScript('https://example.com/')),
		new HttpResponse()
	);
	$monitor = createMonitor();
	$monitor->hook($application, 'onRequest');
	$application->processRequest(new Request('Front:Sign', 'POST', ['action' => 'in']));

	Assert::count(2, $application->getRequests());
	$transaction = SentrySdk::getIsolationScope()->getTransaction();
	Assert::same('Front:Sign in ', $transaction?->getName());

	// Another request in a long-running process
	$monitor->onShutdown();
	$application->processRequest(new Request('Front:Home', 'GET'));
	Assert::notSame($transaction, SentrySdk::getIsolationScope()->getTransaction());
	Assert::same('Front:Home unknown ', SentrySdk::getIsolationScope()->getTransaction()?->getName());
});
