<?php declare(strict_types = 1);

namespace Contributte\Sentry\Upload;

use Contributte\Sentry\Exception\Runtime\UploadException;

class S3Uploader
{

	/**
	 * @param int $timeout Upload timeout in seconds, the upload runs synchronously during error handling
	 */
	public function __construct(
		private S3Signer $signer,
		private int $timeout = 10,
	)
	{
	}

	/**
	 * @return array{url: string}
	 */
	public function upload(string $file): array
	{
		$filename = basename($file);
		$signed = $this->signer->sign($filename);

		// Prepare vars
		$headers = [];
		foreach ($signed['headers'] as $key => $value) {
			$headers[] = sprintf('%s:%s', $key, $value);
		}

		$url = $signed['url'];

		if ($url === '') {
			throw new UploadException('Invalid signed URL');
		}

		// Read file
		$content = @file_get_contents($file);

		if ($content === false) {
			throw new UploadException(sprintf('Cannot read file: %s', $file));
		}

		$curl = curl_init();

		if ($curl === false) {
			throw new UploadException('Cannot initialize cURL');
		}

		curl_setopt_array($curl, [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_MAXREDIRS => 10,
			CURLOPT_TIMEOUT => $this->timeout,
			CURLOPT_CONNECTTIMEOUT => $this->timeout,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_CUSTOMREQUEST => 'PUT',
			CURLOPT_POSTFIELDS => $content,
			CURLOPT_HTTPHEADER => $headers,
		]);

		$response = curl_exec($curl);
		$error = curl_error($curl);
		$statusCode = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

		if ($response === false) {
			throw new UploadException(sprintf('Cannot upload: %s', $error));
		}

		if ($statusCode < 200 || $statusCode >= 300) {
			throw new UploadException(sprintf('Upload failed with HTTP status %d', $statusCode));
		}

		return ['url' => $url];
	}

}
