<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteRequestFetcher;
use Contributte\Tester\Toolkit;
use GuzzleHttp\Psr7\ServerRequest;
use Nette\Http\FileUpload;
use Nette\Http\IRequest;
use Nette\Http\Request;
use Nette\Http\Url;
use Nette\Http\UrlScript;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Integration\RequestIntegration;
use Sentry\SentrySdk;
use Tester\Assert;
use Tests\Fixtures\DummyTransport;
use Tests\Fixtures\ServiceContainer;
use function Sentry\captureMessage;

require_once __DIR__ . '/../../bootstrap.php';

// Conversion
Toolkit::test(function (): void {
	$rawBody = fn (): string => 'name=John';
	$httpRequest = new Request(
		new UrlScript('https://example.com/foo/bar?baz=1&qux=2'),
		['name' => 'John'],
		[
			'avatar' => new FileUpload([
				'name' => 'avatar.png',
				'size' => 0,
				'tmp_name' => '',
				'error' => UPLOAD_ERR_NO_FILE,
			]),
		],
		['PHPSESSID' => 'secret-session'],
		['Authorization' => 'Bearer secret-token', 'Content-Type' => 'application/x-www-form-urlencoded'],
		'POST',
		'192.168.122.1',
		null,
		$rawBody
	);

	$request = (new NetteRequestFetcher($httpRequest))->fetchRequest();

	Assert::type(ServerRequestInterface::class, $request);
	Assert::same('POST', $request->getMethod());
	Assert::same('https://example.com/foo/bar?baz=1&qux=2', (string) $request->getUri());
	Assert::same('baz=1&qux=2', $request->getUri()->getQuery());
	Assert::same(['baz' => '1', 'qux' => '2'], $request->getQueryParams());
	Assert::same('Bearer secret-token', $request->getHeaderLine('Authorization'));
	Assert::same('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
	Assert::same(['PHPSESSID' => 'secret-session'], $request->getCookieParams());
	Assert::same(['name' => 'John'], $request->getParsedBody());
	Assert::same('name=John', (string) $request->getBody());
	Assert::same('192.168.122.1', $request->getServerParams()['REMOTE_ADDR']);

	$files = $request->getUploadedFiles();
	Assert::type(UploadedFileInterface::class, $files['avatar']);
	Assert::same('avatar.png', $files['avatar']->getClientFilename());
	Assert::same(UPLOAD_ERR_NO_FILE, $files['avatar']->getError());
});

// Empty request (REMOTE_ADDR of the proxy is not sent, Nette request has no remote address)
Toolkit::test(function (): void {
	$httpRequest = new Request(new UrlScript('https://example.com/'));

	$_SERVER['REMOTE_ADDR'] = '10.0.0.1';

	try {
		$request = (new NetteRequestFetcher($httpRequest))->fetchRequest();
	} finally {
		unset($_SERVER['REMOTE_ADDR']);
	}

	Assert::type(ServerRequestInterface::class, $request);
	Assert::same('GET', $request->getMethod());
	Assert::same('https://example.com/', (string) $request->getUri());
	Assert::same([], $request->getQueryParams());
	Assert::same([], $request->getCookieParams());
	Assert::null($request->getParsedBody());
	Assert::same('', (string) $request->getBody());
	Assert::false(isset($request->getServerParams()['REMOTE_ADDR']));
});

// Nette request from container is used only if created and the script handles HTTP request
Toolkit::test(function (): void {
	$httpRequest = new Request(new UrlScript('https://example.com/created'));
	$fetcher = new class (new ServiceContainer(['request' => $httpRequest])) extends NetteRequestFetcher {

		protected function fetchGlobalRequest(): ?ServerRequestInterface
		{
			return new ServerRequest('GET', 'https://example.com/globals');
		}

	};

	// CLI
	unset($_SERVER['REQUEST_METHOD']);
	Assert::same('https://example.com/globals', (string) $fetcher->fetchRequest()?->getUri());

	// HTTP request
	$_SERVER['REQUEST_METHOD'] = 'GET';

	try {
		Assert::same('https://example.com/created', (string) $fetcher->fetchRequest()?->getUri());
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}
});

// Nette request from container is not created
Toolkit::test(function (): void {
	$fetcher = new class (new ServiceContainer([IRequest::class . '#request' => null])) extends NetteRequestFetcher {

		protected function fetchGlobalRequest(): ?ServerRequestInterface
		{
			return new ServerRequest('GET', 'https://example.com/globals');
		}

	};

	$_SERVER['REQUEST_METHOD'] = 'GET';

	try {
		Assert::same('https://example.com/globals', (string) $fetcher->fetchRequest()?->getUri());
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}

	// SDK fetcher returns no request in CLI
	Assert::null((new NetteRequestFetcher(new ServiceContainer([IRequest::class . '#request' => null])))->fetchRequest());
});

// Request which is not valid in PSR-7 does not drop the event
Toolkit::test(function (): void {
	$requests = [
		[new Request(new UrlScript('https://example.com/'), headers: ['X-Custom' => "foo\x7fbar"]), false],
		[new Request(new UrlScript((new Url('https://example.com/'))->setPort(99999))), false],
		[new Request(new UrlScript('https://example.com/'), headers: ['X-Custom' => 'foo bar']), true],
	];

	foreach ($requests as [$httpRequest, $valid]) {
		$transport = new DummyTransport();
		SentrySdk::init(ClientBuilder::create([
			'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
			'default_integrations' => false,
			'integrations' => [new RequestIntegration(new NetteRequestFetcher())],
		])->setTransport($transport)->getClient());
		NetteRequestFetcher::bindContainer(SentrySdk::getClient(), $container = new ServiceContainer(['request' => $httpRequest]));
		$_SERVER['REQUEST_METHOD'] = 'GET';

		try {
			captureMessage('test');
		} finally {
			unset($_SERVER['REQUEST_METHOD']);
		}

		Assert::count(1, $transport->events);
		Assert::same('test', $transport->events[0]->getMessage());
		Assert::same($valid ? 'https://example.com/' : null, $transport->events[0]->getRequest()['url'] ?? null);
		Assert::same($valid, (new NetteRequestFetcher($httpRequest))->fetchRequest() !== null);
	}
});

// Raw body is read only when it is accessed
Toolkit::test(function (): void {
	$reads = new ArrayObject();
	$httpRequest = new Request(new UrlScript('https://example.com/'), method: 'POST', rawBodyCallback: function () use ($reads): string {
		$reads->append(true);

		return 'body';
	});

	$request = (new NetteRequestFetcher($httpRequest))->fetchRequest();
	Assert::count(0, $reads);
	Assert::same('body', (string) $request?->getBody());
	Assert::same('body', (string) $request?->getBody());
	Assert::count(1, $reads);
});

// Events of every client are processed with the request of its container (SDK sets up RequestIntegration only once per process)
Toolkit::test(function (): void {
	$_SERVER['REQUEST_METHOD'] = 'GET';

	try {
		foreach (['first', 'second', 'first'] as $name) {
			$transport = new DummyTransport();
			$container = new ServiceContainer(['request' => new Request(new UrlScript('https://' . $name . '.example.com/'))]);
			$client = ClientBuilder::create([
				'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
				'default_integrations' => false,
				'integrations' => [new RequestIntegration(new NetteRequestFetcher())],
			])->setTransport($transport)->getClient();
			NetteRequestFetcher::bindContainer($client, $container);
			SentrySdk::init($client);

			captureMessage('test');

			Assert::count(1, $transport->events);
			Assert::same('https://' . $name . '.example.com/', $transport->events[0]->getRequest()['url']);
		}
	} finally {
		unset($_SERVER['REQUEST_METHOD']);
	}
});

// Runs SDK RequestIntegration with Nette request

/**
 * @param array<string, mixed> $clientOptions
 * @return array<string, mixed>
 */
function processRequest(array $clientOptions): array
{
	$rawBody = fn (): string => '{"password":"pw"}';
	$httpRequest = new Request(
		new UrlScript('https://example.com/foo?token=secret'),
		[],
		[],
		['PHPSESSID' => 'secret-session'],
		[
			'Authorization' => 'Bearer secret-token',
			'Cookie' => 'PHPSESSID=secret-session',
			'Content-Type' => 'application/json',
			'Content-Length' => '17',
			'X-Custom' => 'custom',
		],
		'POST',
		'192.168.122.1',
		null,
		$rawBody
	);

	$client = ClientBuilder::create($clientOptions + ['default_integrations' => false])->getClient();
	$options = $client->getOptions();
	SentrySdk::init($client); // without RequestIntegration of other fetcher
	$event = Event::createEvent();

	$integration = new RequestIntegration(new NetteRequestFetcher($httpRequest));
	(new ReflectionMethod($integration, 'processEvent'))->invoke($integration, $event, $options);

	return $event->getRequest();
}

// Default options
Toolkit::test(function (): void {
	$request = processRequest([]);

	Assert::same('https://example.com/foo?token=[Filtered]', $request['url']);
	Assert::same('POST', $request['method']);
	Assert::same(['[Filtered]'], $request['headers']['authorization']);
	Assert::same(['custom'], $request['headers']['x-custom']);
	Assert::false(isset($request['headers']['cookie']));
	Assert::same(['PHPSESSID' => '[Filtered]'], $request['cookies']);
	Assert::same(['REMOTE_ADDR' => '192.168.122.1'], $request['env']);
	Assert::same(['password' => '[Filtered]'], $request['data']);
});

// Request body is not collected when disabled
Toolkit::test(function (): void {
	$request = processRequest(['max_request_body_size' => 'never']);

	Assert::false(isset($request['data']));
});

// Restricted data collection
Toolkit::test(function (): void {
	$request = processRequest(['data_collection' => ['user_info' => false, 'cookies' => ['mode' => 'off'], 'http_bodies' => []]]);

	Assert::false(isset($request['cookies']));
	Assert::false(isset($request['data']));
	Assert::false(isset($request['env']));
	Assert::same(['[Filtered]'], $request['headers']['authorization']);
});

// Custom filtered headers
Toolkit::test(function (): void {
	$request = processRequest(['data_collection' => ['http_headers' => ['request' => ['mode' => 'denyList', 'terms' => ['x-custom']]]]]);

	Assert::same(['[Filtered]'], $request['headers']['x-custom']);
});
