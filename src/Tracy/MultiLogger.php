<?php declare(strict_types = 1);

namespace Contributte\Sentry\Tracy;

use Tracy\ILogger;

class MultiLogger implements ILogger
{

	/** @var ILogger[] */
	private array $loggers = [];

	public function addLogger(ILogger $logger): void
	{
		$this->loggers[] = $logger;
	}

	/**
	 * @param mixed $value
	 * @param string $level
	 * @return mixed First result of the loggers (Tracy logger returns path to the bluescreen file)
	 * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
	 * @phpcsSuppress SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingNativeTypeHint
	 */
	public function log($value, $level = self::INFO)
	{
		$result = null;

		foreach ($this->loggers as $logger) {
			$loggerResult = $logger->log($value, $level);
			$result ??= $loggerResult;
		}

		return $result;
	}

}
