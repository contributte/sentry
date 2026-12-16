<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\IgnoreErrorIntegration;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Tester\Assert;

require_once __DIR__ . '/../../../bootstrap.php';

// Ignore exception
Toolkit::test(function (): void {
	$integration = new IgnoreErrorIntegration([
		'ignore_exception_regex' => [
			'#foo bar#',
		],
	]);

	$event = Event::createEvent();
	$event->setExceptions([new ExceptionDataBag(new RuntimeException('foo bar'))]);

	$event = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::null($event);
});
