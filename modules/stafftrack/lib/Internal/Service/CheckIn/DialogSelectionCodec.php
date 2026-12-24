<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\CheckIn;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Json;

final class DialogSelectionCodec
{
	public const MAX_LENGTH = 255;
	private const CHECK_IN_ID_PREFIX = '/^([1-9][0-9]*):(?=\[)/';

	/**
	 * @return list<string>
	 */
	public function normalize(array $dialogIds): array
	{
		$normalized = [];
		foreach ($dialogIds as $dialogId)
		{
			if (!is_scalar($dialogId))
			{
				continue;
			}

			$dialogId = trim((string)$dialogId);
			if ($dialogId === '' || in_array($dialogId, $normalized, true))
			{
				continue;
			}

			$normalized[] = $dialogId;
		}

		return $normalized;
	}

	public function encode(array $dialogIds, ?int $checkInId = null): string
	{
		$prefix = $checkInId === null ? '' : $checkInId . ':';
		$normalized = $this->normalize($dialogIds);
		$encoded = Json::encode($normalized);
		while (strlen($prefix) + strlen($encoded) > self::MAX_LENGTH)
		{
			array_pop($normalized);
			$encoded = Json::encode($normalized);
		}

		return $prefix . $encoded;
	}

	public function getCheckInId(?string $value): ?int
	{
		return $value !== null && preg_match(self::CHECK_IN_ID_PREFIX, $value, $matches) === 1
			? (int)$matches[1]
			: null
		;
	}

	/**
	 * @return list<string>|null
	 */
	public function decode(?string $value): ?array
	{
		if ($value === null)
		{
			return null;
		}

		$value = preg_replace(self::CHECK_IN_ID_PREFIX, '', $value) ?? $value;
		$list = $this->decodeList($value);

		return $this->normalize($list ?? [$value]);
	}

	/**
	 * @return list<string|int|float>|null
	 */
	private function decodeList(string $value): ?array
	{
		try
		{
			$decoded = Json::decode($value);
		}
		catch (ArgumentException)
		{
			return null;
		}

		if (!is_array($decoded) || !array_is_list($decoded))
		{
			return null;
		}

		foreach ($decoded as $item)
		{
			if (!is_string($item) && !is_int($item) && !is_float($item))
			{
				return null;
			}
		}

		return $decoded;
	}
}
