<?php declare(strict_types = 1);

namespace Tests\Fixtures;

use Contributte\Sentry\Upload\S3Signer;
use DateTimeInterface;

/**
 * Signs requests for local plain HTTP server
 */
class HttpS3Signer extends S3Signer
{

	/**
	 * @return array{url: string, headers: array<string,string>}
	 */
	public function sign(string $path, ?DateTimeInterface $date = null): array
	{
		$signed = parent::sign($path, $date);
		$signed['url'] = 'http://' . substr($signed['url'], strlen('https://'));

		return $signed;
	}

}
