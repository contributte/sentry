<?php declare(strict_types = 1);

// Runs in a separate process (see SentryLogger.fatal.phpt), prints values of the sent events

use Contributte\Sentry\Tracy\SentryLogger;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Integration\FatalErrorListenerIntegration;
use Sentry\SentrySdk;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Tracy\Debugger;

require_once __DIR__ . '/../../vendor/autoload.php';

[, $error, $order, $integration] = $argv;

$initSentry = static function () use ($integration): void {
	SentrySdk::init(ClientBuilder::create([
		'dsn' => 'https://fakefakefake@fakefake.ingest.sentry.io/12345678',
		'default_integrations' => false,
		'integrations' => $integration === 'listener' ? [new FatalErrorListenerIntegration()] : [],
	])->setTransport(new class implements TransportInterface {

		public function send(Event $event): Result
		{
			$exception = $event->getExceptions()[0];
			echo 'EVENT: ' . ($exception->getMechanism()?->isHandled() === false ? 'unhandled ' : 'handled ') . $exception->getValue() . "\n";

			return new Result(ResultStatus::success(), $event);
		}

		public function close(?int $timeout = null): Result
		{
			return new Result(ResultStatus::success());
		}

	})->getClient());
};

if ($order === 'sentry-first') {
	$initSentry();
}

ini_set('display_errors', '0');
Debugger::enable(Debugger::Production);
Debugger::setLogger(new SentryLogger());

if ($order === 'tracy-first') {
	$initSentry();
}

if ($error === 'memory') {
	ini_set('memory_limit', '16M');
	echo strlen(str_repeat('x', 64 * 1024 * 1024));
} elseif ($error === 'output') {
	// Tracy is not able to set the status code, which triggers a silenced warning
	echo "output\n";
	flush();
	eval('class Foo {} class Foo {}');
} elseif ($error === 'compile') {
	eval('class Foo {} class Foo {}');
} elseif ($error === 'logged') {
	// Another error logged before the fatal one
	Debugger::log(new ErrorException('foo', 0, E_ERROR, __FILE__, 1));
	eval('class Foo {} class Foo {}');
}
