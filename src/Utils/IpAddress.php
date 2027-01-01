<?php declare(strict_types = 1);

namespace Contributte\Sentry\Utils;

class IpAddress
{

	/**
	 * Headers, which may contain client IP address (every proxy or CDN uses its own one),
	 * e.g. X-Forwarded-For, X-Real-IP, CF-Connecting-IPv6, X-Azure-ClientIP, Forwarded, Remote-Addr
	 */
	private const HEADERS = '#(^|-)(ip|ip-address|ipv4|ipv6|clientip|socketip|clientaddr|forwarded|forwarded-for|forwarded-for-original|original-for|remote-addr|(client|external|remote|source|viewer)-address)$#D';

	// 6to4 address contains IPv4 address in the 3rd to 6th byte
	private const IPV6_6TO4_PREFIX = "\x20\x02";

	private const IPV4_MAPPED_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

	/**
	 * Anonymize IP address by zeroing its host part.
	 * IPv4 keeps /24 (last octet is zeroed), IPv6 keeps /48 (last 80 bits are zeroed),
	 * IPv4-mapped IPv6 address is anonymized as IPv4 address, 6to4 address (2002::/16) keeps /40 (i.e. /24 of IPv4).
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

		$length = strlen($packed);
		$kept = match (true) {
			$length === 4 => 3,
			str_starts_with($packed, self::IPV6_6TO4_PREFIX) => 5,
			default => 6,
		};

		$anonymized = inet_ntop(str_pad(substr($packed, 0, $kept), $length, "\x00"));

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

			if (preg_match(self::HEADERS, $name) !== 1) {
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
				// Quote may be unterminated
				'#(for=)("[^"]*"|[^;,]*)#i',
				static function (array $m): string {
					$quote = str_starts_with($m[2], '"') ? '"' : '';

					return $m[1] . $quote . self::anonymizeNode(trim($m[2], '"')) . $quote;
				},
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
