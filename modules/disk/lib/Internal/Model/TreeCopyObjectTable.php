<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Model;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\SystemException;

/**
 * Class TreeCopyObjectTable
 *
 * Copy accounting of a tree copy job: the target object of each source object. Zero means the object was left as is.
 * The index of (JOB_ID, TARGET_OBJECT_ID) tells the objects of a copy the job has made.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_TreeCopyObject_Query query()
 * @method static EO_TreeCopyObject_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_TreeCopyObject_Result getById($id)
 * @method static EO_TreeCopyObject_Result getList(array $parameters = [])
 * @method static EO_TreeCopyObject_Entity getEntity()
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyObject createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyObject_Collection createCollection()
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyObject wakeUpObject($row)
 * @method static \Bitrix\Disk\Internal\Model\EO_TreeCopyObject_Collection wakeUpCollection($rows)
 */
class TreeCopyObjectTable extends DataManager
{
	public static function getTableName(): string
	{
		return 'b_disk_tree_copy_object';
	}

	/**
	 * @return array
	 * @throws SystemException
	 */
	public static function getMap(): array
	{
		return [
			(new IntegerField('JOB_ID'))
				->configurePrimary()
			,
			(new IntegerField('SOURCE_OBJECT_ID'))
				->configurePrimary()
			,
			(new IntegerField('TARGET_OBJECT_ID'))
				->configureDefaultValue(0)
			,
			(new BooleanField('IS_FOLDER'))
				->configureValues(0, 1)
				->configureDefaultValue(0)
			,
		];
	}
}
