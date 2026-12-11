<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\AI;

use Bitrix\AI\Context;
use Bitrix\Main\Web\Json;
use CCrmOwnerType;

/** @internal */
final class SummaryOwnerMetadata
{
	/** @return array{int, int}|null */
	public static function fromAdditionalInfo(array $info): ?array
	{
		$hasType = array_key_exists('targetOwnerTypeId', $info);
		$hasId = array_key_exists('targetOwnerId', $info);
		if (!$hasType && !$hasId)
		{
			return [0, 0];
		}

		return self::positivePair($info['targetOwnerTypeId'] ?? null, $info['targetOwnerId'] ?? null);
	}

	/** @return array{int, int}|null */
	public static function fromContext(?Context $context): ?array
	{
		$parameters = $context?->getParameters();
		$info = is_array($parameters)
			? (array_key_exists('additionalInfo', $parameters) ? $parameters['additionalInfo'] : [])
			: null
		;

		return is_array($info) ? self::fromAdditionalInfo($info) : null;
	}

	/** @return array{int, int}|null */
	public static function fromPackedContext(?string $packed): ?array
	{
		if ($packed === null || $packed === '')
		{
			return null;
		}
		try
		{
			return self::fromContext(Context::unpack($packed));
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/** @return array{int, int}|null */
	public static function resolve(?string $result, ?array $context, bool $hasContext = false): ?array
	{
		if ($hasContext && $context === null)
		{
			return null;
		}
		if ($result === null || $result === '')
		{
			return $context;
		}
		try
		{
			$data = Json::decode($result);
		}
		catch (\Throwable)
		{
			return null;
		}
		if (!is_array($data))
		{
			return null;
		}
		if (!array_key_exists('targetOwnerTypeId', $data) && !array_key_exists('targetOwnerId', $data))
		{
			return $context;
		}
		$pair = self::positivePair($data['targetOwnerTypeId'] ?? null, $data['targetOwnerId'] ?? null);

		return $pair !== null && ($context === null || $context === $pair) ? $pair : null;
	}

	/** @return array{int, int}|null */
	public static function fromHistoricalResult(string $json): ?array
	{
		return self::resolve($json, null);
	}

	private static function positivePair(mixed $typeId, mixed $id): ?array
	{
		return is_int($typeId) && is_int($id) && $id > 0 && CCrmOwnerType::isCorrectEntityTypeId($typeId)
			? [$typeId, $id]
			: null;
	}
}
