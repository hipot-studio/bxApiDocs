<?php

namespace Bitrix\Main\Mail\Smtp;

use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Web\IpAddress;

/** @internal */
final class PublicEndpointResolver
{
	/*
	 * IpAddress::isPrivate() validates with FILTER_FLAG_GLOBAL_RANGE, which since PHP 8.2.0 also rejects
	 * the shared, documentation and benchmark IPv4 ranges, IPv4-mapped IPv6 and Teredo. What it lets through
	 * and what is still no public mail server is listed here.
	 */

	// RFC 5771 multicast: not a unicast server address.
	private const MULTICAST = '224.0.0.0/4';

	/*
	 * IPv6 prefixes that carry an embedded IPv4 address, so the packets may end up at that IPv4 host,
	 * e.g. loopback.
	 */
	private const IPV4_EMBEDDING_IPV6_PREFIXES = [
		// RFC 2765 IPv4-translated
		['::ffff:0:0:0', 96],
		// RFC 4291 IPv4-compatible (deprecated)
		['::', 96],
		// RFC 6052 well-known NAT64 prefix
		['64:ff9b::', 96],
		// RFC 8215 local-use NAT64 prefix
		['64:ff9b:1::', 48],
		// RFC 3056 6to4: bits 16-47 carry the IPv4 address of the relay target
		['2002::', 16],
	];

	private readonly \Closure $lookup;

	public function __construct(?callable $lookup = null, private readonly ?bool $enforced = null)
	{
		$this->lookup = $lookup !== null
			? \Closure::fromCallable($lookup)
			: static fn(string $host): array|false => self::lookupAddresses($host)
		;
	}

	public function isEnforced(): bool
	{
		return $this->enforced ?? ModuleManager::isModuleInstalled('bitrix24');
	}

	/**
	 * Resolves the host and accepts it only when every A and AAAA record is public.
	 * The returned socket host pins the connection to the checked address; `socketHosts` lists every
	 * checked address, IPv4 first, so that a transport may fall back to the next one when a connection
	 * is refused without resolving the name again.
	 */
	public function resolvePublicEndpoint(string $host): Result
	{
		$result = new Result();
		$host = mb_strtolower(trim(rtrim(trim($host), '.'), '[]'));
		if ($host === '')
		{
			return $this->reject($result);
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false)
		{
			$addresses = [$host];
		}
		else
		{
			$addresses = ($this->lookup)($host);
		}

		if (!is_array($addresses) || $addresses === [])
		{
			return $this->reject($result);
		}

		foreach ($addresses as $address)
		{
			if (!is_string($address) || !$this->isPublic($address))
			{
				return $this->reject($result);
			}
		}

		$addresses = $this->orderAddresses($addresses);
		$socketHosts = array_map(
			static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
			$addresses,
		);

		return $result->setData([
			'host' => $host,
			'ip' => $addresses[0],
			'socketHost' => $socketHosts[0],
			'addresses' => $addresses,
			'socketHosts' => $socketHosts,
		]);
	}

	private function isPublic(string $address): bool
	{
		$ip = new IpAddress($address);
		if ($ip->isPrivate())
		{
			return false;
		}

		if ($ip->isIPv4())
		{
			return !$ip->matchRange(self::MULTICAST);
		}

		return !$this->embedsIpv4($address);
	}

	private function embedsIpv4(string $address): bool
	{
		$packed = inet_pton($address);
		if ($packed === false || strlen($packed) !== 16)
		{
			return true;
		}

		foreach (self::IPV4_EMBEDDING_IPV6_PREFIXES as [$prefix, $length])
		{
			$bytes = intdiv($length, 8);
			if (strncmp($packed, inet_pton($prefix), $bytes) === 0)
			{
				return true;
			}
		}

		return false;
	}

	private function orderAddresses(array $addresses): array
	{
		$ipv4 = [];
		$ipv6 = [];
		foreach ($addresses as $address)
		{
			if ((new IpAddress($address))->isIPv4())
			{
				$ipv4[] = $address;
			}
			else
			{
				$ipv6[] = $address;
			}
		}

		return array_merge($ipv4, $ipv6);
	}

	private static function lookupAddresses(string $host): array|false
	{
		$addresses = @gethostbynamel($host) ?: [];
		$records = @dns_get_record($host, DNS_AAAA);
		foreach (is_array($records) ? $records : [] as $record)
		{
			if (is_string($record['ipv6'] ?? null))
			{
				$addresses[] = $record['ipv6'];
			}
		}

		return $addresses !== [] ? array_values(array_unique($addresses)) : false;
	}

	private function reject(Result $result): Result
	{
		return $result->addError(new Error('Mail server endpoint is not a public IP address'));
	}
}
