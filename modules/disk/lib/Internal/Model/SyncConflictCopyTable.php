<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\Type\DateTime;

/**
 * A sync conflict the history could not keep: the desktop is expected to upload its change as a copy of the
 * original (COPY_ID is null), or has done so (COPY_ID is the copy).
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_SyncConflictCopy_Query query()
 * @method static EO_SyncConflictCopy_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_SyncConflictCopy_Result getById($id)
 * @method static EO_SyncConflictCopy_Result getList(array $parameters = [])
 * @method static EO_SyncConflictCopy_Entity getEntity()
 * @method static \Bitrix\Disk\Internal\Model\EO_SyncConflictCopy createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internal\Model\EO_SyncConflictCopy_Collection createCollection()
 * @method static \Bitrix\Disk\Internal\Model\EO_SyncConflictCopy wakeUpObject($row)
 * @method static \Bitrix\Disk\Internal\Model\EO_SyncConflictCopy_Collection wakeUpCollection($rows)
 */
final class SyncConflictCopyTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_disk_sync_conflict_copy';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('ORIGINAL_ID'))
				->configureRequired()
			,
			(new IntegerField('COPY_ID'))
				->configureNullable()
			,
			(new IntegerField('USER_ID'))
				->configureRequired()
			,
			(new IntegerField('FOLDER_ID'))
				->configureRequired()
			,
			// An empty name is valid here: a file named «.htaccess» has only an extension.
			(new StringField('BASE_NAME'))
				->configureSize(255)
			,
			(new StringField('EXTENSION'))
				->configureSize(255)
				->configureDefaultValue('')
			,
			(new DatetimeField('CREATE_TIME'))
				->configureRequired()
				->configureDefaultValue(static fn (): DateTime => new DateTime())
			,
		];
	}
}
