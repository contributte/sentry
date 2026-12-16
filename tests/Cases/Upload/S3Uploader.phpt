<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\Runtime\UploadException;
use Contributte\Sentry\Upload\S3Uploader;
use Contributte\Tester\Toolkit;
use Tester\Assert;
use Tester\Environment;
use Tests\Fixtures\HttpS3Signer;

require_once __DIR__ . '/../../bootstrap.php';

if (!extension_loaded('curl')) {
	Environment::skip('Requires ext-curl');
}

$testDir = __DIR__ . '/../../tmp/' . getmypid();

// Find free port
$socket = stream_socket_server('tcp://127.0.0.1:0');
assert($socket !== false);
$port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);

// Start fake S3 server
$process = proc_open(
	[PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../Fixtures/s3-server.php'],
	[['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
	$pipes,
	null,
	['S3_SERVER_DIR' => $testDir]
);
assert(is_resource($process));
register_shutdown_function(fn () => proc_terminate($process));

for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
	usleep(100000);
}

if (!proc_get_status($process)['running'] || @fsockopen('127.0.0.1', $port) === false) {
	Assert::fail(sprintf('Fake S3 server is not running on port %d', $port));
}

function createFile(string $name): string
{
	$file = __DIR__ . '/../../tmp/' . getmypid() . '/' . $name;
	file_put_contents($file, '<html>bluescreen</html>');

	return $file;
}

function createUploader(int $port, int $timeout = 10): S3Uploader
{
	return new S3Uploader(new HttpS3Signer('AKID', 'SECRET', '127.0.0.1:' . $port, 'bucket'), $timeout);
}

// Successful upload
Toolkit::test(function () use ($port, $testDir): void {
	ob_start();
	$uploaded = createUploader($port)->upload(createFile('200.html'));
	$output = ob_get_clean();

	Assert::same(sprintf('http://127.0.0.1:%d/bucket/200.html', $port), $uploaded['url']);
	Assert::same('', $output); // response is not printed
	Assert::same("PUT\n<html>bluescreen</html>", file_get_contents($testDir . '/request-200'));
});

// HTTP error
Toolkit::test(function () use ($port): void {
	Assert::exception(
		static fn () => createUploader($port)->upload(createFile('403.html')),
		UploadException::class,
		'Upload failed with HTTP status 403'
	);
});

// Timeout
Toolkit::test(function () use ($port): void {
	Assert::exception(
		static fn () => createUploader($port, 1)->upload(createFile('200-3.html')),
		UploadException::class,
		'Cannot upload: %a%'
	);
});

// Missing file
Toolkit::test(function () use ($port): void {
	Assert::exception(
		static fn () => createUploader($port)->upload('/not/existing/file.html'),
		UploadException::class,
		'Cannot read file: /not/existing/file.html'
	);
});
