<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteRequestFetcher;
use Contributte\Sentry\Integration\NetteSecurityIntegration;
use Contributte\Tester\Toolkit;
use Nette\DI\Container;
use Nette\Http\IRequest;
use Nette\Http\Request;
use Nette\Http\Session;
use Nette\Http\UrlScript;
use Nette\Security\IIdentity;
use Nette\Security\SimpleIdentity;
use Nette\Security\UserStorage;
use Nette\SmartObject;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\Integration\RequestIntegration;
use Sentry\UserDataBag;
use Tester\Assert;
use Tests\Fixtures\ServiceContainer;

require_once __DIR__ . '/../../bootstrap.php';

// Script handles HTTP request (Nette request is not used in CLI)
$_SERVER['REQUEST_METHOD'] = 'GET';

const PROXY_HEADERS = [
	'X-Forwarded-For' => '203.0.113.195, 2001:db8:85a3:8d3:1319:8a2e:370:7348, unknown',
	'X-Real-IP' => '203.0.113.195',
	'Forwarded' => 'for=192.0.2.60:4711;proto=http, for="[2001:db8:cafe::17]:4711", for=_hidden',
];

/**
 * @param array<string, string> $headers
 */
function createContainer(bool $loggedIn = true, string $remoteAddress = '192.168.122.1', array $headers = []): Container
{
	$identity = new SimpleIdentity(42, ['admin', 'user'], [
		'username' => 'john',
		'email' => 'john@example.com',
		'phone' => '+420123456789',
		'password' => '$2y$10$hash',
	]);

	$storage = Mockery::mock(UserStorage::class);
	$storage->shouldReceive('getState')
		->andReturn($loggedIn ? [true, $identity, null] : [false, null, null]);

	$session = Mockery::mock(Session::class);
	$session->shouldReceive('isStarted')
		->andReturn(true);

	$httpRequest = new Request(new UrlScript('https://example.com/'), headers: $headers, remoteAddress: $remoteAddress);

	return new ServiceContainer([
		'storage' => $storage,
		'session' => $session,
		'request' => $httpRequest,
	]);
}

/**
 * @param array<string, mixed> $clientOptions
 */
function createClient(array $clientOptions = [], bool $requestIntegration = false): ClientInterface
{
	$client = ClientBuilder::create($clientOptions + ['default_integrations' => false])->getClient();

	if (!$requestIntegration) {
		return $client;
	}

	// Client with RequestIntegration installed
	$client = Mockery::mock($client);
	$client->shouldReceive('getIntegration')
		->with(RequestIntegration::class)
		->andReturn(new RequestIntegration());
	$client->shouldReceive('getIntegration')
		->andReturn(null);

	return $client;
}

/**
 * @param string[] $identityKeys
 */
function processEvent(ClientInterface $client, bool $anonymizeIp = false, array $identityKeys = [], ?Container $container = null, ?Event $event = null): Event
{
	$integration = new NetteSecurityIntegration($container ?? createContainer(), $anonymizeIp, $identityKeys);
	$event = $integration->setup($client, $event ?? Event::createEvent(), EventHint::fromArray([]));
	Assert::type(Event::class, $event);

	return $event;
}

/**
 * @param array<string, mixed> $clientOptions
 * @param string[] $identityKeys
 */
function processUser(array $clientOptions, bool $anonymizeIp = false, array $identityKeys = [], string $remoteAddress = '192.168.122.1'): UserDataBag
{
	$user = processEvent(createClient($clientOptions), $anonymizeIp, $identityKeys, createContainer(true, $remoteAddress))->getUser();
	Assert::type(UserDataBag::class, $user);

	return $user;
}

/**
 * Runs SDK RequestIntegration processing with Nette request
 */
function processRequest(Event $event, Container $container, ClientInterface $client): void
{
	$integration = new RequestIntegration(new NetteRequestFetcher($container->getByType(IRequest::class)));
	(new ReflectionMethod($integration, 'processEvent'))->invoke($integration, $event, $client->getOptions());
}

/**
 * @param array<string, mixed> $request
 */
function assertAnonymizedRequest(array $request): void
{
	Assert::same(['REMOTE_ADDR' => '192.168.122.0'], $request['env']);
	Assert::same(['203.0.113.0, 2001:db8:85a3::, [Filtered]'], $request['headers']['x-forwarded-for']);
	Assert::same(['203.0.113.0'], $request['headers']['x-real-ip']);
	Assert::same(['for=192.0.2.0;proto=http, for="2001:db8:cafe::", for=[Filtered]'], $request['headers']['forwarded']);
}

