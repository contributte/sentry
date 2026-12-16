<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Contributte\Sentry\Utils\Helpers;
use Nette\DI\Container;
use Nette\Http\Session;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;

class NetteSessionIntegration extends BaseIntegration
{

	/**
	 * @param bool $sendData Send session data, otherwise only names of session sections are sent
	 * @param bool $sendId Send session ID as a tag (session ID is a credential, use with caution)
	 */
	public function __construct(
		protected Container $context,
		protected bool $sendData = false,
		protected bool $sendId = false,
	)
	{
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		$session = Helpers::getCreatedService($this->context, Session::class);

		// There is no session or it is closed
		if ($session === null || !$session->isStarted()) {
			return $event;
		}

		// @see https://github.com/nette/http/blob/v3.1/src/Http/Session.php
		/** @var array<string, mixed> $sessionData */
		$sessionData = $_SESSION['__NF']['DATA'] ?? []; // @phpstan-ignore-line
		$data = [];

		foreach (array_keys($sessionData) as $section) {
			if ($this->sendData) {
				$data[$section] = iterator_to_array($session->getSection($section)->getIterator());
			} else {
				$data['sections'][] = $section;
			}
		}

		$this->addBreadcrumb($event, 'nette_session', 'Nette Session', $data);

		if ($this->sendId && PHP_SAPI !== 'cli') {
			$event->setTag($session->getName(), $session->getId());
		}

		return $event;
	}

}
