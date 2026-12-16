<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\ExtraIntegration;
use Contributte\Sentry\Sentry;
use Contributte\Tester\Toolkit;
use Sentry\Event;
use Tester\Assert;
use Tests\Fixtures\DummyTransport;
use function Sentry\captureMessage;

require_once __DIR__ . '/../../bootstrap.php';

/**
 * @param array<int, object> $integrations
 */
function captureWith(array $integrations): Event
{
	$transport = new DummyTransport();

	Sentry::register([
		'client' => [
			'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
			'default_integrations' => false,
			'integrations' => $integrations,
		],
		'clientBuilder' => ['transport' => $transport],
	]);

	captureMessage('foo');

	Assert::count(1, $transport->events);

	return $transport->events[0];
}

// Integration bound to the active client is used, even if the client is registered repeatedly
Toolkit::test(function (): void {
	$event = captureWith([new ExtraIntegration(['version' => '1'])]);
	Assert::same('1', $event->getExtra()['version']);

	$event = captureWith([new ExtraIntegration(['version' => '2'])]);
	Assert::same('2', $event->getExtra()['version']);
});

// Integration is not bound to the active client
Toolkit::test(function (): void {
	$event = captureWith([]);

	Assert::false(isset($event->getExtra()['version']));
	Assert::false(isset($event->getExtra()['memory']));
});
