<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Utils\Regex;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;

class IgnoreErrorIntegration extends BaseIntegration
{

	/** @var mixed[] */
	private array $options;

	/**
	 * @param mixed[] $options
	 */
	public function __construct(array $options = [])
	{
		$defaults = [
			'ignore_exception_instance' => [],
			'ignore_exception_regex' => [],
			'ignore_message_regex' => [],
		];

		$unknown = array_diff_key($options, $defaults);

		if ($unknown !== []) {
			throw new LogicalException(sprintf('Unknown option(s) "%s"', implode('", "', array_keys($unknown))));
		}

		$options += $defaults;

		foreach ($options as $key => $value) {
			if (!is_array($value)) {
				throw new LogicalException(sprintf('Option "%s" must be an array, %s given', $key, get_debug_type($value)));
			}
		}

		if ($options['ignore_exception_instance'] !== []) {
			trigger_error('Option "ignore_exception_instance" of IgnoreErrorIntegration is deprecated, use Sentry option "ignore_exceptions" instead (it ignores subclasses and previous exceptions as well)', E_USER_DEPRECATED);
		}

		$this->options = $options;
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		if ($this->isIgnoredByExceptionInstance($event)) {
			return null;
		}

		if ($this->isIgnoredByExceptionRegex($event)) {
			return null;
		}

		if ($this->isIgnoredByMessageRegex($event)) {
			return null;
		}

		return $event;
	}

	protected function isIgnoredByExceptionInstance(Event $event): bool
	{
		$exceptions = $event->getExceptions();

		if ($exceptions === []) {
			return false;
		}

		/** @var string[] $instances */
		$instances = $this->options['ignore_exception_instance'];
		foreach ($instances as $instance) {
			if ($exceptions[0]->getType() === $instance) {
				return true;
			}
		}

		return false;
	}

	protected function isIgnoredByExceptionRegex(Event $event): bool
	{
		$exceptions = $event->getExceptions();

		if ($exceptions === []) {
			return false;
		}

		/** @var string[] $regexes */
		$regexes = $this->options['ignore_exception_regex'];
		foreach ($regexes as $regex) {
			if (Regex::match($exceptions[0]->getValue(), $regex) !== null) {
				return true;
			}
		}

		return false;
	}

	protected function isIgnoredByMessageRegex(Event $event): bool
	{
		if ($event->getMessage() === null) {
			return false;
		}

		/** @var string[] $regexes */
		$regexes = $this->options['ignore_message_regex'];
		foreach ($regexes as $regex) {
			if (Regex::match($event->getMessage(), $regex) !== null) {
				return true;
			}
		}

		return false;
	}

}