// Default options (user info is collected, identity data are not)
Toolkit::test(function (): void {
	$user = processUser([]);

	Assert::same('42', $user->getId());
	Assert::same('john', $user->getUsername());
	Assert::same('john@example.com', $user->getEmail());
	Assert::same('192.168.122.1', $user->getIpAddress());
	Assert::same(['Roles' => 'admin,user'], $user->getMetadata());
});

// Allowed identity keys
Toolkit::test(function (): void {
	$user = processUser([], identityKeys: ['phone', 'missing']);

	Assert::same(['phone' => '+420123456789'], $user->getMetadata()['Identity']);
});

// Allowed identity keys without user info
Toolkit::test(function (): void {
	$user = processUser(['data_collection' => ['user_info' => false]], identityKeys: ['phone']);

	Assert::false(isset($user->getMetadata()['Identity']));
});

// User info disabled
Toolkit::test(function (): void {
	$user = processUser(['data_collection' => ['user_info' => false]]);

	Assert::same('42', $user->getId());
	Assert::null($user->getUsername());
	Assert::null($user->getEmail());
	Assert::null($user->getIpAddress());
	Assert::same(['Roles' => 'admin,user'], $user->getMetadata());
});

// Anonymized IP address without user info
Toolkit::test(function (): void {
	$event = processEvent(createClient(['data_collection' => ['user_info' => false]]), true);

	Assert::null($event->getUser()?->getEmail());
	Assert::same('192.168.122.0', $event->getUser()?->getIpAddress());
	Assert::same([], $event->getRequest()); // request is not collected by any integration
});

// Anonymized IP address with user info
Toolkit::test(function (): void {
	$user = processUser([], true, [], '2001:db8:85a3:8d3:1319:8a2e:370:7348');

	Assert::same('john@example.com', $user->getEmail());
	Assert::same('2001:db8:85a3::', $user->getIpAddress());
});

// Anonymized IP address replaces IP addresses collected by RequestIntegration before
Toolkit::test(function (): void {
	$client = createClient([], true);
	$container = createContainer(true, '192.168.122.1', PROXY_HEADERS);
	$event = Event::createEvent();
	processRequest($event, $container, $client);
	Assert::same('192.168.122.1', $event->getRequest()['env']['REMOTE_ADDR']);
	Assert::same(['203.0.113.195'], $event->getRequest()['headers']['x-real-ip']);

	$event = processEvent($client, true, [], $container, $event);

	assertAnonymizedRequest($event->getRequest());
	Assert::same('192.168.122.0', $event->getUser()?->getIpAddress());
	Assert::same('https://example.com/', $event->getRequest()['url']);
});

// Anonymized IP addresses are kept when RequestIntegration is processed after (anonymous user)
Toolkit::test(function (): void {
	$client = createClient([], true);
	$container = createContainer(false, '192.168.122.1', PROXY_HEADERS);
	$event = processEvent($client, true, [], $container);

	processRequest($event, $container, $client);

	assertAnonymizedRequest($event->getRequest());
	Assert::same('192.168.122.0', $event->getUser()?->getIpAddress());
	Assert::null($event->getUser()?->getId());
	Assert::same('https://example.com/', $event->getRequest()['url']);
});

// Proxy headers are not changed without anonymization
Toolkit::test(function (): void {
	$client = createClient([], true);
	$container = createContainer(true, '192.168.122.1', PROXY_HEADERS);
	$event = Event::createEvent();
	processRequest($event, $container, $client);

	$event = processEvent($client, false, [], $container, $event);

	Assert::same(['203.0.113.195'], $event->getRequest()['headers']['x-real-ip']);
	Assert::same(['REMOTE_ADDR' => '192.168.122.1'], $event->getRequest()['env']);
});

// Anonymous user without anonymization
Toolkit::test(function (): void {
	$event = processEvent(createClient(), false, [], createContainer(false));

	Assert::null($event->getUser());
	Assert::same([], $event->getRequest());
});

