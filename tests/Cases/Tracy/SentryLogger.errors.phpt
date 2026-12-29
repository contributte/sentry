<?php declare(strict_types = 1);

use Contributte\Sentry\Tracy\MultiLogger;
use Contributte\Sentry\Tracy\SentryLogger;
use Contributte\Tester\Environment;
use Contributte\Tester\Toolkit;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Integration\ErrorListenerIntegration;
use Sentry\SentrySdk;
use Tester\Assert;
use Tests\Fixtures\DummyTransport;
use Tracy\Debugger;
use Tracy\ILogger;
use Tracy\Logger;

require_once __DIR__ . '/../../bootstrap.php';

// SDK error handler is registered after the Tracy one, as by SentryExtension
Debugger::enable(Debugger::Production);
Debugger::setLogger(new SentryLogger());

/**
 * @param array<string, mixed> $options
 */
function createTransport(array $options = [], bool $errorListener = true): DummyTransport
{
	$transport = new DummyTransport();
	SentrySdk::init(ClientBuilder::create($options + [
		'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
		'default_integrations' => false,
		'integrations' => $errorListener ? [new ErrorListenerIntegration()] : [],
	])->setTransport($transport)->getClient());

	return $transport;
}

function triggerWarning(): void
{
	trigger_error('foo', E_USER_WARNING);
}

/**
 * @return string[] Values of the exceptions or messages
 */
function describeEvents(DummyTransport $transport): array
{
	return array_map(
		static fn (Event $event): string => $event->getExceptions() !== [] ? $event->getExceptions()[0]->getValue() : 'message: ' . $event->getMessage(),
		$transport->events
	);
}

// PHP error is captured only once (with stack trace)
Toolkit::test(function (): void {
	$transport = createTransport();
	triggerWarning();

	Assert::count(1, $transport->events);
	Assert::same('User Warning: foo', $transport->events[0]->getExceptions()[0]->getValue());
	Assert::notNull($transport->events[0]->getExceptions()[0]->getStacktrace());
});

// PHP error logged by Tracy as an exception
Toolkit::test(function (): void {
	$transport = createTransport();
	Debugger::$logSeverity = E_USER_WARNING;

	try {
		triggerWarning();
	} finally {
		Debugger::$logSeverity = 0;
	}

	Assert::count(1, $transport->events);
	Assert::same('User Warning: foo', $transport->events[0]->getExceptions()[0]->getValue());
});

// PHP error is not captured by the error listener of the active client
Toolkit::test(function (): void {
	foreach ([[[], false], [['error_types' => E_ALL & ~E_USER_WARNING], true]] as [$options, $errorListener]) {
		$transport = createTransport($options, $errorListener);
		triggerWarning();

		Assert::count(1, $transport->events);
		Assert::contains('PHP User Warning: foo in ', (string) $transport->events[0]->getMessage());
	}
});

// Silenced PHP error is logged by Tracy, but it is not captured by the error listener
Toolkit::test(function (): void {
	$transport = createTransport();
	Debugger::$scream = true;

	try {
		@triggerWarning();
	} finally {
		Debugger::$scream = false;
	}

	Assert::count(1, $transport->events);
	Assert::contains('PHP User Warning: foo in ', (string) $transport->events[0]->getMessage());
});

// Silenced PHP error captured by the error listener
Toolkit::test(function (): void {
	$transport = createTransport(['capture_silenced_errors' => true]);
	Debugger::$scream = true;

	try {
		@triggerWarning();
	} finally {
		Debugger::$scream = false;
	}

	Assert::count(1, $transport->events);
});

// SDK error handler uses options of the first client, which does not capture the error
Toolkit::test(function (): void {
	createTransport(['error_types' => E_ALL & ~E_USER_WARNING]);
	$transport = createTransport();
	triggerWarning();

	Assert::count(1, $transport->events);
});

// Another exception logged while a PHP error is being logged
Toolkit::test(function (): void {
	$transport = createTransport();
	$logger = new class extends SentryLogger {

		public function log(mixed $value, mixed $level = self::INFO): void
		{
			parent::log(new RuntimeException('Mail transport failed'), self::EXCEPTION);
			parent::log($value, $level);
		}

	};
	$original = Debugger::getLogger();
	Debugger::setLogger($logger);

	try {
		triggerWarning();
	} finally {
		Debugger::setLogger($original);
	}

	Assert::same(
		['User Warning: foo', 'Mail transport failed'],
		array_map(static fn (Event $event): string => $event->getExceptions()[0]->getValue(), $transport->events)
	);
});

// Messages and exceptions logged by the user
Toolkit::test(function (): void {
	$transport = createTransport();
	Debugger::log('PHP User Warning: foo in file.php:1', ILogger::ERROR);
	Debugger::log(new ErrorException('foo', 0, E_USER_WARNING), ILogger::ERROR);

	Assert::count(2, $transport->events);
});

