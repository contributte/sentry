<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Contributte\Sentry\Utils\Helpers;
use Contributte\Sentry\Utils\IpAddress;
use Nette\DI\Container;
use Nette\Http\IRequest;
use Nette\Http\Session;
use Nette\Security\IIdentity;
use Nette\Security\UserStorage;
use Sentry\ClientInterface;
use Sentry\DataCollection\HttpHeaderCollector;
use Sentry\DataCollection\HttpMessageType;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\RequestIntegration;
use Sentry\UserDataBag;

class NetteSecurityIntegration extends BaseIntegration
{

	/**
	 * @param bool $anonymizeIp Send anonymized IP address (IPv4 /24, IPv6 /48) instead of the full one,
	 *                          even if the SDK does not allow to collect user info
	 * @param string[] $identityKeys Keys of identity data sent to Sentry (only if the SDK allows to collect user info)
	 */
	public function __construct(
		protected Container $context,
		protected bool $anonymizeIp = false,
		protected array $identityKeys = [],
	)
	{
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		if ($this->anonymizeIp) {
			$this->anonymizeEventIpAddress($event, $client);
		}

		$identity = $this->getIdentity();

		if ($identity !== null) {
			$event->setUser($this->createUser($identity, $client->getOptions()->getDataCollection()->shouldCollectUserInfo()));
		}

		return $event;
	}

	/**
	 * Identity of the logged user, the session is not started by this integration
	 */
	protected function getIdentity(): ?IIdentity
	{
		$storage = Helpers::getCreatedService($this->context, UserStorage::class);
		$session = Helpers::getCreatedService($this->context, Session::class);

		if ($storage === null || $session === null || !$session->isStarted()) {
			return null;
		}

		[$authenticated, $identity] = $storage->getState();

		return $authenticated && $identity instanceof IIdentity ? $identity : null;
	}

	protected function createUser(IIdentity $identity, bool $collectUserInfo): UserDataBag
	{
		/** @var array<string, mixed> $data Custom identity may not have getData(), it is not declared by IIdentity */
		$data = method_exists($identity, 'getData') ? $identity->getData() : [];

		$user = new UserDataBag(
			(string) $identity->getId(),
			$collectUserInfo && is_string($data['email'] ?? null) ? $data['email'] : null,
			$this->getIpAddress($collectUserInfo),
			$collectUserInfo && is_string($data['username'] ?? null) ? $data['username'] : null
		);

		$user->setMetadata('Roles', implode(',', $identity->getRoles()));

		if ($collectUserInfo && $this->identityKeys !== []) {
			$user->setMetadata('Identity', array_intersect_key($data, array_flip($this->identityKeys)));
		}

		return $user;
	}

	/**
	 * Replaces IP addresses in the event (user, request collected by RequestIntegration including proxy headers)
	 * by anonymized ones
	 */
	protected function anonymizeEventIpAddress(Event $event, ClientInterface $client): void
	{
		$ipAddress = $this->getIpAddress(false);
		$event->setRequest($this->anonymizeRequest($event->getRequest(), $ipAddress, $client));

		$user = $event->getUser();
		$userIpAddress = $user?->getIpAddress();

		// IP address collected by other integration (anonymizing an already anonymized address keeps it)
		if ($ipAddress === null && $userIpAddress !== null) {
			$ipAddress = IpAddress::anonymize($userIpAddress);
		}

		if ($user !== null) {
			$user->setIpAddress($ipAddress);
		} elseif ($ipAddress !== null) {
			$event->setUser(UserDataBag::createFromUserIpAddress($ipAddress));
		}
	}

	/**
	 * If the request is not collected yet, the anonymized data are set in advance,
	 * RequestIntegration processed later keeps them
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>
	 */
	protected function anonymizeRequest(array $request, ?string $ipAddress, ClientInterface $client): array
	{
		$collectsRequest = $client->getIntegration(RequestIntegration::class) !== null;

		if (!is_array($request['headers'] ?? null) && $collectsRequest) {
			$headers = $this->collectHeaders($client);

			if ($headers !== null) {
				$request['headers'] = $headers;
			}
		}

		if (is_array($request['headers'] ?? null)) {
			$request['headers'] = IpAddress::anonymizeHeaders($request['headers']);
		}

		if (isset($request['env']) || $collectsRequest) {
			$env = $this->anonymizeEnv(is_array($request['env'] ?? null) ? $request['env'] : [], $ipAddress);

			if ($env !== []) {
				$request['env'] = $env;
			}
		}

		return $request;
	}

	/**
	 * @param array<mixed> $env
	 * @return array<mixed>
	 */
	protected function anonymizeEnv(array $env, ?string $ipAddress): array
	{
		if ($ipAddress !== null) {
			// IP address resolved by Nette (e.g. client behind trusted proxy) replaces the collected one
			$env['REMOTE_ADDR'] = $ipAddress;
		} elseif (is_string($env['REMOTE_ADDR'] ?? null)) {
			// IP address collected by other integration, which is not known to this integration
			$env['REMOTE_ADDR'] = IpAddress::anonymizeNode($env['REMOTE_ADDR']);
		}

		return $env;
	}

	/**
	 * Headers as collected by RequestIntegration
	 *
	 * @return array<string, string[]>|null
	 */
	protected function collectHeaders(ClientInterface $client): ?array
	{
		$httpRequest = (new NetteRequestFetcher($this->context))->fetchRequest();

		return $httpRequest !== null
			? HttpHeaderCollector::collect($client->getOptions(), HttpMessageType::incomingRequest(), $httpRequest->getHeaders())
			: null;
	}

	protected function getIpAddress(bool $collectUserInfo): ?string
	{
		if (!$collectUserInfo && !$this->anonymizeIp) {
			return null;
		}

		$httpRequest = Helpers::getCreatedService($this->context, IRequest::class);
		$ipAddress = $httpRequest !== null
			? $httpRequest->getRemoteAddress()
			// Nette HTTP request is not created yet (e.g. error during application bootstrap)
			: (is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : null);

		if ($ipAddress === null) {
			return null;
		}

		return $this->anonymizeIp ? IpAddress::anonymize($ipAddress) : $ipAddress;
	}

}
