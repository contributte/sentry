<?php declare(strict_types = 1);

namespace Contributte\Sentry;

use Contributte\Sentry\Exception\LogicalException;
use Psr\Log\LoggerInterface;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Integration\IntegrationInterface;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\RepresentationSerializerInterface;
use Sentry\Transport\TransportInterface;

class Sentry
{

	/**
	 * @param array{
	 *     client?: array<string, mixed>,
	 *     defaultIntegrations?: list<IntegrationInterface>,
	 *     clientBuilder?: array{
	 *        representationSerializer?: RepresentationSerializerInterface,
	 *        logger?: LoggerInterface,
	 *        sdkIdentifier?: string,
	 *        sdkVersion?: string,
	 *        transport?: TransportInterface,
	 *     }
	 * } $config
	 */
	public static function register(array $config): ClientInterface
	{
		$options = $config['client'] ?? [];
		$clientBuilder = $config['clientBuilder'] ?? [];

		if (isset($config['defaultIntegrations'])) {
			/** @var array<IntegrationInterface> $integrations */
			$integrations = $options['integrations'] ?? [];
			$options['integrations'] = self::addDefaultIntegrations($integrations, $config['defaultIntegrations']);
		}

		self::validateConfig($options);

		if (isset($clientBuilder['logger'])) {
			$options['logger'] = $clientBuilder['logger'];
		}

		$builder = ClientBuilder::create($options);

		self::validateOptions($options, $builder->getOptions());

		if (isset($clientBuilder['representationSerializer'])) {
			$builder->setRepresentationSerializer($clientBuilder['representationSerializer']);
		}

		if (isset($clientBuilder['sdkIdentifier'])) {
			$builder->setSdkIdentifier($clientBuilder['sdkIdentifier']);
		}

		if (isset($clientBuilder['sdkVersion'])) {
			$builder->setSdkVersion($clientBuilder['sdkVersion']);
		}

		if (isset($clientBuilder['transport'])) {
			$builder->setTransport($clientBuilder['transport']);
		}

		$client = $builder->getClient();

		// Bind client to Sentry SDK (static singleton)
		SentrySdk::init($client);

		return $client;
	}

	/**
	 * User integrations take precedence over the default ones of the same class or its ancestor,
	 * the SDK compares only exact classes, so both would be used
	 *
	 * @param array<IntegrationInterface> $integrations
	 * @param list<IntegrationInterface> $defaultIntegrations
	 * @return list<IntegrationInterface>
	 */
	private static function addDefaultIntegrations(array $integrations, array $defaultIntegrations): array
	{
		$merged = array_values($integrations);

		foreach ($defaultIntegrations as $defaultIntegration) {
			foreach ($integrations as $integration) {
				if ($integration instanceof $defaultIntegration) {
					continue 2;
				}
			}

			$merged[] = $defaultIntegration;
		}

		return $merged;
	}

	/**
	 * @param array<string, mixed> $options
	 */
	private static function validateConfig(array $options): void
	{
		if ($options === []) {
			throw new LogicalException('Missing Sentry client config');
		}

		if (($options['dsn'] ?? null) === null) {
			throw new LogicalException('Missing Sentry DSN config');
		}

		self::validateIntegrations($options['integrations'] ?? []);
	}

	/**
	 * Sentry SDK ignores invalid integrations silently, an invalid one would disable all of them
	 */
	private static function validateIntegrations(mixed $integrations): void
	{
		// List is checked first, it may look like a callable (e.g. [Foo::class, 'bar'])
		if (is_array($integrations)) {
			foreach ($integrations as $key => $integration) {
				if (!$integration instanceof IntegrationInterface) {
					throw new LogicalException(sprintf('Sentry integration "%s" must implement %s, %s given', $key, IntegrationInterface::class, get_debug_type($integration)));
				}
			}

			return;
		}

		if (!is_callable($integrations)) {
			throw new LogicalException(sprintf('Sentry integrations must be an array or a callable, %s given', get_debug_type($integrations)));
		}
	}

	/**
	 * Sentry SDK 5 ignores invalid options silently, these ones would change the behavior significantly
	 *
	 * @param array<string, mixed> $options
	 */
	private static function validateOptions(array $options, Options $resolved): void
	{
		// No events would be sent (empty DSN or false disables sending intentionally)
		if (is_string($options['dsn']) && $options['dsn'] !== '' && $resolved->getDsn() === null) {
			throw new LogicalException('Invalid Sentry DSN config');
		}

		// Request bodies would be collected ("none" was renamed to "never")
		$maxRequestBodySize = $options['max_request_body_size'] ?? null;

		if ($maxRequestBodySize !== null && $resolved->getMaxRequestBodySize() !== $maxRequestBodySize) {
			throw new LogicalException(sprintf(
				'Invalid Sentry option "max_request_body_size", expected one of "never", "small", "medium", "always"%s',
				$maxRequestBodySize === 'none' ? ' ("none" has been renamed to "never" in Sentry SDK 5)' : ''
			));
		}
	}

}