// PHP errors converted to exceptions and logged only by the user are not captured by the SDK error handler
Toolkit::test(function (): void {
	$transport = createTransport();

	for ($i = 1; $i <= 3; $i++) {
		Debugger::log(new ErrorException(sprintf('Item %d is not valid', $i), 0, E_USER_WARNING), ILogger::ERROR);
	}

	Assert::same(['Item 1 is not valid', 'Item 2 is not valid', 'Item 3 is not valid'], describeEvents($transport));
});

// Several PHP errors in a row, every one is captured once
Toolkit::test(function (): void {
	$transport = createTransport();
	triggerWarning();
	trigger_error('bar', E_USER_NOTICE);
	trigger_error('baz', E_USER_DEPRECATED);
	Assert::null([][random_int(5, 5)]);

	Assert::same(
		['User Warning: foo', 'User Notice: bar', 'User Deprecated: baz', 'Warning: Undefined array key 5'],
		describeEvents($transport)
	);
});

// Repeated PHP error on the same line
Toolkit::test(function (): void {
	$transport = createTransport();

	for ($i = 1; $i <= 3; $i++) {
		trigger_error(sprintf("Item %d\nis not valid", $i), E_USER_WARNING);
	}

	Assert::same(
		["User Warning: Item 1\nis not valid", "User Warning: Item 2\nis not valid", "User Warning: Item 3\nis not valid"],
		describeEvents($transport)
	);
});

// Captured and excluded PHP errors in a row
Toolkit::test(function (): void {
	$transport = createTransport(['error_types' => E_ALL & ~E_USER_NOTICE]);
	triggerWarning();
	trigger_error('bar', E_USER_NOTICE);
	triggerWarning();

	$events = describeEvents($transport);
	Assert::count(3, $events);
	Assert::same('User Warning: foo', $events[0]);
	Assert::match('message: PHP User Notice: bar in %a%:%d%', $events[1]);
	Assert::same('User Warning: foo', $events[2]);
});

// PHP error dropped by before_send is not sent as a message
Toolkit::test(function (): void {
	$transport = createTransport(['before_send' => static fn (Event $event): ?Event => $event->getExceptions() !== [] ? null : $event]);
	triggerWarning();

	Assert::same([], $transport->events);
});

// Only the captured PHP error is skipped, and only once
Toolkit::test(function (): void {
	$transport = createTransport();
	$original = Debugger::getLogger();
	$line = (new ReflectionFunction('triggerWarning'))->getStartLine() + 2;

	// Logs the values after a captured PHP error, which has not been logged by Tracy
	$log = static function (mixed ...$values) use ($transport, $original): array {
		Debugger::setLogger(Mockery::mock(ILogger::class)->shouldIgnoreMissing());
		triggerWarning();
		Debugger::setLogger($original);
		$transport->events = [];

		foreach ($values as $value) {
			Debugger::log($value, ILogger::ERROR);
		}

		return describeEvents($transport);
	};

	$message = sprintf('PHP User Warning: foo in %s:%d', __FILE__, $line);
	Assert::same([], $log($message));
	Assert::same(['message: ' . $message], $log($message, $message));
	Assert::same([], $log(new ErrorException('foo', 0, E_USER_WARNING, __FILE__, $line)));

	// Another severity, line, file, message and type of the exception
	$others = [
		sprintf('PHP User Notice: foo in %s:%d', __FILE__, $line),
		sprintf('PHP User Warning: foo in %s:%d', __FILE__, $line + 1),
		sprintf('PHP User Warning: foo in other.php:%d', $line),
		'Order was not sent',
	];

	foreach ($others as $other) {
		Assert::same(['message: ' . $other], $log($other));
	}

	$others = [
		new ErrorException('foo', 0, E_USER_NOTICE, __FILE__, $line),
		new ErrorException('foo', 0, E_USER_WARNING, __FILE__, $line + 1),
		new ErrorException('foo', 0, E_USER_WARNING, 'other.php', $line),
		new RuntimeException('foo'),
	];

	foreach ($others as $other) {
		Assert::same(['foo'], $log($other));
	}
});

// Several loggers, SDK is initialized before and after they are created
Toolkit::test(function (): void {
	$original = Debugger::getLogger();
	$transport = createTransport();
	new SentryLogger();
	Debugger::setLogger(new SentryLogger());

	try {
		triggerWarning();
		Assert::same(['User Warning: foo'], describeEvents($transport));

		$transport = createTransport();
		triggerWarning();
		Assert::same(['User Warning: foo'], describeEvents($transport));
	} finally {
		Debugger::setLogger($original);
	}
});

// PHP error is still logged by the Tracy logger
Toolkit::test(function (): void {
	$directory = Environment::getTestDir();
	$multiLogger = new MultiLogger();
	$multiLogger->addLogger(new Logger($directory));
	$multiLogger->addLogger(new SentryLogger());
	$original = Debugger::getLogger();
	Debugger::setLogger($multiLogger);
	$transport = createTransport();

	try {
		triggerWarning();
	} finally {
		Debugger::setLogger($original);
	}

	Assert::same(['User Warning: foo'], describeEvents($transport));
	Assert::same(1, substr_count((string) file_get_contents($directory . '/error.log'), 'PHP User Warning: foo in '));
});
