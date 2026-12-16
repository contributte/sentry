<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Integration\ExtraIntegration;
use Contributte\Sentry\Sentry;
use Contributte\Tester\Toolkit;
use Psr\Log\NullLogger;
use Sentry\Integration\DedupeIntegration;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\SentrySdk;
use Sentry\Transport\TransportInterface;
use Tester\Assert;

require_once __DIR__ . '/../bootstrap.php';

Toolkit::setUp(function (): void {
	SentrySdk::init();
});

// Register client
Toolkit::test(function (): void {
	$client = Sentry::register([
		'client' => ['dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678'],
	]);

	Assert::same($client, SentrySdk::getClient());
	Assert::same('12345678', SentrySdk::getClient()->getOptions()->getDsn()?->getProjectId());
});

// Register client with custom logger, SDK identifier and transport
Toolkit::test(function (): void {
	$logger = new NullLogger();
	$transport = Mockery::mock(TransportInterface::class);

	Sentry::register([
		'client' => ['dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678'],
		'clientBuilder' => [
			'logger' => $logger,
			'sdkIdentifier' => 'foo',
			'sdkVersion' => '1.0',
			'transport' => $transport,
		],
	]);

	$client = SentrySdk::getClient();
	Assert::same($logger, $client->getOptions()->getLogger());

	$reflection = new ReflectionProperty($client, 'transport');
	Assert::same($transport, $reflection->getValue($client));
});

// Missing config
Toolkit::test(function (): void {
	Assert::exception(static fn () => Sentry::register([]), LogicalException::class, 'Missing Sentry client config');
	Assert::exception(static fn () => Sentry::register(['client' => ['foo' => 'bar']]), LogicalException::class, 'Missing Sentry DSN config');
});

// Invalid DSN
Toolkit::test(function (): void {
	Assert::exception(
		static fn () => Sentry::register(['client' => ['dsn' => 'not-a-dsn']]),
		LogicalException::class,
		'Invalid Sentry DSN config'
	);
});

// Disabled DSN
Toolkit::test(function (): void {
	Assert::null(Sentry::register(['client' => ['dsn' => false]])->getOptions()->getDsn());
	Assert::null(Sentry::register(['client' => ['dsn' => '']])->getOptions()->getDsn());
});

// Invalid integration
Toolkit::test(function (): void {
	Assert::exception(
		static fn () => Sentry::register([
			'client' => [
				'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
				'integrations' => [new ExtraIntegration([]), new stdClass()],
			],
		]),
		LogicalException::class,
		'Sentry integration "1" must implement Sentry\Integration\IntegrationInterface, stdClass given'
	);

	Assert::exception(
		static fn () => Sentry::register([
			'client' => [
				'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
				'integrations' => 'foo',
			],
		]),
		LogicalException::class,
		'Sentry integrations must be an array or a callable, string given'
	);
});

// Integrations callable
Toolkit::test(function (): void {
	$client = Sentry::register([
		'client' => [
			'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
			'integrations' => static fn (array $integrations): array => array_values(array_filter(
				$integrations,
				static fn (object $integration): bool => !$integration instanceof DedupeIntegration
			)),
		],
	]);

	Assert::null($client->getIntegration(DedupeIntegration::class));
	Assert::notNull($client->getIntegration(EnvironmentIntegration::class));
});

// Invalid max_request_body_size
Toolkit::test(function (): void {
	Assert::exception(
		static fn () => Sentry::register(['client' => ['dsn' => false, 'max_request_body_size' => 'none']]),
		LogicalException::class,
		'Invalid Sentry option "max_request_body_size", expected one of "never", "small", "medium", "always" ("none" has been renamed to "never" in Sentry SDK 5)'
	);

	Assert::exception(
		static fn () => Sentry::register(['client' => ['dsn' => false, 'max_request_body_size' => 1]]),
		LogicalException::class,
		'Invalid Sentry option "max_request_body_size", expected one of "never", "small", "medium", "always"'
	);

	Assert::same('never', Sentry::register(['client' => ['dsn' => false, 'max_request_body_size' => 'never']])->getOptions()->getMaxRequestBodySize());
});
