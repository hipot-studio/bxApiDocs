<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Provider\Param;

use Bitrix\Call\Call;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Conditions are combined with AND. At least one is required and a given list must not be empty,
 * so an empty list never silently drops its condition.
 */
final class CallFilter
{
	public const ERROR_REQUIRED = 'CALL_FILTER_REQUIRED';
	public const ERROR_EMPTY_LIST = 'CALL_FILTER_EMPTY_LIST';
	public const ERROR_INVALID_ID = 'CALL_FILTER_INVALID_ID';
	public const ERROR_INVALID_STATE = 'CALL_FILTER_INVALID_STATE';

	private const STATES = [
		Call::STATE_NEW,
		Call::STATE_INVITING,
		Call::STATE_ANSWERED,
		Call::STATE_FINISHED,
	];

	/**
	 * @param int[]|null $ids Positive ids; null means no condition.
	 * @param int[]|null $chatIds Positive chat ids; null means no condition. Several chats may cost a table scan.
	 * @param string[]|null $states Values of Call::STATE_*; null means no condition.
	 */
	public function __construct(
		public readonly ?array $ids = null,
		public readonly ?array $chatIds = null,
		public readonly ?array $states = null,
	)
	{
	}

	/**
	 * Successful data contains unique ids, chatIds and states; absent conditions become empty arrays.
	 */
	public function validate(): Result
	{
		$result = new Result();
		if ($this->ids === null && $this->chatIds === null && $this->states === null)
		{
			return $result->addError(new Error('A call filter needs ids, chat ids or states', self::ERROR_REQUIRED));
		}

		$this->validateIds($this->ids, 'ids', $result);
		$this->validateIds($this->chatIds, 'chatIds', $result);
		$this->validateStates($result);
		if (!$result->isSuccess())
		{
			return $result;
		}

		return $result->setData([
			'ids' => array_values(array_unique($this->ids ?? [])),
			'chatIds' => array_values(array_unique($this->chatIds ?? [])),
			'states' => array_values(array_unique($this->states ?? [])),
		]);
	}

	private function validateIds(?array $values, string $parameter, Result $result): void
	{
		if ($values === null)
		{
			return;
		}
		if ($values === [])
		{
			$result->addError($this->emptyListError($parameter));

			return;
		}

		foreach ($values as $value)
		{
			if (!is_int($value) || $value <= 0)
			{
				$result->addError(new Error(
					"The list '{$parameter}' must hold positive integers only",
					self::ERROR_INVALID_ID,
					['parameter' => $parameter],
				));

				return;
			}
		}
	}

	private function validateStates(Result $result): void
	{
		if ($this->states === null)
		{
			return;
		}
		if ($this->states === [])
		{
			$result->addError($this->emptyListError('states'));

			return;
		}

		foreach ($this->states as $state)
		{
			if (!is_string($state) || !in_array($state, self::STATES, true))
			{
				$result->addError(new Error('Unknown call state', self::ERROR_INVALID_STATE, ['parameter' => 'states']));

				return;
			}
		}
	}

	private function emptyListError(string $parameter): Error
	{
		return new Error("The list '{$parameter}' is empty", self::ERROR_EMPTY_LIST, ['parameter' => $parameter]);
	}
}
