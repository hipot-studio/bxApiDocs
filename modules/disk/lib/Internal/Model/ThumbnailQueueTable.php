<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Model;

use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\EnumField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\SystemException;

/**
 * Class ThumbnailQueueTable
 *
 * Background thumbnails waiting for, or sent to, a build: one row per b_file of a version.
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ThumbnailQueue_Query query()
 * @method static EO_ThumbnailQueue_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ThumbnailQueue_Result getById($id)
 * @method static EO_ThumbnailQueue_Result getList(array $parameters = [])
 * @method static EO_ThumbnailQueue_Entity getEntity()
 * @method static \Bitrix\Disk\Internal\Model\EO_ThumbnailQueue createObject($setDefaultValues = true)
 * @method static \Bitrix\Disk\Internal\Model\EO_ThumbnailQueue_Collection createCollection()
 * @method static \Bitrix\Disk\Internal\Model\EO_ThumbnailQueue wakeUpObject($row)
 * @method static \Bitrix\Disk\Internal\Model\EO_ThumbnailQueue_Collection wakeUpCollection($rows)
 */
class ThumbnailQueueTable extends DataManager
{
	public const STATUS_PENDING = 0;
	public const STATUS_SENT = 1;
	public const STATUS_DONE = 2;
	public const STATUS_FAILED = 3;
	public const STATUS_DROPPED = 4;
	public const STATUS_LAZY_PENDING = 5;
	public const STATUS_RESUMED_PENDING = 6;
	public const STATUS_RESUMED_SENT = 7;
	public const STATUS_RESUMED_DONE = 8;
	public const STATUS_RESUMED_FAILED = 9;
	public const STATUS_RESUMED_DROPPED = 10;

	public const PENDING_STATUSES = [self::STATUS_PENDING, self::STATUS_LAZY_PENDING, self::STATUS_RESUMED_PENDING];
	public const SENT_STATUSES = [self::STATUS_SENT, self::STATUS_RESUMED_SENT];
	public const DONE_STATUSES = [self::STATUS_DONE, self::STATUS_RESUMED_DONE];
	public const FAILED_STATUSES = [self::STATUS_FAILED, self::STATUS_RESUMED_FAILED];
	public const RESUMED_STATUSES = [
		self::STATUS_RESUMED_PENDING,
		self::STATUS_RESUMED_SENT,
		self::STATUS_RESUMED_DONE,
		self::STATUS_RESUMED_FAILED,
		self::STATUS_RESUMED_DROPPED,
	];

	public const PRIORITY_UPLOAD = 1;
	public const PRIORITY_LAZY = 2;

	public static function getTableName(): string
	{
		return 'b_disk_thumbnail_queue';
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
			(new IntegerField('FILE_ID'))
				->configureRequired()
			,
			(new IntegerField('OBJECT_ID'))
				->configureRequired()
			,
			(new EnumField('KIND'))
				->configureRequired()
				->configureValues(array_column(ThumbnailKind::cases(), 'value'))
			,
			(new IntegerField('PRIORITY'))
				->configureRequired()
			,
			(new IntegerField('STATUS'))
				->configureRequired()
			,
			(new IntegerField('ATTEMPTS'))
				->configureRequired()
				->configureDefaultValue(0)
			,
			(new DatetimeField('NOT_BEFORE'))
				->configureRequired()
			,
			(new DatetimeField('SENT_AT'))
				->configureNullable()
			,
			(new IntegerField('ERROR_CODE'))
				->configureNullable()
			,
			(new DatetimeField('CREATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
			(new DatetimeField('UPDATED_AT'))
				->configureRequired()
				->configureDefaultValueNow()
			,
		];
	}
}
