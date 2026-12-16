<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Sentry;
use Contributte\Tester\Toolkit;
use Sentry\SentrySdk;
use Sentry\Transport\TransportInterface;
use Tester\Assert;
use Tracy\Bridges\Psr\TracyToPsrLoggerAdapter;
use Tracy\Logger;

require_once __DIR__ . '/../bootstrap.php';

Toolkit::setUp(function (): void {
	SentrySdk::init();
});

// Register client
Toolkit::test(function (): void {
	Sentry::register([
		'client' => ['dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678'],
	]);

	Assert::same('12345678', SentrySdk::getClient()->getOptions()->getDsn()?->getProjectId());
});

// Register client with custom logger, SDK identifier and transport
Toolkit::test(function (): void {
	$logger = new TracyToPsrLoggerAdapter(new Logger(null));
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
