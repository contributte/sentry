<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteApplicationIntegration;
use Contributte\Tester\Toolkit;
use Nette\Application\Application;
use Nette\Application\Request;
use Sentry\Breadcrumb;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;
use Tests\Fixtures\ServiceContainer;

require_once __DIR__ . '/../../bootstrap.php';

/**
 * @param Request[] $requests
 */
function createApplication(array $requests): Application
{
	$application = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty(Application::class, 'requests'))->setValue($application, $requests);

	return $application;
}

/**
 * @param array<string, mixed> $clientOptions
 * @return Breadcrumb[]
 */
function processApplication(?Application $application, array $clientOptions = []): array
{
	$client = ClientBuilder::create($clientOptions + ['default_integrations' => false])->getClient();
	$container = new ServiceContainer(['application' => $application]);

	$event = (new NetteApplicationIntegration($container))->setup($client, Event::createEvent(), EventHint::fromArray([]));
	Assert::type(Event::class, $event);

	return $event->getBreadcrumbs();
}

// Application requests
Toolkit::test(function (): void {
	$breadcrumbs = processApplication(createApplication([
		new Request('Front:Home', 'GET', ['action' => 'default']),
		new Request('Front:Error', 'FORWARD', ['action' => 'default'], flags: ['restored' => true]),
		new Request('Front:Sign', 'POST', [], flags: ['varying' => true]),
	]));

	Assert::count(3, $breadcrumbs);
	Assert::same('nette_application_request', $breadcrumbs[0]->getCategory());
	Assert::same('Nette Application Request #1', $breadcrumbs[0]->getMessage());
	Assert::same([
		'method' => 'GET',
		'presenter' => 'Front:Home',
		'params' => ['action' => 'default'],
	], $breadcrumbs[0]->getMetadata());
	Assert::same('restored', $breadcrumbs[1]->getMetadata()['flag']);
	Assert::same('Nette Application Request #3', $breadcrumbs[2]->getMessage());
	Assert::same('varying', $breadcrumbs[2]->getMetadata()['flag']);
});

// Sensitive parameters are filtered (data_collection.url_query_params)
Toolkit::test(function (): void {
	$breadcrumbs = processApplication(createApplication([
		new Request('Front:Sign', 'GET', ['action' => 'reset', 'token' => 'secret', 'nested' => ['password' => 'pw', 'id' => 1]]),
	]));

	Assert::same([
		'action' => 'reset',
		'token' => '[Filtered]',
		'nested' => ['password' => '[Filtered]', 'id' => 1],
	], $breadcrumbs[0]->getMetadata()['params']);
});

// Custom filtered parameters
Toolkit::test(function (): void {
	$breadcrumbs = processApplication(createApplication([
		new Request('Front:Home', 'GET', ['action' => 'default', 'email' => 'john@example.com']),
	]), ['data_collection' => ['url_query_params' => ['mode' => 'denyList', 'terms' => ['email']]]]);

	Assert::same(['action' => 'default', 'email' => '[Filtered]'], $breadcrumbs[0]->getMetadata()['params']);
});

// Parameters are not collected
Toolkit::test(function (): void {
	$breadcrumbs = processApplication(createApplication([
		new Request('Front:Home', 'GET', ['action' => 'default']),
	]), ['data_collection' => ['url_query_params' => ['mode' => 'off']]]);

	Assert::same(['method' => 'GET', 'presenter' => 'Front:Home'], $breadcrumbs[0]->getMetadata());
});

// No application
Toolkit::test(function (): void {
	Assert::same([], processApplication(null));
});
