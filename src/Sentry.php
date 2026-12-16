<?php declare(strict_types = 1);

namespace Contributte\Sentry;

use Contributte\Sentry\Exception\LogicalException;
use Psr\Log\LoggerInterface;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Integration\IntegrationInterface;
use Sentry\SentrySdk;
use Sentry\Serializer\RepresentationSerializerInterface;
use Sentry\Transport\TransportInterface;

class Sentry
{

	/**
	 * @param array{
	 *     client?: array<string, mixed>,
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
		if (!isset($config['client']) || $config['client'] === []) {
			throw new LogicalException('Missing Sentry client config');
		}

		if (($config['client']['dsn'] ?? null) === null) {
			throw new LogicalException('Missing Sentry DSN config');
		}

		$options = $config['client'];

		// Sentry SDK ignores invalid options silently, invalid integrations would disable all of them
		$integrations = $options['integrations'] ?? [];

		if (is_array($integrations)) {
			foreach ($integrations as $key => $integration) {
				if (!$integration instanceof IntegrationInterface) {
					throw new LogicalException(sprintf('Sentry integration "%s" must implement %s, %s given', $key, IntegrationInterface::class, get_debug_type($integration)));
				}
			}
		} elseif (!is_callable($integrations)) {
			throw new LogicalException(sprintf('Sentry integrations must be an array or a callable, %s given', get_debug_type($integrations)));
		}

		if (($config['clientBuilder']['logger'] ?? null) !== null) {
			$options['logger'] = $config['clientBuilder']['logger'];
		}

		$builder = ClientBuilder::create($options);

		// Sentry SDK ignores invalid DSN silently, so no events would be sent (empty DSN or false disables sending intentionally)
		if (is_string($options['dsn']) && $options['dsn'] !== '' && $builder->getOptions()->getDsn() === null) {
			throw new LogicalException('Invalid Sentry DSN config');
		}

		// Sentry SDK 5 ignores invalid value silently and collects request bodies ("none" was renamed to "never")
		$maxRequestBodySize = $options['max_request_body_size'] ?? null;

		if ($maxRequestBodySize !== null && $builder->getOptions()->getMaxRequestBodySize() !== $maxRequestBodySize) {
			throw new LogicalException(sprintf(
				'Invalid Sentry option "max_request_body_size", expected one of "never", "small", "medium", "always"%s',
				$maxRequestBodySize === 'none' ? ' ("none" has been renamed to "never" in Sentry SDK 5)' : ''
			));
		}

		if (($config['clientBuilder']['representationSerializer'] ?? null) !== null) {
			$builder->setRepresentationSerializer($config['clientBuilder']['representationSerializer']);
		}

		if (($config['clientBuilder']['sdkIdentifier'] ?? null) !== null) {
			$builder->setSdkIdentifier($config['clientBuilder']['sdkIdentifier']);
		}

		if (($config['clientBuilder']['sdkVersion'] ?? null) !== null) {
			$builder->setSdkVersion($config['clientBuilder']['sdkVersion']);
		}

		if (($config['clientBuilder']['transport'] ?? null) !== null) {
			$builder->setTransport($config['clientBuilder']['transport']);
		}

		$client = $builder->getClient();

		// Bind client to Sentry SDK (static singleton)
		SentrySdk::init($client);

		return $client;
	}

}
