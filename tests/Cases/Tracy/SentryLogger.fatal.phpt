<?php declare(strict_types = 1);

use Contributte\Tester\Toolkit;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

/**
 * @return list<string> Values of the sent events
 */
function runFatalError(string $error, string $order, string $integration): array
{
	$command = array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/../../Fixtures/fatal-error.php', $error, $order, $integration]);
	$output = (string) shell_exec(implode(' ', $command) . ' 2>&1');
	preg_match_all('~EVENT: (.+)~', $output, $matches);

	return $matches[1];
}

// Fatal error is logged by the shutdown handler of Tracy and captured by the SDK one, it is sent only once
Toolkit::test(function (): void {
	// "Cannot declare class Foo, because the name is already in use" in PHP < 8.4
	$messages = [
		'compile' => '~^unhandled .*Cannot (re)?declare class Foo~',
		'output' => '~^unhandled .*Cannot (re)?declare class Foo~',
		'memory' => '~^unhandled .*Allowed memory size of \d+ bytes exhausted~',
	];

	foreach ($messages as $error => $message) {
		foreach (['tracy-first', 'sentry-first'] as $order) {
			$events = runFatalError($error, $order, 'listener');
			Assert::count(1, $events, $error . ' ' . $order);
			Assert::match($message, $events[0]);
		}
	}
});

// SDK listener is disabled
Toolkit::test(function (): void {
	Assert::count(1, runFatalError('compile', 'tracy-first', 'none'));
});

// Another error logged before the fatal one
Toolkit::test(function (): void {
	$events = runFatalError('logged', 'tracy-first', 'listener');
	Assert::count(2, $events);
	Assert::same('handled foo', $events[0]);
	Assert::match('~^unhandled Cannot (re)?declare class Foo~', $events[1]);
});
