<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

final class OfficeNetworkMatcher
{
	private const BITS_IN_BYTE = 8;
	private const IPV4_BYTES = 4;
	private const IPV6_SITE_PREFIX_BITS = 64;

	/**
	 * @param list<string> $networks
	 */
	public function findMatch(string $address, array $networks): ?string
	{
		$packed = self::pack($address);
		if ($packed === null)
		{
			return null;
		}

		foreach ($networks as $network)
		{
			if (self::contains($network, $packed))
			{
				return $network;
			}
		}

		return null;
	}

	public function matches(string $address, string $network): bool
	{
		$packed = self::pack($address);

		return $packed !== null && self::contains($network, $packed);
	}

	public function isPrivate(string $address): bool
	{
		$address = trim($address);
		if (self::pack($address) === null)
		{
			return false;
		}

		return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
	}

	public function normalizeAddress(string $address): ?string
	{
		$packed = self::pack($address);

		return $packed === null ? null : (inet_ntop($packed) ?: null);
	}

	public function networkOf(string $address): ?string
	{
		$packed = self::pack($address);
		if ($packed === null)
		{
			return null;
		}

		if (strlen($packed) === self::IPV4_BYTES)
		{
			return inet_ntop($packed) ?: null;
		}

		$prefixBytes = intdiv(self::IPV6_SITE_PREFIX_BITS, self::BITS_IN_BYTE);
		$prefix = substr($packed, 0, $prefixBytes) . str_repeat("\0", strlen($packed) - $prefixBytes);
		$network = inet_ntop($prefix);

		return $network === false ? null : $network . '/' . self::IPV6_SITE_PREFIX_BITS;
	}

	public function normalizeNetwork(string $network): ?string
	{
		$network = trim($network);

		if (str_contains($network, '/'))
		{
			$subnet = self::parseSubnet($network);

			return $subnet === null ? null : inet_ntop($subnet[0]) . '/' . $subnet[1];
		}

		if (str_contains($network, '-'))
		{
			$range = self::parseRange($network);

			return $range === null ? null : inet_ntop($range[0]) . '-' . inet_ntop($range[1]);
		}

		return $this->normalizeAddress($network);
	}

	/**
	 * @return list<string>
	 */
	public function normalizeNetworks(mixed $networks): array
	{
		if (!is_array($networks))
		{
			return [];
		}

		$normalized = [];
		foreach ($networks as $network)
		{
			$network = is_string($network) ? $this->normalizeNetwork($network) : null;
			if ($network !== null)
			{
				$normalized[$network] = $network;
			}
		}

		return array_values($normalized);
	}

	private static function contains(string $network, string $packed): bool
	{
		$network = trim($network);

		if (str_contains($network, '/'))
		{
			$subnet = self::parseSubnet($network);

			return $subnet !== null && self::subnetContains($subnet[0], $subnet[1], $packed);
		}

		if (str_contains($network, '-'))
		{
			$range = self::parseRange($network);

			return $range !== null
				&& strlen($range[0]) === strlen($packed)
				&& strcmp($packed, $range[0]) >= 0
				&& strcmp($packed, $range[1]) <= 0
			;
		}

		return self::pack($network) === $packed;
	}

	/**
	 * @return array{0: string, 1: int}|null
	 */
	private static function parseSubnet(string $network): ?array
	{
		[$subnet, $bits] = array_map('trim', explode('/', $network, 2));
		$packed = self::pack($subnet);

		if (
			$packed === null
			|| preg_match('/^[0-9]+$/D', $bits) !== 1
			|| (int)$bits > strlen($packed) * self::BITS_IN_BYTE
		)
		{
			return null;
		}

		return [$packed, (int)$bits];
	}

	/**
	 * @return array{0: string, 1: string}|null
	 */
	private static function parseRange(string $network): ?array
	{
		[$from, $to] = explode('-', $network, 2);
		$packedFrom = self::pack($from);
		$packedTo = self::pack($to);

		if (
			$packedFrom === null
			|| $packedTo === null
			|| strlen($packedFrom) !== strlen($packedTo)
			|| strcmp($packedFrom, $packedTo) > 0
		)
		{
			return null;
		}

		return [$packedFrom, $packedTo];
	}

	private static function subnetContains(string $subnet, int $bits, string $packed): bool
	{
		if (strlen($subnet) !== strlen($packed))
		{
			return false;
		}

		$fullBytes = intdiv($bits, self::BITS_IN_BYTE);
		if (strncmp($packed, $subnet, $fullBytes) !== 0)
		{
			return false;
		}

		$restBits = $bits % self::BITS_IN_BYTE;
		if ($restBits === 0)
		{
			return true;
		}

		$mask = (0xFF << (self::BITS_IN_BYTE - $restBits)) & 0xFF;

		return (ord($packed[$fullBytes]) & $mask) === (ord($subnet[$fullBytes]) & $mask);
	}

	private static function pack(string $address): ?string
	{
		$address = trim($address);
		if (filter_var($address, FILTER_VALIDATE_IP) === false)
		{
			return null;
		}

		$packed = inet_pton($address);

		return $packed === false ? null : $packed;
	}
}
