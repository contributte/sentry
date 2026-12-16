<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

class DummyTransport implements TransportInterface
{

	/** @var Event[] */
	public array $events = [];

	public function send(Event $event): Result
	{
		$this->events[] = $event;

		return new Result(ResultStatus::success(), $event);
	}

	public function close(?int $timeout = null): Result
	{
		return new Result(ResultStatus::success());
	}

}
