<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\IgnoreErrorIntegration;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Tester\Assert;

require_once __DIR__ . '/../../../bootstrap.php';

// not matched exception and event
Toolkit::test(function (): void {
	$integration = new IgnoreErrorIntegration([
		'ignore_exception_regex' => [
			'#foo bar#',
		],
		'ignore_message_regex' => [
			'#foo bar#',
		],
	]);

	$event = Event::createEvent();
	$event->setExceptions([new ExceptionDataBag(new RuntimeException('bar foo'))]);
	$event->setMessage('bar foo');

	$newEvent = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::equal($event, $newEvent);
});

// not matched exception and no event message
Toolkit::test(function (): void {
	$integration = new IgnoreErrorIntegration([
		'ignore_exception_regex' => [
			'#foo bar#',
		],
		'ignore_message_regex' => [
			'#foo bar#',
		],
	]);

	$event = Event::createEvent();
	$event->setExceptions([new ExceptionDataBag(new RuntimeException('bar foo'))]);

	$newEvent = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::equal($event, $newEvent);
});
