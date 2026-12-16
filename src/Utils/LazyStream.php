<?php declare(strict_types = 1);

namespace Contributte\Sentry\Utils;

use Closure;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Stream, which reads its content only when it is accessed for the first time
 */
final class LazyStream implements StreamInterface
{

	use StreamDecoratorTrait;

	/** @phpstan-ignore property.onlyRead (written by StreamDecoratorTrait::__get()) */
	private StreamInterface $stream;

	/**
	 * @param Closure(): ?string $factory
	 */
	public function __construct(private Closure $factory)
	{
		// Unsetting the property forces the first access to go through __get()
		unset($this->stream);
	}

	protected function createStream(): StreamInterface
	{
		return Utils::streamFor(($this->factory)() ?? '');
	}

}
