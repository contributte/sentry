<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Sentry\Breadcrumb;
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
	 * @param array<string, mixed> $data
	 */
	protected function addBreadcrumb(Event $event, string $category, string $message, array $data): void
	{
		$event->setBreadcrumb([
			...$event->getBreadcrumbs(),
			new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, $category, $message, $data),
		]);
	}

}
