<?php declare(strict_types = 1);

use Contributte\Sentry\Integration\NetteHttpIntegration;
use Contributte\Tester\Toolkit;
use Nette\DI\Container;
use Nette\Http\IRequest;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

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

	$container = Mockery::mock(Container::class);
	$container->shouldReceive('getByType')
		->with(IRequest::class, false)
		->andReturn($httpRequest);

	$client = ClientBuilder::create($clientOptions + ['default_integrations' => false])->getClient();
	$event = Event::createEvent();
	$event->setRequest(['url' => 'https://example.com/replaced', 'data' => 'replaced']);

	$integration = new NetteHttpIntegration($container);
	$event = $integration->setup($client, $event, EventHint::fromArray([]));
	Assert::type(Event::class, $event);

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

// No http request
Toolkit::test(function (): void {
	$container = Mockery::mock(Container::class);
	$container->shouldReceive('getByType')
		->with(IRequest::class, false)
		->andReturn(null);

	$client = ClientBuilder::create(['default_integrations' => false])->getClient();
	$event = Event::createEvent();

	$event = (new NetteHttpIntegration($container))->setup($client, $event, EventHint::fromArray([]));
	Assert::type(Event::class, $event);
	Assert::same([], $event->getRequest());
});
