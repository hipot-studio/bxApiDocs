<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Vibecodeconnector\Internal\Service\Vibecode\AbstractMicroserviceClient;
use Bitrix\Vibecodeconnector\Public\Dto\AiSubscriptionState;

final class AiLimitsClient extends AbstractMicroserviceClient
{
	public const MAX_USER_IDS = 50;
	public const TIMEOUT_SECONDS = 2;
	public const ERROR_INVALID_USER_IDS = 'AI_LIMITS_INVALID_USER_IDS';
	public const ERROR_TOO_MANY_USER_IDS = 'AI_LIMITS_TOO_MANY_USER_IDS';

	private const ACTION_USER_GET = 'aiLimits.user.get';
	private const ACTION_PORTAL_GET = 'aiLimits.portal.get';

	public function fetchUsers(string $memberId, array $bitrixUserIds): Result
	{
		if (count($bitrixUserIds) > self::MAX_USER_IDS)
		{
			return $this->errorResult(
				'No more than ' . self::MAX_USER_IDS . ' user ids are allowed per request',
				self::ERROR_TOO_MANY_USER_IDS,
			);
		}

		$userIds = $this->normalizeUserIds($bitrixUserIds);
		if ($userIds === null)
		{
			return $this->errorResult('User ids must be a non-empty list of positive integers', self::ERROR_INVALID_USER_IDS);
		}

		return $this->performRequest(self::ACTION_USER_GET, [
			'memberId' => $memberId,
			'bitrixUserIds' => $userIds,
		]);
	}

	public function fetchPortal(string $memberId, AiSubscriptionState $subscription): Result
	{
		return $this->performRequest(self::ACTION_PORTAL_GET, [
			'memberId' => $memberId,
			'subscription' => $subscription->toArray(),
		]);
	}

	public function getHttpClientParameters(): array
	{
		return array_replace(parent::getHttpClientParameters(), [
			'socketTimeout' => self::TIMEOUT_SECONDS,
			'streamTimeout' => self::TIMEOUT_SECONDS,
		]);
	}

	/**
	 * @return int[]|null
	 */
	private function normalizeUserIds(array $bitrixUserIds): ?array
	{
		if ($bitrixUserIds === [])
		{
			return null;
		}

		$userIds = [];
		foreach ($bitrixUserIds as $bitrixUserId)
		{
			$userId = is_int($bitrixUserId) || is_string($bitrixUserId)
				? filter_var($bitrixUserId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
				: false;
			if ($userId === false)
			{
				return null;
			}

			$userIds[] = $userId;
		}

		return $userIds;
	}

	private function errorResult(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}
}
