<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\IgnoreErrorIntegration;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;

require_once __DIR__ . '/../../../bootstrap.php';

// Ignore message
Toolkit::test(function (): void {
	$integration = new IgnoreErrorIntegration([
		'ignore_message_regex' => [
			'#foo bar#',
		],
	]);

	$event = Event::createEvent();
	$event->setMessage('foo bar');

	$event = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::null($event);
});
