<?php declare(strict_types = 1);

// Fake S3 server for tests (php -S), path /<bucket>/<status>[-<sleep>].html
// Requests are stored to S3_SERVER_DIR directory
$name = basename((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '.html');
[$status, $sleep] = explode('-', $name . '-0');

if ((int) $sleep > 0) {
	sleep((int) $sleep);
}

file_put_contents((string) getenv('S3_SERVER_DIR') . '/request-' . $name, $_SERVER['REQUEST_METHOD'] . "\n" . file_get_contents('php://input'));
http_response_code((int) $status);
echo 'response body';
