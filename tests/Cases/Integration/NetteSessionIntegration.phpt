<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteSessionIntegration;
use Contributte\Tester\Toolkit;
use Nette\DI\Container;
use Nette\Http\Session;
use Nette\Http\SessionSection;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;
use Tests\Fixtures\ServiceContainer;

require_once __DIR__ . '/../../bootstrap.php';

function createContainer(?Session $session): Container
{
	return new ServiceContainer([
		'Session' => $session,
	]);
}

function createSession(bool $started = true): Session
{
	$_SESSION['__NF']['DATA'] = [
		'cart' => ['items' => 3],
		'Nette.Http.UserStorage/' => ['identity' => 'secret'],
	];

	$sections = [];

	foreach ($_SESSION['__NF']['DATA'] as $name => $data) {
		$section = Mockery::mock(SessionSection::class);
		$section->shouldReceive('getIterator')->andReturn(new ArrayIterator($data));
		$sections[$name] = $section;
	}

	$session = Mockery::mock(Session::class);
	$session->shouldReceive('isStarted')->andReturn($started);
	$session->shouldReceive('getSection')->andReturnUsing(fn (string $name): SessionSection => $sections[$name]);
	$session->shouldReceive('getName')->andReturn('PHPSESSID');
	$session->shouldReceive('getId')->andReturn('secret-session-id');

	return $session;
}

function process(NetteSessionIntegration $integration): Event
{
	$event = $integration->setup(Mockery::mock(ClientInterface::class), Event::createEvent(), EventHint::fromArray([]));
	Assert::type(Event::class, $event);

	return $event;
}

// Only section names are sent by default
Toolkit::test(function (): void {
	$event = process(new NetteSessionIntegration(createContainer(createSession())));

	$breadcrumbs = $event->getBreadcrumbs();
	Assert::count(1, $breadcrumbs);
	Assert::same('nette_session', $breadcrumbs[0]->getCategory());
	Assert::same(Breadcrumb::LEVEL_INFO, $breadcrumbs[0]->getLevel());
	Assert::same(['sections' => ['cart', 'Nette.Http.UserStorage/']], $breadcrumbs[0]->getMetadata());
	Assert::same([], $event->getTags());
});

// Session data
Toolkit::test(function (): void {
	$event = process(new NetteSessionIntegration(createContainer(createSession()), sendData: true));

	Assert::same([
		'cart' => ['items' => 3],
		'Nette.Http.UserStorage/' => ['identity' => 'secret'],
	], $event->getBreadcrumbs()[0]->getMetadata());
});

// Session ID is never sent in CLI
Toolkit::test(function (): void {
	$event = process(new NetteSessionIntegration(createContainer(createSession()), sendId: true));

	Assert::same([], $event->getTags());
});

// Existing breadcrumbs are kept
Toolkit::test(function (): void {
	$event = Event::createEvent();
	$event->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'foo')]);

	$event = (new NetteSessionIntegration(createContainer(createSession())))
		->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));

	Assert::count(2, $event?->getBreadcrumbs());
});

// Closed session
Toolkit::test(function (): void {
	$event = process(new NetteSessionIntegration(createContainer(createSession(false))));

	Assert::same([], $event->getBreadcrumbs());
});

// No session
Toolkit::test(function (): void {
	$event = process(new NetteSessionIntegration(createContainer(null)));

	Assert::same([], $event->getBreadcrumbs());
});
