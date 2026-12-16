<?php declare(strict_types = 1);

namespace Contributte\Sentry\Tracy;

use Contributte\Sentry\Utils\Helpers;
use Throwable;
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
		if (self::$capturing) {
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

}
