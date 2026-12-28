<?php declare(strict_types = 1);

namespace Contributte\Sentry\Integration;

use Contributte\Sentry\Utils\Helpers;
use Contributte\Sentry\Utils\LazyStream;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\UploadedFile;
use InvalidArgumentException;
use Nette\DI\Container;
use Nette\Http\FileUpload;
use Nette\Http\IRequest;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Sentry\ClientInterface;
use Sentry\Integration\RequestFetcher;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\SentrySdk;
use WeakMap;
use WeakReference;

/**
 * Converts Nette HTTP request into PSR-7 server request, so the Sentry SDK
 * (RequestIntegration) can decide which request data is attached to the event.
 *
 * Without argument, the Nette HTTP request of the active client's DI container is used (SentryExtension binds
 * the container to the client). The SDK processes events of all clients by the RequestIntegration set up first
 * in the process, so the container has to be looked up for every event (e.g. when a container is created for every request).
 *
 * The Nette HTTP request from DI container is used only if it was already created and the script handles
 * an HTTP request (not in CLI), otherwise the request is created from globals (as the SDK does).
 */
class NetteRequestFetcher implements RequestFetcherInterface
{

	/**
	 * Nette HTTP request, DI container with the request or null (container of the active client)
	 */
	protected IRequest|Container|null $source;

	/**
	 * Container is referenced weakly, it holds the client (key), so the entry would never be released in PHP 8.2
	 *
	 * @var WeakMap<ClientInterface, WeakReference<Container>>|null
	 */
	private static ?WeakMap $containers = null;

	/**
	 * Union type is not autowired by Nette DI, so NetteRequestFetcher() does not create the HTTP request
	 */
	public function __construct(IRequest|Container|null $httpRequest = null)
	{
		$this->source = $httpRequest;
	}

	/**
	 * @internal Binds DI container to the client created by SentryExtension
	 */
	public static function bindContainer(ClientInterface $client, Container $container): void
	{
		self::$containers ??= new WeakMap();
		self::$containers[$client] = WeakReference::create($container);
	}

	public function fetchRequest(): ?ServerRequestInterface
	{
		$httpRequest = $this->resolveHttpRequest();

		if ($httpRequest === null) {
			return $this->fetchGlobalRequest();
		}

		try {
			return $this->convertRequest($httpRequest);
		} catch (InvalidArgumentException) {
			// Request is not valid in PSR-7 (e.g. control character in a header), the SDK would drop the whole event
			return null;
		}
	}

	protected function convertRequest(IRequest $httpRequest): ServerRequestInterface
	{
		$serverParams = $_SERVER;
		$remoteAddress = $httpRequest->getRemoteAddress();

		if ($remoteAddress !== null) {
			$serverParams['REMOTE_ADDR'] = $remoteAddress;
		} else {
			unset($serverParams['REMOTE_ADDR']);
		}

		$protocol = is_string($serverParams['SERVER_PROTOCOL'] ?? null)
			? str_replace('HTTP/', '', $serverParams['SERVER_PROTOCOL'])
			: '1.1';

		$request = new ServerRequest(
			$httpRequest->getMethod(),
			$httpRequest->getUrl()->getAbsoluteUrl(),
			$httpRequest->getHeaders(),
			// Raw body is read only if it is collected by the SDK
			new LazyStream(static fn (): ?string => $httpRequest->getRawBody()),
			$protocol,
			$serverParams
		);

		return $request
			->withCookieParams($httpRequest->getCookies())
			->withQueryParams($httpRequest->getUrl()->getQueryParameters())
			->withParsedBody($this->convertParsedBody($httpRequest->getPost()))
			->withUploadedFiles($this->convertFiles($httpRequest->getFiles()));
	}

	protected function resolveHttpRequest(): ?IRequest
	{
		if ($this->source instanceof IRequest) {
			return $this->source;
		}

		$container = $this->source ?? (self::$containers[SentrySdk::getClient()] ?? null)?->get();

		// Nette HTTP request is created in CLI too (e.g. by dependent services), it does not describe the script run
		if ($container === null || !isset($_SERVER['REQUEST_METHOD'])) {
			return null;
		}

		return Helpers::getCreatedService($container, IRequest::class);
	}

	protected function fetchGlobalRequest(): ?ServerRequestInterface
	{
		return (new RequestFetcher())->fetchRequest();
	}

	/**
	 * getPost() returns mixed in older nette/http versions
	 *
	 * @return mixed[]|null
	 */
	protected function convertParsedBody(mixed $post): ?array
	{
		return is_array($post) && $post !== [] ? $post : null;
	}

	/**
	 * @param mixed[] $files
	 * @return mixed[]
	 */
	protected function convertFiles(array $files): array
	{
		$result = [];

		foreach ($files as $key => $file) {
			if ($file instanceof FileUpload) {
				$result[$key] = $this->convertFile($file);
			} elseif (is_array($file)) {
				$result[$key] = $this->convertFiles($file);
			}
		}

		return $result;
	}

	protected function convertFile(FileUpload $file): UploadedFileInterface
	{
		return new UploadedFile(
			$file->getTemporaryFile(),
			$file->getSize(),
			$file->getError(),
			$file->getUntrustedName(),
			$file->isOk() ? $file->getContentType() : null
		);
	}

}
