<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Repository;

use Bitrix\AiAssistant\Trigger\Dto\RegisterTriggerDto;
use Bitrix\AiAssistant\Trigger\Dto\TriggerMainInfoDto;
use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;
use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartStatusEnum;
use Bitrix\AiAssistant\Trigger\Model\ProgressTriggerTable;
use Bitrix\AiAssistant\Trigger\Model\RestartTriggerTable;
use Bitrix\AiAssistant\Trigger\Model\TriggerTable;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Data\UpdateResult;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ORM\Query\Query;

class TriggerRepository
{
	public function __construct(
		protected AccessRepository $accessRepository
	)
	{
	}

	public function getAllClasses(): array
	{
		return TriggerTable::query()
			->setSelect([
				'CLASS_FOR_WORK'
			])
			->fetchAll();
	}

	public function getByClass(string $className): int
	{
		$triggerData = TriggerTable::query()
			->setSelect([
				'ID'
			])
			->where('CLASS_FOR_WORK', '=', $className)
			->fetch()
		;

		if (empty($triggerData['ID']))
		{
			return 0;
		}

		return (int)$triggerData['ID'];
	}

	public function getByCode(string $code): ?int
	{
		$row = TriggerTable::query()
			->setSelect(['ID'])
			->where('CODE', '=', $code)
			->fetch();

		if (empty($row['ID']))
		{
			return null;
		}

		return (int)$row['ID'];
	}

	public function add(RegisterTriggerDto $triggerDto): int
	{
		$result = TriggerTable::add(
			$this->getDataByRegisterDto($triggerDto)
		);

		$id = $result->getId();
		if (!empty($id) && is_int($id))
		{
			return $id;
		}

		return 0;
	}

	public function update(int $triggerId, RegisterTriggerDto $triggerDto): UpdateResult
	{
		return TriggerTable::update($triggerId, $this->getDataByRegisterDto($triggerDto));
	}

	/**
	 * @throws \Exception
	 */
	public function deleteById(int $id): DeleteResult
	{
		return TriggerTable::delete($id);
	}

	/**
	 * @return list<array{
	 * ID: string,
	 * CLASS_FOR_WORK: string,
	 * MODULE_NAME: string,
	 * RESTART_RULE: string,
	 * RESTART_TIME_VALUE: string,
	 * ENABLE_USER_LOCK: string,
	 * PRIORITY: string,
	 * USER_LOCK_TIME: string,
	 * ENABLE_CONCURRENCY_LOCK: string,
	 * CONCURRENCY_LOCK_TIME: string,
	 * URL_MATCH_TYPE: string,
	 * RESTART_FIRST_START: string,
	 * RESTART_LAST_UPDATE: DateTime,
	 * RESTART_NEXT_START: DateTime
	 * }>
	 */
	public function getForUser(int $userId, ModulesEnum $module): array
	{
		return $this->getEligibleQueryForUser($userId, $module)->fetchAll();
	}

	/**
	 * Same eligibility query as getForUser() (SQL guard, restart conditions,
	 * priority ordering), narrowed to the given trigger codes. Used by the
	 * isolated welcome entry point of RunnerService.
	 *
	 * @param string[] $codes
	 */
	public function getForUserByCodes(int $userId, array $codes): array
	{
		if (empty($codes))
		{
			return [];
		}

		return $this->getEligibleQueryForUser($userId, ModulesEnum::ALL)
			->whereIn('CODE', $codes)
			->fetchAll()
		;
	}

	/**
	 * Registration probe for the empty-selection branch of getForUserByCodes():
	 * checks that at least one of the codes is registered, active and accessible
	 * to the user, ignoring the progress/restart eligibility guard. Lets the
	 * caller tell "not registered yet" apart from "excluded by the user's own
	 * progress".
	 *
	 * @param string[] $codes
	 */
	public function hasAvailableForUserByCodes(int $userId, array $codes): bool
	{
		if (empty($codes))
		{
			return false;
		}

		$row = $this->getBaseQueryForUser($userId)
			->setSelect(['ID'])
			->whereIn('CODE', $codes)
			->where($this->getModuleCondition(ModulesEnum::ALL))
			->setLimit(1)
			->fetch()
		;

		return !empty($row);
	}

