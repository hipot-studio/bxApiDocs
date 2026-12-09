<?php

namespace Bitrix\Main\Mail\Sender;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Mail\Internal\SenderTable;
use Bitrix\Main\Result;

class AdministrativeDeleter
{
	/**
	 * Deletes exactly one sender through the native ORM cleanup path.
	 *
	 * @param int $senderId Sender primary key.
	 * @param array{moduleId:string,id:?int}|null $expectedParent Current parent coordinates, if checked.
	 * @return Result
	 */
	public function delete(int $senderId, ?array $expectedParent = null): Result
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return (new Result())->addError(new Error('Access denied.', 'ACCESS_DENIED'));
		}
		if (
			$expectedParent !== null
			&& (
				count($expectedParent) !== 2
				|| !array_key_exists('moduleId', $expectedParent)
				|| !is_string($expectedParent['moduleId'])
				|| !array_key_exists('id', $expectedParent)
				|| ($expectedParent['id'] !== null && !is_int($expectedParent['id']))
			)
		)
		{
			return (new Result())->addError(new Error('Cannot delete sender.', 'INVALID_PARAMS'));
		}

		try
		{
			if ($senderId <= 0 || $this->readSender($senderId) === null)
			{
				return (new Result())->addError(new Error('Sender not found.', 'SENDER_NOT_FOUND'));
			}

			$deleteResult = $expectedParent === null
				? $this->deleteSender($senderId)
				: $this->deleteSender($senderId, $expectedParent)
			;
			if (!$deleteResult->isSuccess())
			{
				if ($deleteResult->getError()?->getCode() === 'SENDER_RELATION_CHANGED')
				{
					return (new Result())->addError(new Error('Cannot delete sender.', 'SENDER_RELATION_CHANGED'));
				}

				return (new Result())->addError(new Error('Cannot delete sender.', 'SENDER_DELETE_FAILED'));
			}
		}
		catch (\Throwable)
		{
			return (new Result())->addError(new Error('Cannot delete sender.', 'SENDER_DELETE_FAILED'));
		}

		return new Result();
	}

	protected function readSender(int $senderId): ?array
	{
		return SenderTable::getByPrimary($senderId, ['select' => ['ID']])->fetch() ?: null;
	}

	protected function deleteSender(int $senderId, ?array $expectedParent = null): Result
	{
		return SenderTable::delete($senderId, $expectedParent);
	}
}
