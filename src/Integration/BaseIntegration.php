<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;

abstract class BaseIntegration implements IntegrationInterface
{

	abstract public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event;

	public function setupOnce(): void
	{
		SentrySdk::getGlobalScope()->addEventProcessor(function (Event $event, EventHint $hint): ?Event {
			$client = SentrySdk::getClient();
			$integration = $client->getIntegration(static::class);

			// The integration could be bound to a client that is not the one
			// currently active. If this is the case, bail out. The processor is registered
			// only once per process, so the instance bound to the active client is used.
			if ($integration instanceof static) {
				return $integration->setup($client, $event, $hint);
			}

			return $event;
		});
	}

	/**
	 * Returns integration of given type installed in the client, including subclasses
	 * (Client::getIntegration() looks up the exact class only)
	 *
	 * @template T of IntegrationInterface
	 * @param class-string<T> $type
	 * @return T|null
	 */
	protected static function findIntegration(ClientInterface $client, string $type): ?IntegrationInterface
	{
		$integration = $client->getIntegration($type);

		if ($integration instanceof $type) {
			return $integration;
		}

		$integrations = $client->getOptions()->getIntegrations();

		if (!is_array($integrations)) {
			return null;
		}

		foreach ($integrations as $item) {
			if ($item instanceof $type) {
				$integration = $client->getIntegration($item::class);

				return $integration instanceof $type ? $integration : null;
			}
		}

		return null;
	}

}
