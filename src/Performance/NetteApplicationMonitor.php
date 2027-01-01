<?php declare(strict_types = 1);

namespace Contributte\Sentry\Performance;

use Contributte\Sentry\Exception\LogicalException;
use Contributte\Sentry\Exception\Runtime\PerformanceException;
use Nette\Application\Application;
use Nette\Application\Request;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\SentrySdk;
use function Sentry\continueTrace;
use function Sentry\startTransaction;

class NetteApplicationMonitor
{

	public function __construct(
		private IRequest $request,
		private ?IResponse $response = null,
	)
	{
	}

	public function onRequest(Application $application, Request $request): void
	{
		// Request::Forward is not available in nette/application 3.1
		if ($request->isMethod('FORWARD')) {
			return;
		}

		$scope = SentrySdk::getIsolationScope();

		$transaction = $scope->getTransaction();

		// Transaction of the previous request is already finished in long-running processes
		if ($transaction !== null && $transaction->getEndTimestamp() === null) {
			// Forwarded request may have any method (e.g. Presenter::restoreRequest()), it is a part of the running transaction
			if (count($application->getRequests()) > 1) {
				return;
			}

			throw new PerformanceException('Transaction already started');
		}

		// Continue incoming trace (sentry-trace and baggage headers) and update propagation context
		$context = continueTrace(
			$this->request->getHeader('sentry-trace') ?? '',
			$this->request->getHeader('baggage') ?? ''
		);
		$context->setOp('nette.request');
		// Parameters come from URL, so they may be arrays (e.g. ?do[]=foo)
		$action = $request->getParameter('action');
		$signal = $request->getParameter('do');
		$context->setName(sprintf(
			'%s %s %s',
			$request->getPresenterName(),
			is_string($action) ? $action : 'unknown',
			is_string($signal) ? $signal : ''
		));
		$context->setStartTimestamp(microtime(true));

		// URL and parameters are filtered according to the data_collection option
		$options = SentrySdk::getClient()->getOptions();
		$tags = ['http.method' => $this->request->getMethod()];
		$url = HttpUrlCollector::collect($options, $this->request->getUrl()->getAbsoluteUrl());

		if ($url !== null) {
			$tags['http.url'] = $url;
		}

		$context->setTags($tags);

		$parameters = (new KeyValueDataFilter($options->getDataCollection()->getUrlQueryParams()))->filterKeyValueData($request->getParameters());

		if ($parameters !== null) {
			$context->setData(['http.parameters' => $parameters]);
		}

		$scope->setSpan(startTransaction($context));
	}

	/**
	 * End of main tracing transaction
	 */
	public function onShutdown(): void
	{
		$transaction = SentrySdk::getIsolationScope()->getTransaction();

		if ($transaction === null) {
			return;
		}

		// Status code allows the SDK to discard transactions by trace_ignore_status_codes option (e.g. 404)
		if ($this->response !== null) {
			$transaction->setHttpStatus($this->response->getCode());
		}

		$transaction->finish();
	}

	public function hook(Application $application, string $hook): void
	{
		switch ($hook) {
			case 'onRequest':
				$application->onRequest[] = function (Application $application, Request $request): void {
					$this->onRequest($application, $request);
				};
				break;

			case 'onShutdown':
				$application->onShutdown[] = function (Application $application): void {
					$this->onShutdown();
				};
				break;

			default:
				throw new LogicalException('Unknown hook');
		}
	}

}
