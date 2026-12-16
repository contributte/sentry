<?php declare(strict_types = 1);

use Contributte\Sentry\Upload\S3Signer;
use Contributte\Tester\Toolkit;
use Tester\Assert;

require_once __DIR__ . '/../../bootstrap.php';

// Signature (expected value computed by independent AWS Signature V4 implementation)
Toolkit::test(function (): void {
	$signer = new S3Signer('AKID', 'SECRET', 's3.example.com', 'bucket', 'auto', '/prefix/');
	$signed = $signer->sign('file.html', new DateTimeImmutable('2024-01-02 04:04:05', new DateTimeZone('Europe/Prague')));

	Assert::same('https://s3.example.com/bucket/prefix/file.html', $signed['url']);
	Assert::same([
		'Host' => 's3.example.com',
		'X-Amz-Date' => '20240102T030405Z',
		'X-Amz-Content-Sha256' => 'UNSIGNED-PAYLOAD',
		'Authorization' => 'AWS4-HMAC-SHA256 Credential=AKID/20240102/auto/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=0b6aa11476945b9de6905284f216cb8c7c62384d3b0aefbaeb8e945e3ef4c6b8',
		'Content-Type' => 'text/html; charset=utf-8',
	], $signed['headers']);
});

// Without prefix
Toolkit::test(function (): void {
	$signer = new S3Signer('AKID', 'SECRET', 's3.example.com', 'bucket');

	Assert::same('https://s3.example.com/bucket/file.html', $signer->sign('file.html')['url']);
});

// Date is computed for every request (long-running processes)
Toolkit::test(function (): void {
	$signer = new S3Signer('AKID', 'SECRET', 's3.example.com', 'bucket');
	$date = gmdate('Ymd\THis\Z');

	Assert::same('20240102T030405Z', $signer->sign('file.html', new DateTimeImmutable('2024-01-02 03:04:05 UTC'))['headers']['X-Amz-Date']);
	Assert::true($signer->sign('file.html')['headers']['X-Amz-Date'] >= $date);
});
