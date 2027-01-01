<?php declare(strict_types = 1);

use Contributte\Sentry\Utils\IpAddress;
use Contributte\Tester\Toolkit;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

// IPv4
Toolkit::test(function (): void {
	Assert::same('192.168.122.0', IpAddress::anonymize('192.168.122.1'));
	Assert::same('10.0.0.0', IpAddress::anonymize('10.0.0.255'));
	Assert::same('0.0.0.0', IpAddress::anonymize('0.0.0.0'));
	Assert::same('255.255.255.0', IpAddress::anonymize('255.255.255.255'));
});

// IPv6
Toolkit::test(function (): void {
	Assert::same('2001:db8:85a3::', IpAddress::anonymize('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
	Assert::same('2001:db8:85a3::', IpAddress::anonymize('[2001:db8:85a3::1]'));
	Assert::same('::', IpAddress::anonymize('::1'));
	Assert::same('fe80::', IpAddress::anonymize('fe80::1ff:fe23:4567:890a'));
});

// IPv4-mapped IPv6
Toolkit::test(function (): void {
	Assert::same('192.168.122.0', IpAddress::anonymize('::ffff:192.168.122.1'));
	Assert::same('192.168.122.0', IpAddress::anonymize('::ffff:c0a8:7a01'));
});

// Invalid
Toolkit::test(function (): void {
	Assert::null(IpAddress::anonymize(''));
	Assert::null(IpAddress::anonymize('foo'));
	Assert::null(IpAddress::anonymize('192.168.122'));
	Assert::null(IpAddress::anonymize('256.0.0.1'));
	Assert::null(IpAddress::anonymize('2001:db8::g'));
	Assert::null(IpAddress::anonymize('fe80::1%eth0'));
});

// Node with port
Toolkit::test(function (): void {
	Assert::same('192.0.2.0', IpAddress::anonymizeNode('192.0.2.60:4711'));
	Assert::same('2001:db8:cafe::', IpAddress::anonymizeNode('[2001:db8:cafe::17]:4711'));
	Assert::same('2001:db8:cafe::', IpAddress::anonymizeNode('[2001:db8:cafe::17]'));
	Assert::same('192.0.2.0', IpAddress::anonymizeNode('192.0.2.60'));
	Assert::same('[Filtered]', IpAddress::anonymizeNode('unknown'));
	Assert::same('[Filtered]', IpAddress::anonymizeNode('_hidden'));
});

// Headers
Toolkit::test(function (): void {
	Assert::same([
		'X-Forwarded-For' => ['203.0.113.0, 2001:db8:85a3::, [Filtered]'],
		'x-real-ip' => ['203.0.113.0'],
		'Forwarded' => ['for=192.0.2.0;proto=http, for="2001:db8:cafe::", for=[Filtered]'],
		'CF-Connecting-IP' => ['203.0.113.0'],
		'User-Agent' => ['192.0.2.60'],
	], IpAddress::anonymizeHeaders([
		'X-Forwarded-For' => ['203.0.113.195, 2001:db8:85a3:8d3:1319:8a2e:370:7348, unknown'],
		'x-real-ip' => '203.0.113.195',
		'Forwarded' => ['for=192.0.2.60:4711;proto=http, for="[2001:db8:cafe::17]:4711", for=_hidden'],
		'CF-Connecting-IP' => ['203.0.113.195'],
		'User-Agent' => ['192.0.2.60'],
	]));
});

// Headers of proxies and CDNs
Toolkit::test(function (): void {
	$headers = [
		'X-Forwarded-For',
		'X-Original-Forwarded-For',
		'Forwarded-For',
		'X-Forwarded',
		'X-Vercel-Forwarded-For',
		'X-Real-IP',
		'Client-IP',
		'X-Client-IP',
		'True-Client-IP',
		'X-Cluster-Client-IP',
		'Fastly-Client-IP',
		'Fly-Client-IP',
		'CF-Connecting-IP',
		'CF-Connecting-IPv6',
		'CF-Pseudo-IPv4',
		'X-Azure-ClientIP',
		'X-Azure-SocketIP',
		'X-Envoy-External-Address',
		'X-Remote-IP',
		'Remote-Addr',
		'X-Remote-Addr',
		'X-Remote-Address',
		'X-Original-For',
		'X-Forwarded-For-Original',
		'X-Client-IP-Address',
		'X-ClientAddr',
	];

	foreach ($headers as $header) {
		Assert::same([$header => ['203.0.113.0']], IpAddress::anonymizeHeaders([$header => ['203.0.113.195']]), $header);
	}

	Assert::same(
		['CloudFront-Viewer-Address' => ['203.0.113.0'], 'Forwarded' => ['for="203.0.113.0"']],
		IpAddress::anonymizeHeaders(['CloudFront-Viewer-Address' => ['203.0.113.195:46532'], 'Forwarded' => ['for="203.0.113.195']])
	);

	// Other headers are kept
	$others = [
		'X-Forwarded-Host' => ['192.0.2.60'],
		'X-Forwarded-Proto' => ['https'],
		'Host' => ['192.0.2.60:8080'],
		'X-Zip' => ['12345'],
		'X-Membership' => ['gold'],
		'X-IP-Country' => ['CZ'],
	];
	Assert::same($others, IpAddress::anonymizeHeaders($others));
});

// 6to4 address contains IPv4 address (2002:cb00:71c3:: is 203.0.113.195)
Toolkit::test(function (): void {
	Assert::same('2002:cb00:7100::', IpAddress::anonymize('2002:cb00:71c3:1::1'));
	Assert::same('2003:cb00:71c3::', IpAddress::anonymize('2003:cb00:71c3:1::1'));
});