	private function getEligibleQueryForUser(int $userId, ModulesEnum $module): Query
	{
		return $this->getBaseQueryForUser($userId)
			->where(
				(new ConditionTree())
					->logic(ConditionTree::LOGIC_OR)
					->where('TRIGGER_PROGRESS_WITH_USER.USER_ID', '=', $userId)
					->whereNull('TRIGGER_PROGRESS_WITH_USER.USER_ID')
			)
			->where(
				(new ConditionTree())
					->logic(ConditionTree::LOGIC_OR)
					->whereNull('TRIGGER_RESTART_WITH_USER.USER_ID')
					->where(
						(new ConditionTree())
							->where('TRIGGER_RESTART_WITH_USER.STATUS', '=', RestartStatusEnum::InProgress->value)
							->where('TRIGGER_RESTART_WITH_USER.NEXT_START', '<=', (new DateTime())->toUserTime())
					)
			)
			->where(
				$this->getRestartCondition()
			)
			->where(
				$this->getModuleCondition($module)
			)
		;
	}

	private function getBaseQueryForUser(int $userId): Query
	{
		return TriggerTable::query()
			->setSelect([
				'ID',
				'CLASS_FOR_WORK',
				'MODULE_NAME',
				'RESTART_RULE',
				'RESTART_TIME_VALUE',
				'ENABLE_USER_LOCK',
				'USER_LOCK_TIME',
				'ENABLE_CONCURRENCY_LOCK',
				'CONCURRENCY_LOCK_TIME',
				'URL_MATCH_TYPE',
				'PRIORITY',
				'RESTART_FIRST_START' => 'TRIGGER_RESTART_WITH_USER.FIRST_START',
				'RESTART_LAST_UPDATE' => 'TRIGGER_RESTART_WITH_USER.LAST_UPDATE',
				'RESTART_NEXT_START' => 'TRIGGER_RESTART_WITH_USER.NEXT_START',
			])
			->registerRuntimeField(new Reference(
				'TRIGGER_RESTART_WITH_USER',
				RestartTriggerTable::class,
				Join::on('this.ID', 'ref.TRIGGER_ID')
					->where('ref.USER_ID', '=', $userId),
				['join_type' => Join::TYPE_LEFT]
			))
			->registerRuntimeField(new Reference(
				'TRIGGER_PROGRESS_WITH_USER',
				ProgressTriggerTable::class,
				Join::on('this.ID', 'ref.TRIGGER_ID')
					->where('ref.USER_ID', '=', $userId),
				['join_type' => Join::TYPE_LEFT]
			))
			->where('IS_ACTIVE', '=', 1)
			->whereIn('ID', $this->accessRepository->getCodesForUserGroup($userId))
			->setGroup(['ID', 'PRIORITY'])
			->setOrder([
				'PRIORITY' => 'DESC',
				'ID' => 'DESC'
			])
		;
	}

