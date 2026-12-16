<?php declare(strict_types = 1);

use Contributte\Sentry\Utils\Helpers;
use Contributte\Tester\Toolkit;
use Sentry\Severity;
use Tester\Assert;
use Tracy\ILogger;

require_once __DIR__ . '/../../bootstrap.php';

// Map Tracy level to Sentry severity
Toolkit::test(function (): void {
	Assert::equal(Severity::debug(), Helpers::mapSeverity(ILogger::DEBUG));
	Assert::equal(Severity::info(), Helpers::mapSeverity(ILogger::INFO));
	Assert::equal(Severity::warning(), Helpers::mapSeverity(ILogger::WARNING));
	Assert::equal(Severity::error(), Helpers::mapSeverity(ILogger::ERROR));
	Assert::equal(Severity::fatal(), Helpers::mapSeverity(ILogger::EXCEPTION));
	Assert::equal(Severity::fatal(), Helpers::mapSeverity(ILogger::CRITICAL));
	Assert::equal(Severity::info(), Helpers::mapSeverity('custom'));
});
