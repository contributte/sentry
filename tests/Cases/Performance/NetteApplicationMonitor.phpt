<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Exception\Runtime\PerformanceException;
use Contributte\Sentry\Performance\NetteApplicationMonitor;
use Contributte\Tester\Toolkit;
use Nette\Application\Application;
use Nette\Application\Request;
use Nette\Http\Request as HttpRequest;
use Nette\Http\UrlScript;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

Toolkit::setUp(function (): void {
	SentrySdk::init(ClientBuilder::create(['traces_sample_rate' => 1, 'default_integrations' => false])->getClient());
});

function createMonitor(): NetteApplicationMonitor
{
	return new NetteApplicationMonitor(new HttpRequest(new UrlScript('https://example.com/foo'), method: 'GET'));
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
