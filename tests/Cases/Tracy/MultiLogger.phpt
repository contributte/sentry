<?php declare(strict_types = 1);

use Contributte\Sentry\Tracy\MultiLogger;
use Contributte\Sentry\Tracy\SentryLogger;
use Contributte\Tester\Environment;
use Contributte\Tester\Toolkit;
use Tester\Assert;
use Tracy\ILogger;
use Tracy\Logger;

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
	Assert::null((new MultiLogger())->log('foo'));
});

// Result of Tracy logger (path to the bluescreen file) is returned
Toolkit::test(function (): void {
	$logger1 = Mockery::mock(ILogger::class);
	$logger1->shouldReceive('log')->once()->andReturn(null);
	$logger2 = Mockery::mock(ILogger::class);
	$logger2->shouldReceive('log')->once()->andReturn('/log/exception.html');
	$logger3 = Mockery::mock(ILogger::class);
	$logger3->shouldReceive('log')->once()->andReturn('other');

	$logger = new MultiLogger();
	$logger->addLogger($logger1);
	$logger->addLogger($logger2);
	$logger->addLogger($logger3);

	Assert::same('/log/exception.html', $logger->log('foo', ILogger::ERROR));
	Mockery::close();
});

// Loggers without result
Toolkit::test(function (): void {
	$logger = new MultiLogger();
	$logger->addLogger(new SentryLogger());
	Assert::null($logger->log('foo'));

	$logger->addLogger(new SentryLogger());
	Assert::null($logger->log('foo'));
});

// Path to the bluescreen file does not depend on the order of the loggers
Toolkit::test(function (): void {
	$directory = Environment::getTestDir();

	foreach ([[new Logger($directory), new SentryLogger()], [new SentryLogger(), new Logger($directory)]] as $i => $loggers) {
		$logger = new MultiLogger();

		foreach ($loggers as $item) {
			$logger->addLogger($item);
		}

		$file = $logger->log(new RuntimeException('Order ' . $i . ' was not sent'), ILogger::EXCEPTION);
		Assert::type('string', $file);
		Assert::same(realpath($directory), realpath(dirname($file)));
		Assert::contains('Order ' . $i . ' was not sent', (string) file_get_contents($file));

		// Nothing is returned for a message
		Assert::null($logger->log('Order was not sent', ILogger::INFO));
	}
});
