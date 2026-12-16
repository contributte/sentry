<?php declare(strict_types = 1);

namespace Contributte\Sentry\Utils;

class IpAddress
{

	// Headers, which may contain client IP address
	private const HEADERS = ['x-forwarded-for', 'x-real-ip', 'forwarded', 'client-ip', 'x-client-ip', 'true-client-ip', 'cf-connecting-ip'];

	private const IPV4_MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

	/**
	 * Anonymize IP address by zeroing its host part.
	 * IPv4 keeps /24 (last octet is zeroed), IPv6 keeps /48 (last 80 bits are zeroed),
	 * IPv4-mapped IPv6 address is anonymized as IPv4 address.
	 *
	 * @return string|null Anonymized IP address or null if input is not a valid IP address
	 */
	public static function anonymize(string $ipAddress): ?string
	{
		// Strip brackets from IPv6 addresses (e.g. [::1] -> ::1)
		if (str_starts_with($ipAddress, '[') && str_ends_with($ipAddress, ']')) {
			$ipAddress = substr($ipAddress, 1, -1);
		}

		if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
			return null;
		}

		$packed = inet_pton($ipAddress);

		if ($packed === false) {
			return null;
		}

		// IPv4-mapped IPv6 address (e.g. ::ffff:192.168.122.1)
		if (strlen($packed) === 16 && str_starts_with($packed, self::IPV4_MAPPED_PREFIX)) {
			$packed = substr($packed, 12);
		}

		$mask = strlen($packed) === 4
			? str_repeat("\xff", 3) . "\x00"
			: str_repeat("\xff", 6) . str_repeat("\x00", 10);

		$anonymized = inet_ntop($packed & $mask);

		return $anonymized === false ? null : $anonymized;
	}

	/**
	 * Anonymize IP address with optional port (e.g. 192.0.2.60:4711, [2001:db8::1]:4711),
	 * invalid value (e.g. "unknown", obfuscated identifier) is replaced by [Filtered]
	 */
	public static function anonymizeNode(string $node): string
	{
		if (preg_match('#^\[(.+)\](?::\d+)?$#', $node, $m) === 1 || preg_match('#^([\d.]+):\d+$#', $node, $m) === 1) {
			$node = $m[1];
		}

		return self::anonymize($node) ?? '[Filtered]';
	}

	/**
	 * Anonymize IP addresses in headers (e.g. X-Forwarded-For, Forwarded), other headers are kept
	 *
	 * @param array<mixed> $headers Header name => value or list of values
	 * @return array<mixed>
	 */
	public static function anonymizeHeaders(array $headers): array
	{
		foreach ($headers as $key => $values) {
			$name = strtolower((string) $key);

			if (!in_array($name, self::HEADERS, true)) {
				continue;
			}

			// Original key is kept, otherwise the header would be duplicated
			$headers[$key] = array_map(
				static fn (mixed $value): mixed => is_string($value) ? self::anonymizeHeader($name, $value) : $value,
				is_array($values) ? $values : [$values]
			);
		}

		return $headers;
	}

	private static function anonymizeHeader(string $name, string $value): string
	{
		// Forwarded: for=192.0.2.60;proto=http, for="[2001:db8:cafe::17]:4711"
		if ($name === 'forwarded') {
			return (string) preg_replace_callback(
				'#(for=)("?)([^;,"]*)\2#i',
				static fn (array $m): string => $m[1] . $m[2] . self::anonymizeNode($m[3]) . $m[2],
				$value
			);
		}

		// X-Forwarded-For: 203.0.113.195, 70.41.3.18
		return implode(', ', array_map(
			static fn (string $node): string => self::anonymizeNode(trim($node)),
			explode(',', $value)
		));
	}

}
