<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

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

	// Headers, which may contain client IP address
	protected const IP_HEADERS = ['x-forwarded-for', 'x-real-ip', 'forwarded', 'client-ip', 'x-client-ip', 'true-client-ip', 'cf-connecting-ip'];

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

		$storage = $this->context->getByType(UserStorage::class, false);

		// There is no user storage
		if (!$storage instanceof UserStorage) {
			return $event;
		}

		$session = $this->context->getByType(Session::class, false);

		// There is no session
		if (!$session instanceof Session) {
			return $event;
		}

		// Closed session
		if (!$session->isStarted()) {
			return $event;
		}

		$state = $storage->getState();

		// There is no user logged in
		if (!$state[0]) {
			return $event;
		}

		$identity = $state[1];

		// Anonymous user
		if (!($identity instanceof IIdentity)) {
			return $event;
		}

		$collectUserInfo = $client->getOptions()->getDataCollection()->shouldCollectUserInfo();

		/** @var array<string, mixed> $identityData */
		$identityData = $identity->getData();
		$identityRoles = $identity->getRoles();
		$identityId = $identity->getId();

		$bag = new UserDataBag(
			(string) $identityId,
			$collectUserInfo && is_string($identityData['email'] ?? null) ? $identityData['email'] : null,
			$this->getIpAddress($collectUserInfo),
			$collectUserInfo && is_string($identityData['username'] ?? null) ? $identityData['username'] : null
		);

		$bag->setMetadata('Roles', implode(',', $identityRoles));

		if ($collectUserInfo && $this->identityKeys !== []) {
			$bag->setMetadata('Identity', array_intersect_key($identityData, array_flip($this->identityKeys)));
		}

		$event->setUser($bag);

		return $event;
	}

	public function isAnonymizeIp(): bool
	{
		return $this->anonymizeIp;
	}

	/**
	 * Replaces IP addresses collected by other integrations (RequestIntegration, NetteHttpIntegration) by anonymized ones,
	 * including proxy headers (e.g. X-Forwarded-For). If the request is not collected yet, the anonymized data are set
	 * in advance, so they are not overwritten by integrations processed later.
	 */
	public function anonymizeEventIpAddress(Event $event, ClientInterface $client): void
	{
		$ipAddress = $this->getIpAddress(false);
		$httpRequest = $this->context->getByType(IRequest::class, false);
		$collectsRequest = self::findIntegration($client, RequestIntegration::class) !== null
			|| self::findIntegration($client, NetteHttpIntegration::class) !== null;

		$request = $event->getRequest();

		if (is_array($request['headers'] ?? null)) {
			$request['headers'] = $this->anonymizeHeaders($request['headers']);
		} elseif ($collectsRequest && $httpRequest instanceof IRequest) {
			$headers = HttpHeaderCollector::collect(
				$client->getOptions(),
				HttpMessageType::incomingRequest(),
				array_map(static fn (string $value): array => [$value], $httpRequest->getHeaders())
			);

			if ($headers !== null) {
				$request['headers'] = $this->anonymizeHeaders($headers);
			}
		}

		if ($ipAddress !== null && (isset($request['env']) || $collectsRequest)) {
			$env = is_array($request['env'] ?? null) ? $request['env'] : [];
			$env['REMOTE_ADDR'] = $ipAddress;
			$request['env'] = $env;
		}

		$event->setRequest($request);

		if ($ipAddress === null) {
			return;
		}

		$user = $event->getUser();

		if ($user === null) {
			$event->setUser(UserDataBag::createFromUserIpAddress($ipAddress));
		} else {
			$user->setIpAddress($ipAddress);
		}
	}

	/**
	 * @param array<mixed> $headers
	 * @return array<mixed>
	 */
	protected function anonymizeHeaders(array $headers): array
	{
		foreach ($headers as $key => $values) {
			$name = strtolower((string) $key);

			if (!in_array($name, self::IP_HEADERS, true)) {
				continue;
			}

			$headers[$key] = array_map(
				fn (mixed $value): mixed => is_string($value) ? $this->anonymizeHeaderValue($name, $value) : $value,
				is_array($values) ? $values : [$values]
			);
		}

		return $headers;
	}

	protected function anonymizeHeaderValue(string $name, string $value): string
	{
		// Forwarded: for=192.0.2.60;proto=http, for="[2001:db8:cafe::17]:4711"
		if ($name === 'forwarded') {
			return (string) preg_replace_callback(
				'#(for=)("?)([^;,"]*)\2#i',
				fn (array $m): string => $m[1] . $m[2] . $this->anonymizeHeaderIpAddress($m[3]) . $m[2],
				$value
			);
		}

		// X-Forwarded-For: 203.0.113.195, 70.41.3.18
		return implode(', ', array_map(
			fn (string $ip): string => $this->anonymizeHeaderIpAddress(trim($ip)),
			explode(',', $value)
		));
	}

	protected function anonymizeHeaderIpAddress(string $ipAddress): string
	{
		// Strip port ([2001:db8::1]:4711, 192.0.2.60:4711)
		if (preg_match('#^\[(.+)\](?::\d+)?$#', $ipAddress, $m) === 1 || preg_match('#^([\d.]+):\d+$#', $ipAddress, $m) === 1) {
			$ipAddress = $m[1];
		}

		return IpAddress::anonymize($ipAddress) ?? '[Filtered]';
	}

	protected function getIpAddress(bool $collectUserInfo): ?string
	{
		if (!$collectUserInfo && !$this->anonymizeIp) {
			return null;
		}

		$httpRequest = $this->context->getByType(IRequest::class, false);
		$ipAddress = $httpRequest instanceof IRequest ? $httpRequest->getRemoteAddress() : null;

		if ($ipAddress === null) {
			return null;
		}

		return $this->anonymizeIp ? IpAddress::anonymize($ipAddress) : $ipAddress;
	}

}
