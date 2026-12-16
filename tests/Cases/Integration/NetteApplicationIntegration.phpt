<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteApplicationIntegration;
use Contributte\Tester\Toolkit;
use Nette\Application\Application;
use Nette\Application\Request;
use Nette\DI\Container;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

function processApplication(?Application $application): Event
{
	$container = Mockery::mock(Container::class);
	$container->shouldReceive('getByType')
		->with(Application::class, false)
		->andReturn($application);

	$event = (new NetteApplicationIntegration($container))
		->setup(Mockery::mock(ClientInterface::class), Event::createEvent(), EventHint::fromArray([]));
	Assert::type(Event::class, $event);

	return $event;
}

// Application requests
Toolkit::test(function (): void {
	$application = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
	(new ReflectionProperty(Application::class, 'requests'))->setValue($application, [
		new Request('Front:Home', 'GET', ['action' => 'default']),
		new Request('Front:Error', 'FORWARD', ['action' => 'default'], flags: ['restored' => true]),
		new Request('Front:Sign', 'POST', [], flags: ['varying' => true]),
	]);

	$breadcrumbs = processApplication($application)->getBreadcrumbs();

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

// No application
Toolkit::test(function (): void {
	Assert::same([], processApplication(null)->getBreadcrumbs());
});
