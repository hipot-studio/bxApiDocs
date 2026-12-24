<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable;
use Bitrix\AiAssistant\Trigger\Model\TriggerTable;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\Entity\Base;

class ProgressRepository
{
	public function setProgress(int $progressId, ProgressStatusEnum $statusEnum): UpdateResult
	{
		return ProgressTriggerTable::update(
			$progressId,
			[
				'STATUS' => $statusEnum->value,
				'DATE_EDIT' => new DateTime(),
			]
		);
	}

	public function delete(int $progressId): void
	{
		ProgressTriggerTable::delete($progressId);
	}

	public function start(TriggerInitDto $triggerInitDto): ?int
	{
		$result = ProgressTriggerTable::add([
			'USER_ID' => $triggerInitDto->userId,
			'TRIGGER_ID' => $triggerInitDto->triggerId,
			'DATE_START' => new DateTime(),
			'DATE_EDIT' => new DateTime(),
			'STATUS' => ProgressStatusEnum::Started->value,
		]);

		$id = $result->getId();
		if ($result->isSuccess() && !empty($id) && is_int($id))
		{
			return $id;
		}

		return null;
	}

	public function getCurrentTriggerForUser(int $userId): array
	{
		$trigger = ProgressTriggerTable::query()
			->setSelect([
				'PROGRESS_ID' => 'ID',
				'ID_TRIGGER' => 'TRIGGER_INNER_JOIN.ID',
				'CLASS_FOR_WORK' => 'TRIGGER_INNER_JOIN.CLASS_FOR_WORK',
				'MODULE_NAME' => 'TRIGGER_INNER_JOIN.MODULE_NAME',
				'TRIGGER_CLASS_FOR_WORK' => 'TRIGGER_INNER_JOIN.CLASS_FOR_WORK',
				'ENABLE_USER_LOCK' => 'TRIGGER_INNER_JOIN.ENABLE_USER_LOCK',
				'USER_LOCK_TIME' => 'TRIGGER_INNER_JOIN.USER_LOCK_TIME',
				'RESTART_RULE' => 'TRIGGER_INNER_JOIN.RESTART_RULE',
				'RESTART_TIME_VALUE' => 'TRIGGER_INNER_JOIN.RESTART_TIME_VALUE',
				'DATE_START',
				'STATUS',
				'TRIGGER_ID',
				'USER_ID',
			])
			->registerRuntimeField(
				new Reference(
					'TRIGGER_INNER_JOIN',
					TriggerTable::class,
					Join::on('this.TRIGGER_ID', 'ref.ID')
						->where('ref.IS_ACTIVE', '=', 1),
					['join_type' => Join::TYPE_INNER]
				)
			)
			->where('USER_ID', '=', $userId)
			->setOrder(['ID' => 'DESC'])
			->fetch()
		;

		if (empty($trigger))
		{
			return [];
		}

		return $trigger;
	}

	public function getDataForBlockedUsers(array $triggerIds, int $userId): array
	{
		if (empty($triggerIds))
		{
			return [];
		}

		$subQuery = ProgressTriggerTable::query()
			->setSelect([
				'TRIGGER_ID',
				'LATEST_TRIGGER' => new ExpressionField('LATEST_TRIGGER', 'MAX(%s)', 'ID')
			])
			->whereIn('TRIGGER_ID', $triggerIds)
			->where('USER_ID', '<>', $userId)
			->setGroup(['TRIGGER_ID'])
		;

		$result = ProgressTriggerTable::query()
			->setSelect([
				'STATUS',
				'DATE_START',
				'TRIGGER_ID',
				'USER_ID',
			])
			->registerRuntimeField(
				new Reference(
					'LATEST_TRIGGER_PROGRESS',
					Base::getInstanceByQuery($subQuery),
					['=this.TRIGGER_ID' => 'ref.TRIGGER_ID', '=this.ID' => 'ref.LATEST_TRIGGER'],
					['join_type' => Join::TYPE_INNER]
				)
			)
			->whereIn('STATUS', [
				ProgressStatusEnum::Started->value,
				ProgressStatusEnum::InProgress->value,
			])
			->fetchAll()
		;

		if (empty($result))
		{
			return [];
		}

		return $result;
	}

	public function getTriggerStartCount(int $triggerId, int $userId): int
	{
		$result = ProgressTriggerTable::query()
			->setSelect([
				'COUNTS' => new ExpressionField(
					'COUNTS_ID',
					"COUNT(%s)",
					'ID'
				)
			])
			->where('USER_ID', '=', $userId)
			->where('TRIGGER_ID', '=', $triggerId)
			->fetch();

		if (empty($result['COUNTS']))
		{
			return 0;
		}

		return (int)$result['COUNTS'];
	}

	public function getCountProgressForUser(int $userId): int
	{
		$result = ProgressTriggerTable::query()
			->setSelect([
				'COUNTS' => new ExpressionField(
					'COUNTS_ID',
					"COUNT(%s)",
					'ID'
				)
			])
			->where('USER_ID', '=', $userId)
			->whereIn(
				'STATUS',
				[
					ProgressStatusEnum::Started->value,
					ProgressStatusEnum::InProgress->value,
					ProgressStatusEnum::Click->value,
					ProgressStatusEnum::Completed->value,
					ProgressStatusEnum::Cancelled->value,
				]
			)
			->fetch();

		if (empty($result['COUNTS']))
		{
			return 0;
		}

		return (int)$result['COUNTS'];
	}

	public function hasProgressForUserInStatus(int $userId, string $actionName, ProgressStatusEnum $statusEnum): bool
	{
		$result = ProgressTriggerTable::query()
			->setSelect(['ID'])
			->where('USER_ID', '=', $userId)
			->where('STATUS', '=', $statusEnum->value)
			->where('TRIGGER_INNER_JOIN.CLASS_FOR_WORK', '=', $actionName)
			->registerRuntimeField(
				new Reference(
					'TRIGGER_INNER_JOIN',
					TriggerTable::class,
					Join::on('this.TRIGGER_ID', 'ref.ID'),
					['join_type' => Join::TYPE_INNER]
				)
			)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch();

		return !empty($result);
	}

	public function rejectTrigger(int $userId, int $triggerId): void
	{
		ProgressTriggerTable::add([
			'USER_ID' => $userId,
			'TRIGGER_ID' => $triggerId,
			'DATE_START' => new DateTime(),
			'DATE_EDIT' => new DateTime(),
			'STATUS' => ProgressStatusEnum::Rejected->value,
		]);
	}

	public function recordReopen(int $userId, int $triggerId): void
	{
		ProgressTriggerTable::add([
			'USER_ID' => $userId,
			'TRIGGER_ID' => $triggerId,
			'DATE_START' => new DateTime(),
			'DATE_EDIT' => new DateTime(),
			'STATUS' => ProgressStatusEnum::Reopened->value,
		]);
	}

	public function getTriggerIdByProgressId(int $progressId, int $userId): ?int
	{
		$row = ProgressTriggerTable::query()
			->setSelect(['TRIGGER_ID'])
			->where('ID', '=', $progressId)
			->where('USER_ID', $userId)
			->fetch();

		if (empty($row['TRIGGER_ID']))
		{
			return null;
		}

		return (int)$row['TRIGGER_ID'];
	}
}
