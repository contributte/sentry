<?php declare(strict_types = 1);

namespace Contributte\Sentry\Utils;

use Nette\DI\Container;
use Sentry\Severity;
use Tracy\ILogger;

class Helpers
{

	/**
	 * Returns autowired service of given type only if it was already created. Integrations run during
	 * error handling, creating a service there could fail and the SDK would drop the event.
	 *
	 * @template T of object
	 * @param class-string<T> $type
	 * @return T|null
	 */
	public static function getCreatedService(Container $container, string $type): ?object
	{
		foreach ($container->findAutowired($type) as $name) {
			if ($container->isCreated($name)) {
				$service = $container->getService($name);

				return $service instanceof $type ? $service : null;
			}
		}

		return null;
	}

	/**
	 * Map Tracy level to Sentry severity
	 */
	public static function mapSeverity(string $level): Severity
	{
		return match ($level) {
			ILogger::DEBUG => Severity::debug(),
			ILogger::INFO => Severity::info(),
			ILogger::WARNING => Severity::warning(),
			ILogger::ERROR => Severity::error(),
			ILogger::EXCEPTION => Severity::fatal(),
			ILogger::CRITICAL => Severity::fatal(),
			default => Severity::info(),
		};
	}

}
