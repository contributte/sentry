<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Integration\IgnoreErrorIntegration;
use Contributte\Tester\Toolkit;
use Tester\Assert;

require_once __DIR__ . '/../../../bootstrap.php';

// Unknown option
Toolkit::test(function (): void {
	Assert::exception(
		static fn () => new IgnoreErrorIntegration(['ignore_foo' => []]),
		LogicalException::class,
		'Unknown option(s) "ignore_foo"'
	);
});

// Option is not an array
Toolkit::test(function (): void {
	Assert::exception(
		static fn () => new IgnoreErrorIntegration(['ignore_message_regex' => '#foo#']),
		LogicalException::class,
		'Option "ignore_message_regex" must be an array, string given'
	);
});

// Defaults
Toolkit::test(function (): void {
	Assert::noError(static fn () => new IgnoreErrorIntegration());
});
