<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Contributte\Sentry\Upload\S3Uploader;
use Nette\DI\Container;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Throwable;
use Tracy\Debugger;
use Tracy\Logger;

class S3UploadIntegration extends BaseIntegration
{

	public function __construct(protected Container $context)
	{
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		// Uploader is created on demand (it is not used before an error occurs)
		try {
			$uploader = $this->context->getByType(S3Uploader::class, false);
		} catch (Throwable) {
			return $event;
		}

		// Required services are missing
		if (!$uploader instanceof S3Uploader) {
			return $event;
		}

		$exception = $hint->exception;

		// No exception
		if (!$exception instanceof Throwable) {
			return $event;
		}

		$logDirectory = Debugger::$logDirectory;

		// Bluescreen cannot be rendered without log directory
		if ($logDirectory === null || !is_dir($logDirectory)) {
			return $event;
		}

		// Event processor must never throw, otherwise the whole event is dropped by the SDK
		try {
			// Use logger from Tracy to calculate filename
			$logger = new Logger($logDirectory, Debugger::$email, Debugger::getBlueScreen());
			$file = $logger->getExceptionFile($exception);

			// Render bluescreen to file (unless it was rendered by Tracy already)
			if (!is_file($file)) {
				Debugger::getBlueScreen()->renderToFile($exception, $file);
			}

			$uploaded = $uploader->upload($file);
			$event->setTag('tracy_file', $uploaded['url']);
		} catch (Throwable) {
			// Do nothing
		}

		return $event;
	}

}
