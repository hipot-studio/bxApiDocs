<?php

namespace Bitrix\Tasks\Kanban;

use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Collection;
use Bitrix\Main\Type\DateTime;
use Bitrix\Tasks\Helper\Sort;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Internals\Task\SortingTable;
use Bitrix\Tasks\Internals\TaskTable as Task;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Tasks\Provider\Exception\InvalidGroupByException;
use Bitrix\Tasks\Provider\TaskList;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Internal\EntityTable;
use Bitrix\Tasks\Util\User;
use Bitrix\Tasks\V2\Internal\DI\Container;
use CTaskMembers;
use CTasks;
use CUserOptions;
use Exception;
use TasksException;

Loc::loadMessages(__FILE__);

/**
 * Class StagesTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Stages_Query query()
 * @method static EO_Stages_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Stages_Result getById($id)
 * @method static EO_Stages_Result getList(array $parameters = [])
 * @method static EO_Stages_Entity getEntity()
 * @method static \Bitrix\Tasks\Kanban\Stage createObject($setDefaultValues = true)
 * @method static \Bitrix\Tasks\Kanban\StagesCollection createCollection()
 * @method static \Bitrix\Tasks\Kanban\Stage wakeUpObject($row)
 * @method static \Bitrix\Tasks\Kanban\StagesCollection wakeUpCollection($rows)
 */
class StagesTable extends DataManager
{
	public const MY_PLAN_VERSION = '6';

	/**
	 * System type of stages (new, in progress, etc.).
	 * Separated from other stages - timeline's stages, sprint's stages.
	 *
	 * @see TimeLineTable::getStages()
	 */
	public const SYS_TYPE_NEW = 'NEW';
	public const SYS_TYPE_PROGRESS = 'WORK';
	public const SYS_TYPE_REVIEW = 'REVIEW';
	public const SYS_TYPE_FINISH = 'FINISH';
	public const SYS_TYPE_DEFAULT = 'NEW';

	public const SYS_TYPE_NEW_COLOR = '00C4FB';
	public const SYS_TYPE_PROGRESS_COLOR = self::DEF_COLOR_STAGE;
	public const SYS_TYPE_FINISH_COLOR = '75D900';

	/**
	 * Default colors.
	 */
	public const DEF_COLOR_STAGE = '47D1E2';
	public const DEF_COLOR_STAGE_WORK_IN_PROGRESS = '9DCF00';
	public const DEF_COLOR_STAGE_REVIEW = 'FFA801';

	/**
	 * Allowed work modes.
	 */
	public const WORK_MODE_GROUP = 'G';
	public const WORK_MODE_USER = 'U';
	public const WORK_MODE_TIMELINE = 'P';
	public const WORK_MODE_ACTIVE_SPRINT = 'A';

	private static array $systemStages = [];

	/**
	 * Disable linked for these users.
	 */
	private static array $disableLink = [];

	/**
	 * Disable pin for these users.
	 */
	private static array $disablePin = [];

	/**
	 * Disable pin for these users.
	 */
	private static string $mode = 'G';

	/**
	 * @var array
	 */
	private static array $cache = [];

