<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Sentry\Integration\DedupeIntegration;
use Sentry\Integration\IntegrationInterface;

class IntegrationsFilter
{

	/**
	 * @param IntegrationInterface[] $integrations
	 * @return IntegrationInterface[]
	 */
	public function withoutDedupe(array $integrations): array
	{
		return array_values(array_filter(
			$integrations,
			static fn (IntegrationInterface $integration): bool => !$integration instanceof DedupeIntegration
		));
	}

}
