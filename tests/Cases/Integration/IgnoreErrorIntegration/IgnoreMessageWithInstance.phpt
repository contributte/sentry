<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\IgnoreErrorIntegration;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionDataBag;
use Tester\Assert;
use Tests\Fixtures\BadException;
use Tests\Fixtures\GoodException;

require_once __DIR__ . '/../../../bootstrap.php';

function createIntegration(): IgnoreErrorIntegration
{
	$options = ['ignore_exception_instance' => [GoodException::class]];

	Assert::error(
		static fn () => new IgnoreErrorIntegration($options),
		E_USER_DEPRECATED,
		'Option "ignore_exception_instance" of IgnoreErrorIntegration is deprecated, use Sentry option "ignore_exceptions" instead (it ignores subclasses and previous exceptions as well)'
	);

	return @new IgnoreErrorIntegration($options); // deprecated option
}

// not matched exception and matched event
Toolkit::test(function (): void {
	$integration = createIntegration();

	$event = Event::createEvent();
	$event->setMessage('foo bar');
	$event->setExceptions([new ExceptionDataBag(new GoodException('bar foo'))]);

	$event = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::null($event);
});

Toolkit::test(function (): void {
	$integration = createIntegration();

	$event = Event::createEvent();
	$event->setMessage('foo bar');
	$event->setExceptions([new ExceptionDataBag(new BadException('bar foo'))]);

	$event = $integration->setup(Mockery::mock(ClientInterface::class), $event, EventHint::fromArray([]));
	Assert::notNull($event);
});
