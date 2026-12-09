<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Workflow\Entity;

use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Observers of a workflow: the source of the rows of WorkflowUserTable the observers get.
 *
 * Fields:
 * <ul>
 * <li> USER_ID int mandatory
 * <li> WORKFLOW_ID string(32) mandatory
 * <li> ADDED_BY int optional default 0
 * <li> ADDED_AT datetime mandatory
 * </ul>
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowObserver_Query query()
 * @method static EO_WorkflowObserver_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowObserver_Result getById($id)
 * @method static EO_WorkflowObserver_Result getList(array $parameters = [])
 * @method static EO_WorkflowObserver_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowObserver createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowObserver_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowObserver wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Entity\EO_WorkflowObserver_Collection wakeUpCollection($rows)
 */
final class WorkflowObserverTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	public const ERROR_WRONG_PARAMS = 'WORKFLOW_OBSERVER_WRONG_PARAMS';
	public const ERROR_WORKFLOW_NOT_FOUND = 'WORKFLOW_OBSERVER_WORKFLOW_NOT_FOUND';

	private const ADDED_MEMORY_LIMIT = 1000;

	/** @var array<string, true> processes the observers were added to in this process */
	private static array $addedInPass = [];

	/** The memory of this process hit its limit: any process may have got observers. */
	private static bool $addedInPassOverflow = false;

	public static function getTableName(): string
	{
		return 'b_bp_workflow_observer';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('USER_ID'))
				->configurePrimary()
			,
			(new StringField('WORKFLOW_ID'))
				->configureSize(32)
				->configurePrimary()
			,
			(new IntegerField('ADDED_BY'))
				->configureDefaultValue(0)
			,
			(new DatetimeField('ADDED_AT'))
				->configureRequired()
			,
			(new Reference(
				'WORKFLOW_STATE',
				WorkflowStateTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.ID')
			)),
		];
	}

	/**
	 * @return list<int>
	 */
	public static function getUserIds(string $workflowId): array
	{
		$rows = static::query()
			->setSelect(['USER_ID'])
			->where('WORKFLOW_ID', $workflowId)
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['USER_ID'], $rows);
	}

	/**
	 * Adds the observer to the process and syncs his participant row only; a repeated addition keeps the first one.
	 *
	 * @internal Storage API: the caller checks the rights and validates the user.
	 */
	public static function addObserver(string $workflowId, int $userId, int $addedBy = 0): Result
	{
		$result = static::checkPair($workflowId, $userId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$addResult = static::addInsertIgnore([
			'WORKFLOW_ID' => $workflowId,
			'USER_ID' => $userId,
			'ADDED_BY' => $addedBy,
			'ADDED_AT' => new DateTime(),
		]);
		if (!$addResult->isSuccess())
		{
			return $result->addErrors($addResult->getErrors());
		}
		static::rememberAddedInPass($workflowId);

		WorkflowUserTable::syncObserver($workflowId, $userId);
		WorkflowFilterTable::addByWorkflowId($workflowId);

		return $result;
	}

	/**
	 * Removes the observer from the process and syncs his participant row only; a missing pair is no error.
	 *
	 * @internal Storage API: the caller checks the rights and validates the user.
	 */
	public static function removeObserver(string $workflowId, int $userId): Result
	{
		$result = static::checkPair($workflowId, $userId);
		if (!$result->isSuccess())
		{
			return $result;
		}

		static::deleteByFilter([
			'=WORKFLOW_ID' => $workflowId,
			'=USER_ID' => $userId,
		]);

		WorkflowUserTable::syncObserver($workflowId, $userId);

		return $result;
	}

	/**
	 * Remembers that observers were added to the process in this process. The memory is limited: once the limit
	 * is reached nothing is forgotten silently, the memory overflows instead and then answers for any process.
	 *
	 * @internal
	 */
	public static function rememberAddedInPass(string $workflowId): void
	{
		if (self::$addedInPassOverflow || isset(self::$addedInPass[$workflowId]))
		{
			return;
		}

		if (count(self::$addedInPass) >= self::ADDED_MEMORY_LIMIT)
		{
			self::$addedInPass = [];
			self::$addedInPassOverflow = true;

			return;
		}

		self::$addedInPass[$workflowId] = true;
	}

	/**
	 * Whether observers may have been added to the process in this process: false only when they surely were not.
	 *
	 * @internal
	 */
	public static function wasAddedInPass(string $workflowId): bool
	{
		return self::$addedInPassOverflow || isset(self::$addedInPass[$workflowId]);
	}

	/**
	 * @param list<string> $workflowIds
	 */
	public static function deleteByWorkflowIds(array $workflowIds): void
	{
		if (!$workflowIds)
		{
			return;
		}

		static::deleteByFilter(['@WORKFLOW_ID' => $workflowIds]);
	}

	private static function checkPair(string $workflowId, int $userId): Result
	{
		$result = new Result();

		if ($workflowId === '' || $userId <= 0)
		{
			return $result->addError(new Error('Some parameter is wrong.', self::ERROR_WRONG_PARAMS));
		}

		if (!WorkflowStateTable::exists($workflowId))
		{
			return $result->addError(new Error('Workflow is not found.', self::ERROR_WORKFLOW_NOT_FOUND));
		}

		return $result;
	}
}
