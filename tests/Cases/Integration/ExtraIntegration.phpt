<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\ExtraIntegration;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

/**
 * @return array<string, mixed>
 */
function processExtra(ExtraIntegration $integration, ?Event $event = null): array
{
	$event = $integration->setup(Mockery::mock(ClientInterface::class), $event ?? Event::createEvent(), EventHint::fromArray([]));
	Assert::type(Event::class, $event);

	return $event->getExtra();
}

// Default presets (environment variables are not sent)
Toolkit::test(function (): void {
	putenv('SENTRY_TEST_SECRET=hunter2');

	$extra = processExtra(new ExtraIntegration(['version' => '1.2.3']));

	Assert::same('1.2.3', $extra['version']);
	Assert::match('%f% MB', $extra['memory']);
	Assert::false(isset($extra['hostname']));
	Assert::false(isset($extra['env']));
});

// Environment variables enabled
Toolkit::test(function (): void {
	putenv('SENTRY_TEST_SECRET=hunter2');

	$integration = new ExtraIntegration([]);
	$integration->setPreset('env');

	Assert::same('hunter2', processExtra($integration)['env']['SENTRY_TEST_SECRET']);
});

// Presets disabled
Toolkit::test(function (): void {
	$integration = new ExtraIntegration([]);
	$integration->setPreset('memory', false);

	Assert::same([], processExtra($integration));
});

// Deprecated hostname preset
Toolkit::test(function (): void {
	$integration = new ExtraIntegration([]);

	Assert::error(
		static fn () => $integration->setPreset('hostname'),
		E_USER_DEPRECATED,
		'Preset "hostname" of ExtraIntegration is deprecated, hostname is sent by Sentry SDK as "server_name"'
	);

	Assert::same(gethostname(), processExtra($integration)['hostname']);
});

// Extra data are merged with event extra
Toolkit::test(function (): void {
	$event = Event::createEvent();
	$event->setExtra(['foo' => 'bar', 'version' => 'old']);

	$integration = new ExtraIntegration(['version' => 'new']);
	$integration->setPreset('memory', false);

	Assert::same(['foo' => 'bar', 'version' => 'new'], processExtra($integration, $event));
});
