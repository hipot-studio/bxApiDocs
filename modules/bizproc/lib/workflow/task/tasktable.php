<?php

namespace Bitrix\Bizproc\Workflow\Task;

use Bitrix\Bizproc\BaseType\Value\Date;
use Bitrix\Bizproc\BaseType\Value\Time;
use Bitrix\Bizproc\BaseType\Value\UnserializeAllowedClasses;
use Bitrix\Bizproc\Internal\Model\TaskArchive\TaskArchiveTasksTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Task;
use Bitrix\Bizproc\Workflow\Template\DeleteByFilterAndCountTrait;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Entity;
use Bitrix\Main\NotImplementedException;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\ArrayField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Uri;

/**
 * Class TaskTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Task_Query query()
 * @method static EO_Task_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Task_Result getById($id)
 * @method static EO_Task_Result getList(array $parameters = [])
 * @method static EO_Task_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Task createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Task\EO_Task_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Task wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Task\EO_Task_Collection wakeUpCollection($rows)
 */
class TaskTable extends DataManager
{
	use DeleteByFilterTrait;
	// a conditional delete that counts the rows it removed; internal, called only by
	// Internal\Repository\TaskRepository\TaskRepository, while the tasks themselves are written by CBPTaskService
	use DeleteByFilterAndCountTrait;

	private const PARAMETERS_ALLOWED_CLASSES = [
		...UnserializeAllowedClasses::DATE_VALUES,
		Uri::class,
	];

	public static function getTableName(): string
	{
		return 'b_bp_task';
	}

	public static function getObjectClass()
	{
		return Task::class;
	}

	public static function getMap(): array
	{
		return [
			(new Entity\IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete(),

			(new Entity\StringField('WORKFLOW_ID'))
				->addValidator(new LengthValidator(1, 32)),

			(new Entity\StringField('ACTIVITY'))
				->addValidator(new LengthValidator(1, 128)),

			(new Entity\StringField('ACTIVITY_NAME'))
				->addValidator(new LengthValidator(1, 128)),

			(new Entity\DatetimeField('CREATED_DATE'))->configureNullable(),

			(new Entity\DatetimeField('MODIFIED')),

			(new Entity\DatetimeField('OVERDUE_DATE'))
				->configureNullable(),

			(new Entity\StringField('NAME'))
				->addValidator(new LengthValidator(1, 255)),

			(new Entity\TextField('DESCRIPTION'))
				->configureNullable(),

			(new ArrayField('PARAMETERS'))
				->configureNullable()
				->configureSerializeCallback(
					static fn($value) => $value === null ? null : serialize(self::normalizeParameters($value))
				)
				->configureUnserializeCallback(
					static fn($value) => unserialize(
						$value,
						['allowed_classes' => self::PARAMETERS_ALLOWED_CLASSES],
					)
				)
			,

			(new Entity\IntegerField('STATUS'))
				->configureDefaultValue(0),

			(new Entity\EnumField('IS_INLINE'))
				->configureValues(['Y', 'N'])
				->configureDefaultValue('N'),

			(new Entity\IntegerField('DELEGATION_TYPE'))
				->configureDefaultValue(0),

			(new Entity\StringField('DOCUMENT_NAME'))
				->addValidator(new LengthValidator(null, 255)),

			new \Bitrix\Main\ORM\Fields\Relations\Reference(
				'WORKFLOW_STATE',
				WorkflowStateTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.ID')
			),
			new \Bitrix\Main\ORM\Fields\Relations\OneToMany(
				'TASK_USERS',
				TaskUserTable::class,
				'USER_TASKS'
			),
			new \Bitrix\Main\ORM\Fields\Relations\Reference(
				'WORKFLOW_INSTANCE',
				WorkflowInstanceTable::class,
				Join::on('this.WORKFLOW_ID', 'ref.ID')
			),
			new \Bitrix\Main\ORM\Fields\Relations\Reference(
				'TASK_ARCHIVE',
				TaskArchiveTasksTable::class,
				Join::on('this.ID', 'ref.TASK_ID')
			),
		];
	}

	private static function normalizeParameters(mixed $parameters): mixed
	{
		if (!is_array($parameters))
		{
			return $parameters;
		}

		array_walk_recursive($parameters, static function (&$value): void {
			if ($value instanceof \Bitrix\Main\Type\Date)
			{
				$value = ($value instanceof \Bitrix\Main\Type\DateTime)
					? \Bitrix\Bizproc\BaseType\Value\DateTime::fromSystemObject($value)
					: Date::fromSystemObject($value)
				;
			}

			if ($value instanceof Date)
			{
				$value = sprintf(
					'%s [%d]',
					date(DATE_ISO8601, $value->getTimestamp() + $value->getOffset()),
					$value->getOffset(),
				);
			}
			elseif ($value instanceof Time)
			{
				$value = $value->serialize();
			}
			elseif ($value instanceof Uri)
			{
				$value = (string)$value;
			}
		});

		return $parameters;
	}

	/**
	 * Inserts a task row without ORM events, MODIFIED is set to the current time of the database.
	 *
	 * @internal Only for CBPTaskService.
	 * @param array $data Task row.
	 * @return int Task ID.
	 * @throws SystemException
	 */
	public static function insertTask(array $data): int
	{
		$result = static::addMulti([$data + ['MODIFIED' => self::getDatabaseNow()]], true);
		if (!$result->isSuccess())
		{
			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}

		return (int)$result->getId();
	}

	/**
	 * Updates a task row without ORM events, MODIFIED is set to the current time of the database.
	 *
	 * @internal Only for CBPTaskService.
	 * @param int $id Task ID.
	 * @param array $data Task row fields.
	 * @return bool False when there is nothing to update.
	 * @throws SystemException
	 */
	public static function updateTask(int $id, array $data): bool
	{
		if (empty($data))
		{
			return false;
		}

		$result = static::updateMulti(
			[$id],
			self::withIntegersAsSql($data) + ['MODIFIED' => self::getDatabaseNow()],
			true,
		);
		if (!$result->isSuccess())
		{
			throw new SystemException(implode('; ', $result->getErrorMessages()));
		}

		return true;
	}

	/**
	 * DataManager::updateMulti() sorts the values of a row and warns on an integer next to an object, such as the time
	 * of the database or a date; an integer given as an expression is written the same.
	 */
	private static function withIntegersAsSql(array $data): array
	{
		$entity = static::getEntity();
		foreach ($data as $name => $value)
		{
			if (is_scalar($value) && $entity->hasField($name) && $entity->getField($name) instanceof IntegerField)
			{
				$data[$name] = new SqlExpression('?i', $value);
			}
		}

		return $data;
	}

	private static function getDatabaseNow(): SqlExpression
	{
		return new SqlExpression(Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction());
	}

	/**
	 * @param array $data Entity data.
	 * @throws NotImplementedException
	 * @return void
	 */
	public static function add(array $data)
	{
		throw new NotImplementedException('Use CBPTaskService class.');
	}

	/**
	 * @param mixed $primary Primary key.
	 * @param array $data Entity data.
	 * @throws NotImplementedException
	 * @return void
	 */
	public static function update($primary, array $data)
	{
		throw new NotImplementedException('Use CBPTaskService class.');
	}

	/**
	 * @param mixed $primary Primary key.
	 * @throws NotImplementedException
	 * @return void
	 */
	public static function delete($primary)
	{
		throw new NotImplementedException('Use CBPTaskService class.');
	}
}
