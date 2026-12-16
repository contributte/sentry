<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Nette\Application\Application;
use Nette\DI\Container;
use Sentry\Breadcrumb;
use Sentry\ClientInterface;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Event;
use Sentry\EventHint;

class NetteApplicationIntegration extends BaseIntegration
{

	public function __construct(protected Container $context)
	{
	}

	public function setup(ClientInterface $client, Event $event, EventHint $hint): ?Event
	{
		$application = $this->context->getByType(Application::class, false);

		// There is no application
		if (!$application instanceof Application) {
			return $event;
		}

		// Parameters come from URL (route and query), so they are filtered like URL query parameters
		$filter = new KeyValueDataFilter($client->getOptions()->getDataCollection()->getUrlQueryParams());

		foreach ($application->getRequests() as $n => $request) {
			$data = [
				'method' => $request->getMethod(),
				'presenter' => $request->getPresenterName(),
			];

			$params = $filter->filterKeyValueData($request->getParameters());

			if ($params !== null) {
				$data['params'] = $params;
			}

			// Request::Varying and Request::Restored are not available in nette/application 3.1
			if ($request->hasFlag('varying')) {
				$data['flag'] = 'varying';
			} elseif ($request->hasFlag('restored')) {
				$data['flag'] = 'restored';
			}

			$event->setBreadcrumb(
				array_merge(
					$event->getBreadcrumbs(),
					[
						new Breadcrumb(
							Breadcrumb::LEVEL_INFO,
							Breadcrumb::TYPE_HTTP,
							'nette_application_request',
							sprintf('Nette Application Request #%s', $n + 1),
							$data
						),
					]
				)
			);
		}

		return $event;
	}

}
