<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;

class ExtraIntegration extends BaseIntegration
{

	/**
	 * Environment variables (env) may contain secrets, so they are not sent by default.
	 * Hostname is sent by the SDK as server_name (option server_name), hostname preset is deprecated.
	 *
	 * @var array<string, bool>
	 */
	protected array $preset = [
		'memory' => true,
		'env' => false,
		'hostname' => false,
	];

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(protected array $data)
	{
	}

	public function setPreset(string $field, bool $enable = true): void
	{
		if ($field === 'hostname' && $enable) {
			trigger_error('Preset "hostname" of ExtraIntegration is deprecated, hostname is sent by Sentry SDK as "server_name"', E_USER_DEPRECATED);
		}

		$this->preset[$field] = $enable;
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		$extra = array_merge($event->getExtra(), $this->data);

		if ($this->preset['memory']) {
			$extra['memory'] = (memory_get_peak_usage(true) / 1024 / 1024) . ' MB';
		}

		if ($this->preset['env']) {
			$extra['env'] = getenv();
		}

		if ($this->preset['hostname']) {
			$extra['hostname'] = gethostname();
		}

		$event->setExtra($extra);

		return $event;
	}

}
