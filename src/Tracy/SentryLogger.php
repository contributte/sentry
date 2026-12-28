<?php declare(strict_types = 1);

namespace Contributte\Sentry\Tracy;

use Contributte\Sentry\Utils\Helpers;
use ErrorException;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentrySdk;
use Throwable;
use Tracy\Helpers as TracyHelpers;
use Tracy\ILogger;
use function Sentry\captureException;
use function Sentry\captureMessage;

class SentryLogger implements ILogger
{

	protected bool $captureMessages = true;

	/** @var string[] */
	protected array $captureLevels = [
		self::WARNING,
		self::ERROR,
		self::EXCEPTION,
		self::CRITICAL,
	];

	/**
	 * Messages logged by the Sentry SDK while capturing (e.g. when the SDK logger is bridged
	 * to Tracy logger) must not be sent to Sentry again, it would cause infinite recursion
	 */
	private static bool $capturing = false;

	private static bool $errorProcessorRegistered = false;

	/** @var array{int, string, int}|null Severity, file and line of the last PHP error captured by the SDK error handler */
	private static ?array $capturedError = null;

	public function __construct()
	{
		if (self::$errorProcessorRegistered) {
			return;
		}

		self::$errorProcessorRegistered = true;
		SentrySdk::getGlobalScope()->addEventProcessor(static function (Event $event, EventHint $hint): Event {
			if (!self::$capturing && $hint->exception instanceof ErrorException) {
				self::$capturedError = self::identifyError($hint->exception);
			}

			return $event;
		});
	}

	public function setCaptureMessages(bool $capture): void
	{
		$this->captureMessages = $capture;
	}

	/**
	 * @param string[] $levels
	 */
	public function setCaptureLevels(array $levels): void
	{
		$this->captureLevels = $levels;
	}

	/**
	 * @param mixed $value
	 * @param mixed $level
	 * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
	 */
	public function log($value, $level = self::INFO): void
	{
		if (self::$capturing || $this->isCapturedByErrorHandler($value)) {
			return;
		}

		self::$capturing = true;

		try {
			if ($value instanceof Throwable) {
				captureException($value);
			} elseif (
				is_string($value)
				&& $this->captureMessages
				&& in_array($level, $this->captureLevels, true)
			) {
				captureMessage($value, Helpers::mapSeverity($level));
			}
		} finally {
			self::$capturing = false;
		}
	}

	/**
	 * @return array{int, string, int}
	 */
	private static function identifyError(ErrorException $error): array
	{
		return [$error->getSeverity(), $error->getFile(), $error->getLine()];
	}

	/**
	 * PHP errors are captured by the SDK error handler (with stack trace), which passes them to the Tracy one.
	 * Tracy logs them again, but as a different exception or a message, so DedupeIntegration does not recognize them.
	 */
	private function isCapturedByErrorHandler(mixed $value): bool
	{
		if (self::$capturedError === null) {
			return false;
		}

		[$severity, $file, $line] = self::$capturedError;
		$captured = ($value instanceof ErrorException && self::identifyError($value) === self::$capturedError)
			|| (
				is_string($value)
				&& str_starts_with($value, sprintf('PHP %s: ', TracyHelpers::errorTypeToString($severity)))
				&& str_ends_with($value, sprintf(' in %s:%d', $file, $line))
			);

		if ($captured) {
			self::$capturedError = null;
		}

		return $captured;
	}

}