// Custom identity, getData() is not declared by IIdentity
Toolkit::test(function (): void {
	$withoutData = new class implements IIdentity {

		// Defines __call()
		use SmartObject;

		public function getId(): int
		{
			return 42;
		}

		/**
		 * @return string[]
		 */
		public function getRoles(): array
		{
			return ['admin'];
		}

	};
	$withData = new class implements IIdentity {

		public function getId(): int
		{
			return 43;
		}

		/**
		 * @return string[]
		 */
		public function getRoles(): array
		{
			return ['user'];
		}

		/**
		 * @return array<string, string>
		 */
		public function getData(): array
		{
			return ['email' => 'jane@example.com', 'phone' => '+420123456789', 'password' => '$2y$10$hash'];
		}

	};

	$getUser = static function (IIdentity $identity): ?UserDataBag {
		$storage = Mockery::mock(UserStorage::class);
		$storage->shouldReceive('getState')->andReturn([true, $identity, null]);

		$session = Mockery::mock(Session::class);
		$session->shouldReceive('isStarted')->andReturn(true);

		return processEvent(createClient(), false, ['phone'], new ServiceContainer(['storage' => $storage, 'session' => $session]))->getUser();
	};

	$user = $getUser($withoutData);
	Assert::same('42', $user?->getId());
	Assert::null($user?->getEmail());
	Assert::same(['Roles' => 'admin', 'Identity' => []], $user?->getMetadata());

	$user = $getUser($withData);
	Assert::same('43', $user?->getId());
	Assert::same('jane@example.com', $user?->getEmail());
	Assert::null($user?->getUsername());
	Assert::same(['Roles' => 'user', 'Identity' => ['phone' => '+420123456789']], $user?->getMetadata());
});

// Services are not created yet
Toolkit::test(function (): void {
	$container = new ServiceContainer([
		Nette\Security\UserStorage::class . '#storage' => null,
		Nette\Http\IRequest::class . '#request' => null,
	]);

	$event = processEvent(createClient(), true, [], $container);

	Assert::null($event->getUser());
});

// Anonymized IP address without created Nette request (IP addresses collected by RequestIntegration before)
Toolkit::test(function (): void {
	$container = new ServiceContainer([Nette\Http\IRequest::class . '#request' => null]);
	$event = Event::createEvent();
	$event->setRequest(['url' => 'https://example.com/', 'env' => ['REMOTE_ADDR' => '203.0.113.195'], 'headers' => ['X-Real-IP' => ['203.0.113.195']]]);
	$event->setUser(UserDataBag::createFromUserIpAddress('203.0.113.195'));

	$event = processEvent(createClient([], true), true, [], $container, $event);

	Assert::same(['url' => 'https://example.com/', 'env' => ['REMOTE_ADDR' => '203.0.113.0'], 'headers' => ['X-Real-IP' => ['203.0.113.0']]], $event->getRequest());
	Assert::same('203.0.113.0', $event->getUser()?->getIpAddress());
});

// Anonymized IP address without created Nette request (IP address from $_SERVER)
Toolkit::test(function (): void {
	$container = new ServiceContainer([Nette\Http\IRequest::class . '#request' => null]);
	$_SERVER['REMOTE_ADDR'] = '203.0.113.195';

	try {
		$event = processEvent(createClient([], true), true, [], $container);
	} finally {
		unset($_SERVER['REMOTE_ADDR']);
	}

	Assert::same(['env' => ['REMOTE_ADDR' => '203.0.113.0']], $event->getRequest());
	Assert::same('203.0.113.0', $event->getUser()?->getIpAddress());
});

// Request data are not pre-seeded in CLI
Toolkit::test(function (): void {
	unset($_SERVER['REQUEST_METHOD']);

	try {
		$event = processEvent(createClient([], true), true, [], createContainer(false, '192.168.122.1', PROXY_HEADERS));
	} finally {
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	Assert::same(['env' => ['REMOTE_ADDR' => '192.168.122.0']], $event->getRequest());
});

// Closed session is not started by the integration
Toolkit::test(function (): void {
	$storage = Mockery::mock(UserStorage::class);
	$storage->shouldNotReceive('getState');

	$session = Mockery::mock(Session::class);
	$session->shouldReceive('isStarted')->andReturn(false);

	$event = processEvent(createClient(), false, [], new ServiceContainer(['storage' => $storage, 'session' => $session]));

	Assert::null($event->getUser());
	Mockery::close();
});

// IP address resolved by Nette replaces the proxy IP address collected by other integration
Toolkit::test(function (): void {
	$event = Event::createEvent();
	$event->setRequest(['env' => ['REMOTE_ADDR' => '10.0.0.1']]);

	$event = processEvent(createClient(), true, [], createContainer(false, '203.0.113.195'), $event);

	Assert::same(['env' => ['REMOTE_ADDR' => '203.0.113.0']], $event->getRequest());
});
