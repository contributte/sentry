<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Nette\DI\Container;
use Nette\Http\IRequest;
use ReflectionClass;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\RequestIntegration;

/**
 * Attaches Nette HTTP request to the event. The request data are collected
 * by the Sentry SDK RequestIntegration, so SDK options like max_request_body_size
 * or data_collection are respected.
 */
class NetteHttpIntegration extends BaseIntegration
{

	public function __construct(protected Container $context)
	{
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		$httpRequest = $this->context->getByType(IRequest::class, false);

		// There is no http request
		if (!$httpRequest instanceof IRequest) {
			return $event;
		}

		// RequestIntegration exposes its processing only via a global event processor,
		// which is bound to the RequestIntegration instance registered in the client
		$integrationClass = new ReflectionClass(RequestIntegration::class);

		// RequestIntegration has changed its internals
		if (!$integrationClass->hasMethod('processEvent')) {
			return $event;
		}

		$integration = new RequestIntegration(new NetteRequestFetcher($httpRequest));

		// Nette request takes precedence over request collected by other integrations
		$event->setRequest([]);
		$integrationClass->getMethod('processEvent')->invoke($integration, $event, $client->getOptions());

		// Request has been collected again, so IP address has to be anonymized again
		$securityIntegration = self::findIntegration($client, NetteSecurityIntegration::class);

		if ($securityIntegration?->isAnonymizeIp() === true) {
			$securityIntegration->anonymizeEventIpAddress($event, $client);
		}

		return $event;
	}

}