	private function getModuleCondition(ModulesEnum $module): ConditionTree
	{
		$condition = (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->where('TRIGGER_MODULE.MODULE', '=', $module->value)
		;

		if ($module !== ModulesEnum::ALL)
		{
			$condition->where('TRIGGER_MODULE.MODULE', '=', ModulesEnum::ALL->value);
		}

		return $condition;
	}

	private function getRestartCondition(): ConditionTree
	{
		return (new ConditionTree())
			->logic(ConditionTree::LOGIC_OR)
			->where(
				(new ConditionTree())
					->whereNotNull('RESTART_RULE')
					->where(
						(new ConditionTree())
							->logic(ConditionTree::LOGIC_OR)
							->whereNull('TRIGGER_PROGRESS_WITH_USER.STATUS')
							->whereIn(
								'TRIGGER_PROGRESS_WITH_USER.STATUS',
								[
									ProgressStatusEnum::Started->value,
									ProgressStatusEnum::InProgress->value,
									ProgressStatusEnum::Completed->value,
									ProgressStatusEnum::Click->value,
									ProgressStatusEnum::Cancelled->value,
								]
							)
					)
					->where(
						(new ConditionTree())
							->logic(ConditionTree::LOGIC_OR)
							->whereNull('TRIGGER_RESTART_WITH_USER.STATUS')
							->where('TRIGGER_RESTART_WITH_USER.STATUS', '=', RestartStatusEnum::InProgress->value)
					)
			)
			->where(
				(new ConditionTree())
					->whereNull('RESTART_RULE')
					->whereNull('TRIGGER_PROGRESS_WITH_USER.STATUS')
			)
		;
	}

	public function getBasicDataByProgressId(int $progressId): array
	{
		$result = TriggerTable::query()
			->setSelect([
				'ID',
				'CLASS_FOR_WORK',
				'MODULE_NAME',
				'RESTART_RULE',
				'RESTART_TIME_VALUE',
				'USER_ID' => 'TRIGGER_PROGRESS.USER_ID',
				'STATUS' => 'TRIGGER_PROGRESS.STATUS',
			])
			->where('TRIGGER_PROGRESS.ID', '=', $progressId)
			->fetch()
		;

		if (empty($result))
		{
			return [];
		}

		return $result;
	}

	public function inactivate(int $triggerId): void
	{
		TriggerTable::update(
			$triggerId,
			[
				'IS_ACTIVE' => false
			]
		);
	}

	public function toActive(int $triggerId): void
	{
		TriggerTable::update(
			$triggerId,
			[
				'IS_ACTIVE' => true
			]
		);
	}

	public function getMainInfoByClassName(string $className): ?TriggerMainInfoDto
	{
		return $this->fetchMainInfo('CLASS_FOR_WORK', $className);
	}

	public function getMainInfoByCode(string $code): ?TriggerMainInfoDto
	{
		return $this->fetchMainInfo('CODE', $code);
	}

	private function fetchMainInfo(string $field, string $value): ?TriggerMainInfoDto
	{
		$triggerData = TriggerTable::query()
			->setSelect([
				'ID',
				'CODE',
				'CLASS_FOR_WORK',
				'MODULE_NAME',
				'IS_ACTIVE',
				'RESTART_RULE',
				'RESTART_TIME_VALUE',
				'ENABLE_USER_LOCK',
				'USER_LOCK_TIME',
				'ENABLE_CONCURRENCY_LOCK',
				'CONCURRENCY_LOCK_TIME',
			])
			->where($field, '=', $value)
			->fetch()
		;

		return empty($triggerData) ? null : TriggerMainInfoDto::fromArray($triggerData);
	}

	protected function getDataByRegisterDto(RegisterTriggerDto $triggerDto): array
	{
		return [
			'CODE' => $triggerDto->code,
			'CLASS_FOR_WORK' => $triggerDto->className,
			'MODULE_NAME' => $triggerDto->moduleName,
			'RESTART_RULE' => $triggerDto->restartRule?->value,
			'RESTART_TIME_VALUE' => $triggerDto->restartTimeValue,
			'ENABLE_USER_LOCK' => $triggerDto->enableUserLock,
			'USER_LOCK_TIME' => $triggerDto->userLockTime,
			'ENABLE_CONCURRENCY_LOCK' => $triggerDto->enableConcurrencyLock,
			'CONCURRENCY_LOCK_TIME' => $triggerDto->concurrencyLockTime,
			'IS_ACTIVE' => $triggerDto->isActive,
			'PRIORITY' => $triggerDto->priority,
			'URL_MATCH_TYPE' => $triggerDto->urlMatchType->value,
		];
	}
}
