<?php declare(strict_types = 1);

use Contributte\Sentry\Exception\Runtime\UploadException;
use Contributte\Sentry\Integration\S3UploadIntegration;
use Contributte\Sentry\Upload\S3Uploader;
use Contributte\Tester\Toolkit;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Tester\Assert;
use Tests\Fixtures\ServiceContainer;
use Tracy\Debugger;

require_once __DIR__ . '/../../bootstrap.php';

function processUpload(?S3Uploader $uploader, ?Throwable $exception = new RuntimeException('foo')): Event
{
	$container = new ServiceContainer([
		'S3Uploader' => $uploader,
	]);

	$event = Event::createEvent();
	$event->setTag('foo', 'bar');

	$hint = EventHint::fromArray($exception !== null ? ['exception' => $exception] : []);
	$event = (new S3UploadIntegration($container))->setup(Mockery::mock(ClientInterface::class), $event, $hint);
	Assert::type(Event::class, $event);

	return $event;
}

$logDirectory = __DIR__ . '/../../tmp/' . getmypid();

// Bluescreen is rendered and uploaded
Toolkit::test(function () use ($logDirectory): void {
	Debugger::$logDirectory = $logDirectory;

	$uploader = Mockery::mock(S3Uploader::class);
	$uploader->shouldReceive('upload')
		->once()
		->withArgs(function (string $file) use ($logDirectory): bool {
			Assert::true(str_starts_with($file, $logDirectory . '/exception-'));
			Assert::contains('foo', (string) file_get_contents($file));

			return true;
		})
		->andReturn(['url' => 'https://s3.example.com/bucket/exception.html']);

	$event = processUpload($uploader);

	Assert::same(['foo' => 'bar', 'tracy_file' => 'https://s3.example.com/bucket/exception.html'], $event->getTags());
	Mockery::close();
});

// Failed upload does not drop event
Toolkit::test(function () use ($logDirectory): void {
	Debugger::$logDirectory = $logDirectory;

	$uploader = Mockery::mock(S3Uploader::class);
	$uploader->shouldReceive('upload')->andThrow(new UploadException('Upload failed'));

	Assert::same(['foo' => 'bar'], processUpload($uploader)->getTags());
});

// Unexpected error does not drop event
Toolkit::test(function () use ($logDirectory): void {
	Debugger::$logDirectory = $logDirectory;

	$uploader = Mockery::mock(S3Uploader::class);
	$uploader->shouldReceive('upload')->andThrow(new TypeError('Unexpected'));

	Assert::same(['foo' => 'bar'], processUpload($uploader)->getTags());
});

// No log directory
Toolkit::test(function (): void {
	Debugger::$logDirectory = null;

	$uploader = Mockery::mock(S3Uploader::class);
	$uploader->shouldNotReceive('upload');

	Assert::same(['foo' => 'bar'], processUpload($uploader)->getTags());
	Mockery::close();
});

// No exception
Toolkit::test(function () use ($logDirectory): void {
	Debugger::$logDirectory = $logDirectory;

	$uploader = Mockery::mock(S3Uploader::class);
	$uploader->shouldNotReceive('upload');

	Assert::same(['foo' => 'bar'], processUpload($uploader, null)->getTags());
	Mockery::close();
});

// No uploader
Toolkit::test(function (): void {
	Assert::same(['foo' => 'bar'], processUpload(null)->getTags());
});