	public static function getTableName(): string
	{
		return 'b_tasks_stages';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),
			(new StringField('TITLE')),
			(new IntegerField('SORT')),
			(new StringField('COLOR')),
			(new StringField('SYSTEM_TYPE')),
			(new IntegerField('ENTITY_ID')),
			(new StringField('ENTITY_TYPE')),
			(new ArrayField('ADDITIONAL_FILTER'))
				->configureSerializationPhp(),
			(new ArrayField('TO_UPDATE'))
				->configureSerializationPhp(),
			(new StringField('TO_UPDATE_ACCESS')),
		];
	}

	public static function checkWorkMode(string $mode): bool
	{
		return $mode === self::WORK_MODE_GROUP
			|| $mode === self::WORK_MODE_USER
			|| $mode === self::WORK_MODE_TIMELINE
			|| $mode === self::WORK_MODE_ACTIVE_SPRINT
		;
	}

	public static function setWorkMode(string $mode): void
	{
		if (self::checkWorkMode($mode))
		{
			self::$mode = $mode;
		}
	}

	public static function getWorkMode(): string
	{
		return self::$mode;
	}

	/**
	 * @throws Exception
	 */
	public static function systemDelete(int $id): DeleteResult
	{
		try
		{
			return (new StageMutationLock())->run(
				[$id],
				static fn (): DeleteResult => parent::delete($id),
			);
		}
		catch (StageMutationLockException)
		{
			$result = new DeleteResult();
			$result->addError(new Error(
				'Stage delete lock could not be acquired.',
				StageMutationLock::ERROR_LOCK_TIMEOUT,
			));

			return $result;
		}
	}

	/**
	 * Base delete-method, first check that column is not system.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function delete($primary, int $entityId = 0): DeleteResult|bool|null
	{
		$stageId = (int)$primary;
		$hasEntityId = func_num_args() > 1;
		if ($stageId <= 0)
		{
			return false;
		}

		try
		{
			return (new StageMutationLock())->run(
				[$stageId],
				static fn (): DeleteResult|bool|null => self::deleteLocked($stageId, $entityId, $hasEntityId),
			);
		}
		catch (StageMutationLockException)
		{
			$result = new DeleteResult();
			$result->addError(new Error(
				'Stage delete lock could not be acquired.',
				StageMutationLock::ERROR_LOCK_TIMEOUT,
			));

			return $result;
		}
	}

	private static function deleteLocked(int $stageId, int $entityId, bool $hasEntityId): DeleteResult|bool|null
	{
		$entityType = self::getWorkMode();
		$query = self::query()
			->setSelect(['ID', 'SYSTEM_TYPE'])
			->where('ID', $stageId)
			->where('ENTITY_TYPE', $entityType)
			->setLimit(1)
		;
		if ($hasEntityId)
		{
			$query->where('ENTITY_ID', $entityId);
		}

		$stage = $query->fetch();
		if (!is_array($stage))
		{
			return false;
		}

		if (
			$stage['SYSTEM_TYPE'] == self::SYS_TYPE_NEW
			&& $entityType !== self::WORK_MODE_ACTIVE_SPRINT
		)
		{
			$result = new DeleteResult();
			$result->addError(new Error(
				Loc::getMessage('TASKS_STAGE_ERROR_CANT_DELETE_FIRST'),
				'CANT_DELETE_FIRST',
			));

			return $result;
		}

		$result = parent::delete($stage['ID']);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ($entityType == self::WORK_MODE_GROUP)
		{
			$tasks = Task::query()
				->setSelect(['ID'])
				->where('STAGE_ID', $stage['ID'])
				->exec()
			;
			while ($task = $tasks->fetch())
			{
				Task::update($task['ID'], ['STAGE_ID' => 0]);
			}
		}
		elseif (
			$entityType === self::WORK_MODE_USER
			|| $entityType === self::WORK_MODE_ACTIVE_SPRINT
		)
		{
			$rows = TaskStageTable::query()
				->setSelect(['ID'])
				->where('STAGE_ID', $stage['ID'])
				->fetchAll()
			;
			$ids = array_column($rows, 'ID');
			Collection::normalizeArrayValuesByInt($ids, false);

			if ($ids !== [])
			{
				Container::getInstance()->getTaskStageService()->clearRelations($ids);
			}
		}

		return $result;
	}

	/**
	 * Get stages and create default.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function getStages(int|string $entityId = 0, bool $disableCreate = false): array
	{
		static $stages = [];

		$entityType = self::getWorkMode();

		if (
			isset($stages[$entityType . $entityId])
			&& !empty($stages[$entityType . $entityId])
		)
		{
			return $stages[$entityType . $entityId];
		}

		$stages[$entityType . $entityId] = [];
		$predefinedStages = ($entityType == self::WORK_MODE_TIMELINE)
			? TimeLineTable::getStages()
			: [];

		$res = self::getList([
			'filter' => [
				'ENTITY_ID' => $entityId,
				'=ENTITY_TYPE' => $entityType,
			],
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
		]);
		while ($row = $res->fetch())
		{
			// set default color
			if ($row['COLOR'] == '')
			{
				$row['COLOR'] = self::DEF_COLOR_STAGE;
			}
			// set default title
			if ($row['TITLE'] == '')
			{
				$row['TITLE'] = self::getSystemStageTitle((string)$row['SYSTEM_TYPE'] ?: self::SYS_TYPE_DEFAULT);
			}
			if ($row['SYSTEM_TYPE'])
			{
				if (
					!$row['ADDITIONAL_FILTER']
					&& isset($predefinedStages[$row['SYSTEM_TYPE']]['FILTER'])
				)
				{
					$row['ADDITIONAL_FILTER'] = $predefinedStages[$row['SYSTEM_TYPE']]['FILTER'];
					$row['ADDITIONAL_FILTER_TEST'] = $row['ADDITIONAL_FILTER'];
				}
				if (isset($row['ADDITIONAL_FILTER_TEST']))
				{
					foreach ($row['ADDITIONAL_FILTER_TEST'] as &$date)
					{
						if ($date instanceof DateTime)
						{
							$date = clone $date;
							$date = (string)$date;
						}
					}
					unset($date);
				}
				if (
					!$row['TO_UPDATE']
					&& isset($predefinedStages[$row['SYSTEM_TYPE']]['UPDATE'])
				)
				{
					$row['TO_UPDATE'] = $predefinedStages[$row['SYSTEM_TYPE']]['UPDATE'];
				}
				if (
					!$row['TO_UPDATE_ACCESS']
					&& isset($predefinedStages[$row['SYSTEM_TYPE']]['UPDATE_ACCESS'])
				)
				{
					$row['TO_UPDATE_ACCESS'] = $predefinedStages[$row['SYSTEM_TYPE']]['UPDATE_ACCESS'];
				}

				if (isset($predefinedStages[$row['SYSTEM_TYPE']]['CAN_SORT_ITEMS']))
				{
					$row['CAN_SORT_ITEMS'] = $predefinedStages[$row['SYSTEM_TYPE']]['CAN_SORT_ITEMS'];
				}
				else
				{
					$row['CAN_SORT_ITEMS'] = true;
				}
			}
			$row['ADDITIONAL_FILTER'] = (array)$row['ADDITIONAL_FILTER'];
			$stages[$entityType . $entityId][$row['ID']] = $row;
		}
		if ($disableCreate)
		{
			return $stages[$entityType . $entityId];
		}
		// if empty, create default stages
		if (empty($stages[$entityType . $entityId]))
		{
			if ($entityType == self::WORK_MODE_USER)
			{
				self::add([
					'SYSTEM_TYPE' => self::SYS_TYPE_NEW,
					'TITLE' => Loc::getMessage('TASKS_STAGE_MP_1'),
					'SORT' => 100,
					'ENTITY_ID' => $entityId,
					'ENTITY_TYPE' => $entityType,
					'COLOR' => static::SYS_TYPE_NEW_COLOR,
				]);
				self::add([
					'TITLE' => Loc::getMessage('TASKS_STAGE_PERSONAL_WORK_IN_PROGRESS'),
					'SORT' => 200,
					'ENTITY_ID' => $entityId,
					'ENTITY_TYPE' => $entityType,
					'COLOR' => self::DEF_COLOR_STAGE_WORK_IN_PROGRESS,
				]);
				self::add([
					'TITLE' => Loc::getMessage('TASKS_STAGE_MP_2'),
					'SORT' => 300,
					'ENTITY_ID' => $entityId,
					'ENTITY_TYPE' => $entityType,
					'COLOR' => static::DEF_COLOR_STAGE,
				]);
				self::add([
					'TITLE' => Loc::getMessage('TASKS_STAGE_PERSONAL_REVIEW'),
					'SORT' => 400,
					'ENTITY_ID' => $entityId,
					'ENTITY_TYPE' => $entityType,
					'COLOR' => static::DEF_COLOR_STAGE_REVIEW,
				]);
			}
			elseif ($entityType == self::WORK_MODE_GROUP)
			{
				if ($entityId > 0)
				{
					self::getStages();
					self::copyView(0, $entityId);
				}
				else
				{
					self::add([
						'SYSTEM_TYPE' => self::SYS_TYPE_NEW,
						'SORT' => 100,
						'ENTITY_ID' => $entityId,
						'ENTITY_TYPE' => $entityType,
						'COLOR' => static::SYS_TYPE_NEW_COLOR,
					]);
					self::add([
						'SYSTEM_TYPE' => self::SYS_TYPE_PROGRESS,
						'SORT' => 200,
						'ENTITY_ID' => $entityId,
						'ENTITY_TYPE' => $entityType,
						'COLOR' => static::SYS_TYPE_PROGRESS_COLOR,
					]);
					self::add([
						'SYSTEM_TYPE' => self::SYS_TYPE_FINISH,
						'SORT' => 300,
						'ENTITY_ID' => $entityId,
						'ENTITY_TYPE' => $entityType,
						'COLOR' => static::SYS_TYPE_FINISH_COLOR,
					]);
				}
			}
			else
			{
				$i = 0;

				if ($entityType == self::WORK_MODE_TIMELINE)
				{
					$source = TimeLineTable::getStages();
				}
				else
				{
					return [];
				}

				foreach ($source as $stageCode => $stageItem)
				{
					self::add([
						'SYSTEM_TYPE' => array_key_exists('SYSTEM_TYPE', $stageItem)
							? $stageItem['SYSTEM_TYPE']
							: $stageCode,
						'TITLE' => array_key_exists('TITLE', $stageItem)
							? $stageItem['TITLE']
							: '',
						'SORT' => ++$i * 100,
						'ENTITY_ID' => $entityId,
						'ENTITY_TYPE' => $entityType,
						'COLOR' => $stageItem['COLOR'],
					]);
				}
			}

			return self::getStages($entityId);
		}

		return $stages[$entityType . $entityId];
	}

	/**
	 * @param int $groupId
	 * @param bool $disableCreate
	 * @return array
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getGroupStages(int $groupId, bool $disableCreate = false): array
	{
		$previousMode = self::getWorkMode();
		self::setWorkMode(self::WORK_MODE_GROUP);
		$stages = self::getStages($groupId, $disableCreate);
		self::setWorkMode($previousMode);

		return $stages;
	}

	/**
	 * @param int $sprintId
	 * @param bool $disableCreate
	 * @return array
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getActiveSprintStages(int $sprintId, bool $disableCreate = false): array
	{
		$previousMode = self::getWorkMode();
		self::setWorkMode(self::WORK_MODE_ACTIVE_SPRINT);
		$stages = self::getStages($sprintId, $disableCreate);
		self::setWorkMode($previousMode);

		return $stages;
	}

	/**
	 * @param int $stageId
	 * @param int $groupId
	 * @return array|null
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getGroupStageById(int $stageId, int $groupId): ?array
	{
		$stages = self::getGroupStages($groupId, true);

		foreach ($stages as $stage)
		{
			if ($stageId === 0 && $stage['SYSTEM_TYPE'] === self::SYS_TYPE_NEW)
			{
				return $stage;
			}

			if ((int)$stage['ID'] === $stageId)
			{
				return $stage;
			}
		}

		return null;
	}

	/**
	 * Titles of the given stages, read-only: unlike getStages(), it never creates the default stages
	 * and does not depend on the current work mode.
	 *
	 * Once a group is given for a stage, the title is only read when the stage belongs to that group:
	 * a project board belongs to its own group, an active sprint board to the group of its sprint. A
	 * stage of another board is left out, the way the grid leaves the cell of such a task empty.
	 *
	 * @param int[] $stageIds
	 * @param array<int, int> $groupIdByStageId stage id => group the stage has to belong to
	 * @return array<int, string> stage id => title, without the ids missing from the table
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getTitlesByIds(array $stageIds, array $groupIdByStageId = []): array
	{
		$stageIds = array_values(array_filter(
			array_unique(array_map('intval', $stageIds)),
			static function (int $stageId): bool {
				return $stageId > 0;
			},
		));
		if (empty($stageIds))
		{
			return [];
		}

		$rows = self::getList([
			'select' => [
				'ID',
				'TITLE',
				'SYSTEM_TYPE',
				'ENTITY_ID',
				'ENTITY_TYPE',
			],
			'filter' => [
				'@ID' => $stageIds,
			],
		])->fetchAll();

		if (!empty($groupIdByStageId))
		{
			$rows = self::filterStagesOfGroups($rows, $groupIdByStageId);
		}

		$titles = [];
		foreach ($rows as $row)
		{
			$title = (string)$row['TITLE'];
			$titles[(int)$row['ID']] = ($title === '')
				? self::getSystemStageTitle((string)$row['SYSTEM_TYPE'] ?: self::SYS_TYPE_DEFAULT)
				: $title
			;
		}

		return $titles;
	}

	/**
	 * Stage rows that belong to the group expected of them. Boards of the remaining types - a personal
	 * kanban, a timeline - belong to no group and are left out.
	 *
	 * @param array<int, int> $groupIdByStageId stage id => group the stage has to belong to
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function filterStagesOfGroups(array $rows, array $groupIdByStageId): array
	{
		$sprintIds = [];
		foreach ($rows as $row)
		{
			if ((string)$row['ENTITY_TYPE'] === self::WORK_MODE_ACTIVE_SPRINT)
			{
				$sprintIds[] = (int)$row['ENTITY_ID'];
			}
		}

		$groupIdBySprintId = self::getGroupIdsBySprintIds($sprintIds);

		$filtered = [];
		foreach ($rows as $row)
		{
			$entityId = (int)$row['ENTITY_ID'];
			$entityType = (string)$row['ENTITY_TYPE'];

			if ($entityType === self::WORK_MODE_GROUP)
			{
				$groupId = $entityId;
			}
			elseif ($entityType === self::WORK_MODE_ACTIVE_SPRINT)
			{
				$groupId = (int)($groupIdBySprintId[$entityId] ?? 0);
			}
			else
			{
				$groupId = 0;
			}

			if ($groupId > 0 && $groupId === (int)($groupIdByStageId[(int)$row['ID']] ?? 0))
			{
				$filtered[] = $row;
			}
		}

		return $filtered;
	}

	/**
	 * @param int[] $sprintIds
	 * @return array<int, int> sprint id => group id, read in one query for the whole page
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function getGroupIdsBySprintIds(array $sprintIds): array
	{
		$sprintIds = array_values(array_filter(
			array_unique($sprintIds),
			static function (int $sprintId): bool {
				return $sprintId > 0;
			},
		));
		if (empty($sprintIds))
		{
			return [];
		}

		$groupIds = [];
		$rows = EntityTable::getList([
			'select' => [
				'ID',
				'GROUP_ID',
			],
			'filter' => [
				'@ID' => $sprintIds,
				'=ENTITY_TYPE' => EntityForm::SPRINT_TYPE,
			],
		]);
		while ($row = $rows->fetch())
		{
			$groupIds[(int)$row['ID']] = (int)$row['GROUP_ID'];
		}

		return $groupIds;
	}

	public static function getSystemStageTitle(string $systemType = self::SYS_TYPE_DEFAULT): string
	{
		return (string)Loc::getMessage('TASKS_STAGE_' . $systemType);
	}

	/**
	 * Add or update stages by code/id.
	 *
	 * @throws ArgumentException
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function updateByCode($id, $fields): ?Result
	{
		$id = intval($id);
		$afterId = isset($fields['AFTER_ID']) ? intval($fields['AFTER_ID']) : 0;
		$entityId = isset($fields['ENTITY_ID']) ? intval($fields['ENTITY_ID']) : 0;
		$entityType = self::getWorkMode();
		if ($entityType == self::WORK_MODE_TIMELINE)
		{
			return null;
		}
		// get stages
		$newStageId = 0;
		$stages = [];
		$res = self::getList([
			'filter' => [
				'ENTITY_ID' => $entityId,
				'=ENTITY_TYPE' => $entityType,
			],
			'order' => [
				'SORT' => 'ASC',
				'ID' => 'ASC',
			],
		]);
		while ($row = $res->fetch())
		{
			if ($row['SYSTEM_TYPE'] == self::SYS_TYPE_NEW)
			{
				$newStageId = $row['ID'];
			}
			$stages[$row['ID']] = $row;
		}
		// if move first - update tasks for fix in this stage
		if (
			isset($fields['AFTER_ID'])
			&& isset($stages[$id])
			&& $entityType == self::WORK_MODE_GROUP
		)
		{
			if (
				$fields['AFTER_ID'] == 0
				|| $stages[$id]['SYSTEM_TYPE'] == self::SYS_TYPE_NEW
			)
			{
				$connection = Application::getConnection();
				$sql = 'UPDATE '
					. $connection->getSqlHelper()->quote(Task::getTableName()) . ' '
					. 'SET STAGE_ID=' . ($newStageId) . ' '
					. 'WHERE STAGE_ID=0 AND GROUP_ID=' . $entityId . ';';
				$connection->query($sql);
			}
		}
		// set new
		if (!isset($stages[$id]))
		{
			$id = 0;
		}
		$stages[$id] = array_merge(
			$stages[$id] ?? [],
			$fields
		);
		// set sort
		if (array_key_exists('AFTER_ID', $fields))
		{
			if ($afterId == 0)
			{
				$stages[$id]['SORT'] = 10;
			}
			elseif (isset($stages[$afterId]))
			{
				$stages[$id]['SORT'] = $stages[$afterId]['SORT'] + 10;
			}
			else
			{
				$stages[$id]['SORT'] = count($stages) * 100 + 10;
			}
		}
		uasort($stages, function ($a, $b) {
			if ($a['SORT'] == $b['SORT'])
			{
				return 0;
			}
			return ($a['SORT'] < $b['SORT']) ? -1 : 1;
		});
		// renew
		$return = null;
		$sort = 100;
		foreach ($stages as $i => $stage)
		{
			if ($entityType == self::WORK_MODE_ACTIVE_SPRINT)
			{
				$systemType = $stage['SYSTEM_TYPE'] ?? '';
			}
			else
			{
				if (
					$stage['TITLE']
					|| $stage['SYSTEM_TYPE'] == self::SYS_TYPE_NEW
				)
				{
					$stage['SYSTEM_TYPE'] = '';
				}
				$systemType = ($sort == 100 ? self::SYS_TYPE_NEW : $stage['SYSTEM_TYPE']);
			}

			$fields = [
				'TITLE' => $stage['TITLE'],
				'COLOR' => $stage['COLOR'],
				'ENTITY_ID' => $stage['ENTITY_ID'],
				'ENTITY_TYPE' => $entityType,
				'SORT' => $sort,
				'SYSTEM_TYPE' => $systemType,
			];

			$sort += 100;
			if ($i > 0)
			{
				$res = self::update($i, $fields);
			}
			else
			{
				$res = self::add($fields);
			}
			if ($i == $id)
			{
				$return = $res;
			}
		}

		// renumbering above may move SYSTEM_TYPE = NEW to another stage of the group kanban
		if ($entityType === self::WORK_MODE_GROUP)
		{
			unset(static::$systemStages[$entityId]);
		}

		return $return;
	}

	/**
	 * Get stages id by stage code.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function getStageIdByCode(int $id, int $entityId = 0): int|array
	{
		if (self::getWorkMode() == self::WORK_MODE_USER)
		{
			return $id;
		}

		$stages = self::getStages($entityId);

		if (isset($stages[$id]))
		{
			$stage = $stages[$id];
			return match ($stage['SYSTEM_TYPE'])
			{
				self::SYS_TYPE_NEW => [$stage['ID'], 0],
				default => $stage['ID'],
			};
		}

		return -1;
	}

	/**
	 * Get default stage id.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function getDefaultStageId($id = 0): int
	{
		foreach (self::getStages($id) as $stage)
		{
			if ($stage['SYSTEM_TYPE'] == self::SYS_TYPE_NEW)
			{
				return $stage['ID'];
			}
		}

		return -1;
	}

	/**
	 * @throws InvalidGroupByException
	 */
	public static function getStagesCount(array $stageList, array $filter = [], mixed $userId = false): array
	{
		if ($userId === false)
		{
			$userId = User::getId();
		}
		$userId = intval($userId);

		$stageIds = array_map('intval', array_keys($stageList));

		$firstStageId = self::findFirstStageIdForGroupMode($stageList);

		if (
			self::getWorkMode() == self::WORK_MODE_USER
			|| self::getWorkMode() == self::WORK_MODE_ACTIVE_SPRINT
		)
		{
			$filter = [
				'STAGES_ID' => $stageIds,
				'::SUBFILTER-1' => $filter,
			];
			$select = [
				'STAGES_ID',
				'COUNT',
			];
			$groupBy = [
				'STAGES_ID',
			];
		}
		else
		{
			$stageIdsForCount = self::addZeroStageIdForFirstStage($stageIds, $firstStageId);

			$filter = [
				'STAGE_ID' => $stageIdsForCount,
				'::SUBFILTER-1' => $filter,
			];
			$select = [
				'STAGE_ID',
				'COUNT',
			];
			$groupBy = [
				'STAGE_ID',
			];
		}

		$query = new TaskQuery($userId);
		$query
			->setSelect($select)
			->setGroupBy($groupBy)
			->setWhere($filter);

		$counts = [];
		try
		{
			$list = new TaskList();
			$counts = $list->getList($query);
		}
		catch (Exception $e)
		{
			LogFacade::logThrowable($e);
		}

		$res = [];
		foreach ($counts as $row)
		{
			$stageId = $row['STAGES_ID'] ?? $row['STAGE_ID'];
			$res[$stageId] = $row['COUNT'];
		}

		self::mergeZeroStageCountIntoFirstStage($res, $firstStageId);

		return $res;
	}

	/**
	 * Counts tasks of the timeline stages with a single query: one conditional counter per stage.
	 *
	 * @param array $stageList Stages in the getStages() form; only the ones with ADDITIONAL_FILTER count.
	 * @param array $filter Base filter of the view.
	 * @param mixed $userId The user the board is being shown to; both the query user and the behalf user,
	 *                      the way the replaced CTasks::GetCountInt() with empty params worked, see
	 *                      TaskProvider::getCountOrm(). This is not the owner of the plan getStagesCount()
	 *                      takes: passing that one would change the access filter, and with it the numbers.
	 *                      Defaults to the current user of the request.
	 * @return array|null [stage id => count], or null when the counters can not be trusted.
	 */
	public static function getTimelineStagesCount(
		array $stageList,
		array $filter = [],
		mixed $userId = false
	): ?array
	{
		if ($userId === false)
		{
			$userId = User::getId();
		}
		$userId = (int)$userId;

		$counterBuilder = new StageCounterExpression();

		$select = [];
		$stageIds = [];
		try
		{
			foreach ($stageList as $stage)
			{
				$additionalFilter = (array)($stage['ADDITIONAL_FILTER'] ?? []);
				if (empty($additionalFilter))
				{
					continue;
				}

				// the stage by stage path merges the stage condition over the base filter, so a stage key
				// replaces the same key of the filter. A single shared WHERE can not reproduce that, so on
				// such a collision the counters are given up and the caller counts stage by stage
				if (!empty(array_intersect_key($filter, $additionalFilter)))
				{
					return null;
				}

				$stageId = (int)$stage['ID'];
				$stageIds[] = $stageId;
				$select[] = $counterBuilder->buildCounter($stageId, $additionalFilter);
			}
		}
		// an unsupported filter key raises ArgumentException, an unparsable date value ObjectException
		catch (SystemException $exception)
		{
			LogFacade::logThrowable($exception);

			return null;
		}

		if (empty($select))
		{
			return [];
		}

		$query = new TaskQuery($userId);
		$query
			->setBehalfUser($userId)
			->setSelect($select)
			->setWhere($filter)
			// row DISTINCT makes no sense for a row of aggregates, uniqueness is inside the counters.
			// Best effort only: TaskQueryBuilder::buildJoin() turns it back on as soon as the filter brings
			// a runtime field, and the numbers do not depend on it while the select is aggregates alone
			->setDistinct(false);

		try
		{
			$rows = (new TaskList())->getList($query);
		}
		catch (Exception $exception)
		{
			LogFacade::logThrowable($exception);

			return null;
		}

		$row = (array)(reset($rows) ?: []);

		$res = [];
		foreach ($stageIds as $stageId)
		{
			$alias = StageCounterExpression::ALIAS_PREFIX . $stageId;
			if (!isset($row[$alias]))
			{
				return null;
			}

			$res[$stageId] = (int)$row[$alias];
		}

		return $res;
	}

	/**
	 * Returns the number of tasks in the combined personal unplanned column.
	 */
	public static function getPersonalUnplannedCount(
		array $filter,
		mixed $userId = false,
		int $targetUserId = 0
	): int
	{
		if ($userId === false)
		{
			$userId = User::getId();
		}

		$query = new TaskQuery((int)$userId);
		$query->setWhere($filter);
		if ($targetUserId > 0)
		{
			$query->setBehalfUser($targetUserId);
		}

		try
		{
			return (new TaskList())->getCount($query);
		}
		catch (Exception $e)
		{
			LogFacade::logThrowable($e);

			return 0;
		}
	}

	private static function findFirstStageIdForGroupMode(array $stageList): ?int
	{
		if (self::getWorkMode() != self::WORK_MODE_GROUP)
		{
			return null;
		}

		foreach ($stageList as $stageId => $stage)
		{
			if (isset($stage['SYSTEM_TYPE']) && $stage['SYSTEM_TYPE'] === self::SYS_TYPE_NEW)
			{
				return (int)$stageId;
			}
		}

		return null;
	}

	private static function addZeroStageIdForFirstStage(array $stageIds, ?int $firstStageId): array
	{
		$stageIdsForCount = $stageIds;
		if ($firstStageId !== null && !in_array(0, $stageIdsForCount))
		{
			$stageIdsForCount[] = 0;
		}

		return $stageIdsForCount;
	}

	private static function mergeZeroStageCountIntoFirstStage(array &$res, ?int $firstStageId): void
	{
		if (
			self::getWorkMode() != self::WORK_MODE_GROUP
			|| $firstStageId === null
		)
		{
			return;
		}

		$countForFirstStage = $res[$firstStageId] ?? 0;
		$countForZero = $res[0] ?? 0;
		$res[$firstStageId] = $countForFirstStage + $countForZero;
		unset($res[0]);
	}

	/**
	 * Copy view from one entity to another.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function copyView(int $fromEntityId, int $toEntityId, string $entityType = self::WORK_MODE_GROUP): array|bool
	{
		if (
			$fromEntityId != $toEntityId
			&& (
				$entityType == self::WORK_MODE_USER
				|| $entityType == self::WORK_MODE_GROUP
				|| $entityType == self::WORK_MODE_ACTIVE_SPRINT
			)
		)
		{
			$result = [];
			$res = self::getList([
				'filter' => [
					'ENTITY_ID' => $fromEntityId,
					'=ENTITY_TYPE' => $entityType,
				],
				'order' => [
					'ID' => 'ASC',
				],
			]);
			while ($row = $res->fetch())
			{
				$oldStageId = $row['ID'];
				if (!$row['TITLE'])
				{
					$row['TITLE'] = self::getSystemStageTitle((string)$row['SYSTEM_TYPE']);
				}
				if (
					$row['SYSTEM_TYPE']
					&& ($row['SYSTEM_TYPE'] != self::SYS_TYPE_NEW)
				)
				{
					unset($row['SYSTEM_TYPE']);
				}
				unset($row['ID']);
				$row['ENTITY_ID'] = $toEntityId;
				$newStageId = (($addResult = self::add($row)) ? $addResult->getId() : false);
				$result[$oldStageId] = $newStageId;
			}
			return $result;
		}

		return false;
	}

	/**
	 * Disable pin in stage for user.
	 */
	public static function disablePinForUser(array|int $userIds): void
	{
		if (!is_array($userIds))
		{
			$userIds = [$userIds];
		}
		self::$disablePin = array_merge(self::$disablePin, $userIds);
	}

	/**
	 * Disable link in stage for user.
	 */
	public static function disableLinkForUser(array|int $userIds): void
	{
		if (!is_array($userIds))
		{
			$userIds = [$userIds];
		}
		self::$disableLink = array_merge(self::$disableLink, $userIds);
	}

	/**
	 * Pin the task in the DEFAULT stage for users/group.
	 *
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws Exception
	 */
	public static function pinInStage(int $taskId, int|array $users = [], bool $refreshGroup = false): void
	{
		if (!is_array($users))
		{
			$users = [$users];
		}
		$newTask = empty($users);

		// get additional data
		$currentUsers = [];
		$task = TaskRegistry::getInstance()->get($taskId);
		if (!$task)
		{
			return;
		}

		$currentUsers[] = $task['RESPONSIBLE_ID'] ?? null;
		$currentUsers[] = $task['CREATED_BY'] ?? null;

		// get current other members
		$res = CTaskMembers::GetList(
			[],
			['TASK_ID' => $taskId]
		);
		while ($row = $res->fetch())
		{
			$currentUsers[] = $row['USER_ID'];
		}

		if ($newTask)
		{
			$users = $currentUsers;
			$currentUsers = [];
		}

		$users = array_unique($users);

		// pin in personal default stage (if already Kanban exist)
		$personalDefStages = [];
		$relationsToUpsert = [];
		self::setWorkMode(self::WORK_MODE_USER);

		$stageService = Container::getInstance()->getTaskStageService();
		foreach ($users as $userId)
		{
			if ($userId === null)
			{
				continue;
			}

			$checkStages = self::getStages($userId, true);
			if (!empty($checkStages))
			{
				$defaultStageId = self::getDefaultStageId($userId);
				$personalDefStages[$userId] = $defaultStageId;
				if (!in_array($userId, self::$disableLink))
				{
					$resStg = TaskStageTable::getList([
						'filter' => [
							'TASK_ID' => $taskId,
							'STAGE_ID' => array_keys($checkStages),
						],
					]);
					if (!$resStg->fetch())
					{
						$fields = [
							'TASK_ID' => $taskId,
							'STAGE_ID' => $defaultStageId,
						];
						if (
							!TaskStageTable::getList([
									'filter' => $fields,
								]
							)->fetch()
						)
						{
							$relationsToUpsert[$defaultStageId] = true;
						}
					}
				}
			}
		}

		$stageIds = array_keys($relationsToUpsert);
		sort($stageIds, SORT_NUMERIC);
		foreach ($stageIds as $stageId)
		{
			try
			{
				$stageService->upsert($taskId, (int)$stageId);
			}
			catch (\Exception $e)
			{
				Container::getInstance()->getLogger()->logError($e);
			}
		}

		// work mode
		self::setWorkMode(
			$task['GROUP_ID'] > 0
				? self::WORK_MODE_GROUP
				: self::WORK_MODE_USER
		);

		if ($task['GROUP_ID'] > 0 && ($newTask || $refreshGroup))
		{
			$checkStages = self::getStages($task['GROUP_ID'], true);
		}
		else
		{
			$checkStages = [];
		}

		// one sort for project
		if ($task['GROUP_ID'] > 0 && !empty($checkStages) && ($newTask || $refreshGroup))
		{
			// get order
			$project = self::getProject((int) $task['GROUP_ID']);
			if ($project)
			{
				$order = $project['ORDER_NEW_TASK'] ?: 'desc';
			}
			else
			{
				$order = 'desc';
			}

			// set sorting
			$targetId = (new Sort())->getPositionForGroup($taskId, $order, (int)$task['GROUP_ID']);
			if ($targetId)
			{
				SortingTable::setSorting(
					User::getId() > 0 ? User::getId() : $task['CREATED_BY'],
					$task['GROUP_ID'],
					$taskId,
					$targetId,
					!($order == 'asc')
				);
			}
		}

		// and for each user
		foreach ($users as $userId)
		{
			if (
				$userId
				&& !in_array($userId, self::$disablePin)
				&& !in_array($userId, $currentUsers)
				&& isset($personalDefStages[$userId])
			)
			{
				// get order
				$order = CUserOptions::getOption(
					'tasks',
					'order_new_task',
					'desc',
					$userId
				);

				$targetId = (new Sort())->getPositionForUser($taskId, $order, (int)$userId);
				if ($targetId)
				{
					SortingTable::setSorting(
						$userId,
						0,
						$taskId,
						$targetId,
						!($order == 'asc')
					);
				}
			}
		}
	}

	/**
	 * Pin the task in the stage for user/group.
	 *
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws TasksException
	 * @throws ArgumentException
	 * @throws SystemException
	 */
	public static function pinInTheStage(int $taskId, int $stageId): void
	{
		if (($stage = StagesTable::getById($stageId)->fetch()))
		{
			$order = 'desc';
			// get order
			if ($stage['ENTITY_TYPE'] == self::WORK_MODE_GROUP)
			{
				if (($project = ProjectsTable::getById($stage['ENTITY_ID'])->fetch()))
				{
					$order = $project['ORDER_NEW_TASK'] ?: 'desc';
				}
			}
			else
			{
				$order = CUserOptions::getOption(
					'tasks',
					'order_new_task',
					'desc',
					$stage['ENTITY_ID']
				);
			}
			// set order
			if ($order == 'desc')
			{
				$sort = [
					'SORTING' => 'ASC',
					'STATUS_COMPLETE' => 'ASC',
					'DEADLINE' => 'ASC,NULLS',
					'ID' => 'ASC',
				];
			}
			else
			{
				$sort = [
					'SORTING' => 'DESC',
					'STATUS_COMPLETE' => 'DESC',
					'DEADLINE' => 'DESC',
					'ID' => 'DESC',
				];
			}
			// set filter
			$filter = [
				'CHECK_PERMISSIONS' => 'N',
				'ONLY_ROOT_TASKS' => 'N',
				'!ID' => $taskId,
			];
			if ($stage['ENTITY_TYPE'] == self::WORK_MODE_GROUP)
			{
				$filter['GROUP_ID'] = $stage['ENTITY_ID'];
			}
			else
			{
				$filter['MEMBER'] = $stage['ENTITY_ID'];
			}
			// set params
			$params = [
				'NAV_PARAMS' => [
					'nTopCount' => 1,
				],
			];
			if ($stage['ENTITY_TYPE'] == self::WORK_MODE_GROUP)
			{
				$params['SORTING_GROUP_ID'] = $stage['ENTITY_ID'];
			}
			else
			{
				$params['USER_ID'] = $stage['ENTITY_ID'];
			}
			// set sorting
			$res = CTasks::getList(
				$sort,
				$filter,
				['ID'],
				$params
			);
			if ($row = $res->fetch())
			{
				if ($stage['ENTITY_TYPE'] == self::WORK_MODE_GROUP)
				{
					$userId = User::getId();
					$groupId = $stage['ENTITY_ID'];
				}
				else
				{
					$userId = $stage['ENTITY_ID'];
					$groupId = 0;
				}
				SortingTable::setSorting(
					$userId,
					$groupId,
					$taskId,
					$row['ID'],
					!($order == 'asc')
				);
			}
		}
	}

	/**
	 * Delete all stages and sprints of group after group delete.
	 *
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 * @throws ArgumentException
	 * @throws Exception
	 */
	public static function onSocNetGroupDelete(int $groupId): void
	{
		$res = self::getList([
			'filter' => [
				'ENTITY_ID' => $groupId,
				'=ENTITY_TYPE' => self::WORK_MODE_GROUP,
			],
		]);
		while ($row = $res->fetch())
		{
			self::systemDelete((int)$row['ID']);
		}
	}

	/**
	 * Delete all stages of user after user delete.
	 *
	 * @throws Exception
	 */
	public static function onUserDelete(int $userId): void
	{
		$res = self::getList([
			'filter' => [
				'ENTITY_ID' => $userId,
				'=ENTITY_TYPE' => [
					self::WORK_MODE_USER,
					self::WORK_MODE_TIMELINE,
				],
			],
		]);
		while ($row = $res->fetch())
		{
			self::systemDelete((int)$row['ID']);
		}
	}

	public static function onDelete(Event $event): void
	{
		$primary = $event->getParameter('id');

		$service = Container::getInstance()->getTaskStageService();
		$service->clearStage((int)$primary['ID']);
	}

	/**
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	public static function getSystemStage(int $groupId, bool $force = false): ?Stage
	{
		if (isset(static::$systemStages[$groupId]) && !$force)
		{
			return static::$systemStages[$groupId];
		}

		$query = static::query()
			->where('ENTITY_ID', $groupId)
			->where('ENTITY_TYPE', static::WORK_MODE_GROUP)
			->where('SYSTEM_TYPE', static::SYS_TYPE_NEW);

		static::$systemStages[$groupId] = $query->exec()->fetchObject();

		return static::$systemStages[$groupId];
	}

	public static function getObjectClass(): string
	{
		return Stage::class;
	}

	public static function getCollectionClass(): string
	{
		return StagesCollection::class;
	}

	public static function getCompletedStage(int $userId): array
	{
		return [
			'SORT' => 700,
			'COLOR' => '6F768F',
			'SYSTEM_TYPE' => 'PERIOD7',
			'ENTITY_ID' => $userId,
			'ENTITY_TYPE' => 'P',
		];
	}

	/**
	 * @param int $groupId
	 * @return mixed|null
	 * @throws ArgumentException
	 * @throws ObjectPropertyException
	 * @throws SystemException
	 */
	private static function getProject(int $groupId)
	{
		if (
			isset(self::$cache['projects'])
			&& array_key_exists($groupId, self::$cache['projects'])
		)
		{
			return self::$cache['projects'][$groupId];
		}

		$project = ProjectsTable::getById($groupId)->fetch();
		if ($project)
		{
			self::$cache['projects'][$groupId] = $project;
			return self::$cache['projects'][$groupId];
		}

		return null;
	}
}
