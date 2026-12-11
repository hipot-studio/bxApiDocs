<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Activity\Sync;

use Bitrix\Crm\Activity\Provider\Sync;
use Bitrix\Crm\ActivityTable;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\ItemIdentifier;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Not final: a test seam.
 *
 * @internal
 */
class SyncActivityWriter
{
	private const CALLS_STATE = 'SYNC_CALLS';

	/**
	 * @return Result data on success: ['activityId' => int]
	 */
	public function add(ItemIdentifier $owner, int $userId, string $subject): Result
	{
		$result = new Result();

		$fields = [
			'TYPE_ID' => \CCrmActivityType::Provider,
			'PROVIDER_ID' => Sync::PROVIDER_ID,
			'PROVIDER_TYPE_ID' => Sync::TYPE_SYNC,
			'DIRECTION' => \CCrmActivityDirection::Incoming,
			'IS_INCOMING_CHANNEL' => 'Y',
			'COMPLETED' => 'N',
			'SUBJECT' => $subject,
			'AUTHOR_ID' => $userId,
			'RESPONSIBLE_ID' => $userId,
			'SETTINGS' => [
				self::CALLS_STATE => ['FINISHED_COUNT' => 0, 'LAST_FINISHED_AT' => null],
			],
			'BINDINGS' => [
				[
					'OWNER_TYPE_ID' => $owner->getEntityTypeId(),
					'OWNER_ID' => $owner->getEntityId(),
				],
			],
		];

		$activityId = \CCrmActivity::Add($fields, false, true, ['CURRENT_USER' => $userId]);
		if (!$activityId)
		{
			return $result->addError($this->makeLegacyError());
		}

		return $result->setData(['activityId' => (int)$activityId]);
	}

	public function setChatId(int $activityId, int $chatId): Result
	{
		$result = new Result();

		if (!\CCrmActivity::Update($activityId, ['ASSOCIATED_ENTITY_ID' => $chatId], false))
		{
			$result->addError($this->makeLegacyError());
		}

		return $result;
	}

	/**
	 * A system change: no rights are checked, the card is redrawn by the usual pull of the activity.
	 */
	public function setSubject(int $activityId, string $subject): Result
	{
		$result = new Result();

		if (!\CCrmActivity::Update($activityId, ['SUBJECT' => $subject], false))
		{
			$result->addError($this->makeLegacyError());
		}

		return $result;
	}

	/**
	 * A system change: no rights are checked, the card is redrawn by the usual pull of the activity.
	 * An activity created before the state of calls was kept stays without it.
	 */
	public function registerFinishedCall(int $activityId, int $finishedAt): Result
	{
		$result = new Result();

		$row = ActivityTable::getRow([
			'select' => ['SETTINGS'],
			'filter' => ['=ID' => $activityId, '=PROVIDER_ID' => Sync::PROVIDER_ID],
		]);
		if (!$row)
		{
			return $result->addError(ErrorCode::getNotFoundError());
		}

		$settings = is_array($row['SETTINGS']) ? $row['SETTINGS'] : [];
		$state = $settings[self::CALLS_STATE] ?? null;
		if (!is_array($state))
		{
			return $result;
		}

		$settings[self::CALLS_STATE] = [
			'FINISHED_COUNT' => (int)($state['FINISHED_COUNT'] ?? 0) + 1,
			'LAST_FINISHED_AT' => max((int)($state['LAST_FINISHED_AT'] ?? 0), $finishedAt),
		];
		if (!\CCrmActivity::Update($activityId, ['SETTINGS' => $settings], false))
		{
			$result->addError($this->makeLegacyError());
		}

		return $result;
	}

	public function delete(int $activityId): Result
	{
		$result = new Result();

		$errorCount = \CCrmActivity::GetErrorCount();
		if (!\CCrmActivity::Delete($activityId, false))
		{
			$result->addError($this->makeLegacyError($errorCount));
		}

		return $result;
	}

	/**
	 * Add() and Update() clear the errors of CCrmActivity before they check the fields, Delete() does not and
	 * registers none on a veto of an event handler: for it only the messages added after $errorCountBefore count.
	 */
	private function makeLegacyError(int $errorCountBefore = 0): Error
	{
		$messages = array_slice(\CCrmActivity::GetErrorMessages(), $errorCountBefore);
		if (empty($messages))
		{
			return ErrorCode::getGeneralError();
		}

		return new Error(implode('; ', $messages));
	}
}
