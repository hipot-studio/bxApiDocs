<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Rest\Service;

use Bitrix\Bizproc\Infrastructure\Rest\Exception\ObserverRestException;

/**
 * Checks the input of the observer methods on the decoded JSON body (getJsonList()->getValues()),
 * not on the request object: the framework coerces scalar types there.
 */
final class ObserverInputValidator
{
	private const USER_ID_PATTERN = '/^[1-9][0-9]*$/D';

	/**
	 * @throws ObserverRestException
	 */
	public function workflowId(array $json): string
	{
		$workflowId = $json['workflowId'] ?? null;
		if (!is_string($workflowId) || trim($workflowId) === '')
		{
			throw ObserverRestException::invalidWorkflowId();
		}

		return $workflowId;
	}

	/**
	 * @return list<int> the ids without duplicates, in the order of the first occurrence
	 * @throws ObserverRestException
	 */
	public function userIds(array $json): array
	{
		$userIds = $json['userIds'] ?? null;
		if (!is_array($userIds) || $userIds === [] || !array_is_list($userIds))
		{
			throw ObserverRestException::invalidUserIds();
		}

		$result = [];
		foreach ($userIds as $userId)
		{
			$id = $this->toUserId($userId);
			if ($id === null)
			{
				throw ObserverRestException::invalidUserIds();
			}
			$result[$id] = $id;
		}

		return array_values($result);
	}

	private function toUserId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (!is_string($value) || !preg_match(self::USER_ID_PATTERN, $value))
		{
			return null;
		}

		// Compared as strings: a cast of a longer number would overflow into a float.
		$max = (string)PHP_INT_MAX;
		$length = strlen($value);
		if ($length > strlen($max) || ($length === strlen($max) && strcmp($value, $max) > 0))
		{
			return null;
		}

		return (int)$value;
	}
}
