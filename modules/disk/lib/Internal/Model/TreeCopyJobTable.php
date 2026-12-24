<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Model;

use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCleanupPhase;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyCopyFate;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobPhase;
use Bitrix\Disk\Internal\Enum\TreeCopy\TreeCopyJobStatus;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\SystemException;

/**
 * Class TreeCopyJobTable
 *
 * A background job that copies a folder tree in bounded portions: the cursor of the walk and the counters,
 * and the cleanup of the partial copy of a stopped job.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TreeCopyJob_Query query()
 * @method static EO_TreeCopyJob_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TreeCopyJob_Result getById($id)
 * @method static EO_TreeCopyJob_Result getList(array $parameters = [])
 * @method static EO_TreeCopyJob_Entity getEntity()
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyJob createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyJob_Collection createCollection()
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyJob wakeUpObject($row)
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyJob_Collection wakeUpCollection($rows)
 */
class TreeCopyJobTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_disk_tree_copy_job';
	}

	/**
	 * @return array
	 * @throws SystemException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('SOURCE_ID'))
				->configureRequired()
			,
			(new IntegerField('TARGET_FOLDER_ID'))
				->configureRequired()
			,
			(new IntegerField('COPY_ROOT_ID'))
				->configureRequired()
			,
			(new IntegerField('ACTOR_ID'))
				->configureRequired()
			,
			(new BooleanField('GENERATE_UNIQUE_NAME'))
				->configureValues(0, 1)
				->configureDefaultValue(0)
			,
			(new IntegerField('CURSOR_DEPTH'))
				->configureDefaultValue(0)
			,
			(new IntegerField('CURSOR_OBJECT_ID'))
				->configureDefaultValue(0)
			,
			(new IntegerField('COPIED_COUNT'))
				->configureDefaultValue(0)
			,
			(new IntegerField('SKIPPED_COUNT'))
				->configureDefaultValue(0)
			,
			(new IntegerField('TOTAL_COUNT'))
				->configureDefaultValue(0)
			,
			(new IntegerField('ATTEMPTS'))
				->configureDefaultValue(0)
			,
			(new EnumField('STATUS'))
				->configureRequired()
				->configureValues(array_column(TreeCopyJobStatus::cases(), 'value'))
			,
			(new EnumField('PHASE'))
				->configureValues(array_column(TreeCopyJobPhase::cases(), 'value'))
				->configureDefaultValue(TreeCopyJobPhase::Count->value)
			,
			(new EnumField('CLEANUP_PHASE'))
				->configureNullable()
				->configureValues(array_column(TreeCopyCleanupPhase::cases(), 'value'))
			,
			(new EnumField('FINAL_STATUS'))
				->configureNullable()
				->configureValues(array_column(TreeCopyJobStatus::cases(), 'value'))
			,
			(new EnumField('COPY_FATE'))
				->configureNullable()
				->configureValues(array_column(TreeCopyCopyFate::cases(), 'value'))
			,
			(new TextField('ERROR'))
				->configureNullable()
			,
			(new StringField('OWNER_WORKFLOW_ID'))
				->configureSize(32)
			,
			(new StringField('OWNER_ACTIVITY'))
				->configureSize(128)
			,
			// whether the owner waits for the job no more: 0 not known, the agent has not woken it since the end
			// of the job; 2 woken by the agent at TOUCHED_AT; 1 it has taken the result or has stopped the job
			(new IntegerField('ACKNOWLEDGED'))
				->configureDefaultValue(0)
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new DatetimeField('TOUCHED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
		];
	}
}
