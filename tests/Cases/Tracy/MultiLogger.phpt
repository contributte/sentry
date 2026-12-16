<?php declare(strict_types = 1);

use Contributte\Sentry\Tracy\MultiLogger;
use Contributte\Tester\Toolkit;
use Tester\Assert;
use Tracy\ILogger;

require_once __DIR__ . '/../../bootstrap.php';

// Log to all loggers
Toolkit::test(function (): void {
	$logger1 = Mockery::mock(ILogger::class);
	$logger1->shouldReceive('log')->once()->with('foo', ILogger::ERROR);
	$logger2 = Mockery::mock(ILogger::class);
	$logger2->shouldReceive('log')->once()->with('foo', ILogger::ERROR);

	$logger = new MultiLogger();
	$logger->addLogger($logger1);
	$logger->addLogger($logger2);
	$logger->log('foo', ILogger::ERROR);

	Assert::true(true);
	Mockery::close();
});

// No loggers
Toolkit::test(function (): void {
	Assert::noError(static fn () => (new MultiLogger())->log('foo'));
});
