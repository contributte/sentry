<?php declare(strict_types = 1);

use Contributte\Sentry\Tracy\SentryLogger;
use Contributte\Tester\Toolkit;
use Mockery\MockInterface;
use Sentry\ClientInterface;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Severity;
use Tester\Assert;
use Tracy\ILogger;

require_once __DIR__ . '/../../bootstrap.php';

function mockClient(): ClientInterface&MockInterface
{
	$client = Mockery::mock(ClientInterface::class);
	$client->shouldReceive('getOptions')->andReturn(new Options());
	SentrySdk::init($client);

	return $client;
}

// Exception is captured
Toolkit::test(function (): void {
	$exception = new RuntimeException('foo');
	$client = mockClient();
	$client->shouldReceive('captureException')
		->once()
		->withArgs(fn (Throwable $e): bool => $e === $exception)
		->andReturn(null);

	(new SentryLogger())->log($exception, ILogger::EXCEPTION);

	Assert::true(true);
	Mockery::close();
});

// Message with captured level
Toolkit::test(function (): void {
	$client = mockClient();
	$client->shouldReceive('captureMessage')
		->once()
		->withArgs(fn (string $message, ?Severity $level): bool => $message === 'foo' && (string) $level === Severity::WARNING)
		->andReturn(null);

	(new SentryLogger())->log('foo', ILogger::WARNING);

	Assert::true(true);
	Mockery::close();
});

// Message with not captured level
Toolkit::test(function (): void {
	$client = mockClient();
	$client->shouldNotReceive('captureMessage');

	(new SentryLogger())->log('foo', ILogger::INFO);

	Assert::true(true);
	Mockery::close();
});

// Messages capturing disabled
Toolkit::test(function (): void {
	$client = mockClient();
	$client->shouldNotReceive('captureMessage');

	$logger = new SentryLogger();
	$logger->setCaptureMessages(false);
	$logger->log('foo', ILogger::ERROR);

	Assert::true(true);
	Mockery::close();
});

// Custom capture levels
Toolkit::test(function (): void {
	$client = mockClient();
	$client->shouldReceive('captureMessage')
		->once()
		->withArgs(fn (string $message, ?Severity $level): bool => (string) $level === Severity::INFO)
		->andReturn(null);

	$logger = new SentryLogger();
	$logger->setCaptureLevels([ILogger::INFO]);
	$logger->log('foo', ILogger::INFO);
	$logger->log('bar', ILogger::ERROR);

	Assert::true(true);
	Mockery::close();
});

// Messages logged by the SDK while capturing are not captured again
Toolkit::test(function (): void {
	$logger = new SentryLogger();
	$client = mockClient();
	$client->shouldReceive('captureMessage')
		->once()
		->andReturnUsing(function () use ($logger): null {
			$logger->log('SDK warning', ILogger::WARNING);

			return null;
		});

	$logger->log('foo', ILogger::ERROR);

	Assert::true(true);
	Mockery::close();
});

// Logger is usable after failed capture
Toolkit::test(function (): void {
	$logger = new SentryLogger();
	$client = mockClient();
	$client->shouldReceive('captureMessage')
		->once()
		->andThrow(new RuntimeException('Transport failed'));

	Assert::exception(static fn () => $logger->log('foo', ILogger::ERROR), RuntimeException::class);

	$client = mockClient();
	$client->shouldReceive('captureMessage')->once()->andReturn(null);
	$logger->log('bar', ILogger::ERROR);

	Assert::true(true);
	Mockery::close();
});
