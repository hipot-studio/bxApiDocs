<?php

namespace Bitrix\Crm\V2\Internal\Model\Duplicate;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\Type\DateTime;

class SearchRunTable extends DataManager
{
	use DeleteByFilterTrait;

	public static function getTableName(): string
	{
		return 'b_crm_dup_search_run';
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))->configurePrimary()->configureAutocomplete(),
			(new IntegerField('USER_ID'))->configureRequired(),
			(new IntegerField('ENTITY_TYPE_ID'))->configureRequired(),
			(new StringField('GRID_ID'))->configureRequired()->configureSize(100),
			(new TextField('FILTER'))->configureRequired(),
			(new TextField('RULE'))->configureRequired(),
			(new StringField('STATUS'))->configureRequired()->configureSize(16),
			(new StringField('PHASE'))->configureRequired()->configureSize(16),
			(new StringField('CLEANUP_STATE'))->configureRequired()->configureSize(16)->configureDefaultValue('none'),
			(new IntegerField('CURSOR_ID'))->configureDefaultValue(0),
			(new StringField('CURSOR_KEY'))->configureSize(200)->configureDefaultValue(''),
			(new StringField('BUCKET_STATE'))->configureSize(16)->configureDefaultValue('pending'),
			(new StringField('BUCKET_REBUILD_CURSOR'))->configureSize(200)->configureDefaultValue(''),
			(new StringField('BUCKET_CHECK_CURSOR'))->configureSize(200)->configureDefaultValue(''),
			(new IntegerField('PROCESSED_ITEMS'))->configureDefaultValue(0),
			(new IntegerField('TOTAL_ITEMS'))->configureDefaultValue(0),
			(new IntegerField('TOTAL_ENTITIES'))->configureNullable(),
			(new IntegerField('FOUND_GROUPS'))->configureDefaultValue(0),
			(new IntegerField('LAST_GROUP_ID'))->configureDefaultValue(0),
			(new BooleanField('AUTO_MERGE'))->configureValues('N', 'Y')->configureDefaultValue('N'),
			(new IntegerField('AUTO_MERGE_GROUP_CURSOR'))->configureDefaultValue(0),
			(new IntegerField('AUTO_MERGE_GROUP_ID'))->configureDefaultValue(0),
			(new IntegerField('AUTO_MERGE_SURVIVOR_ID'))->configureDefaultValue(0),
			(new IntegerField('AUTO_MERGE_ENTITY_CURSOR'))->configureDefaultValue(0),
			(new TextField('AUTO_MERGE_PICK_STATE'))->configureNullable(),
			(new IntegerField('AUTO_MERGE_ENTITY_SCAN_CURSOR'))->configureDefaultValue(0),
			(new IntegerField('AUTO_MERGE_VERIFY_CURSOR'))->configureDefaultValue(0),
			(new IntegerField('SKIPPED_BUCKETS'))->configureDefaultValue(0),
			(new IntegerField('RETRY_COUNT'))->configureDefaultValue(0),
			(new StringField('ERROR_CODE'))->configureSize(50)->configureNullable(),
			// When the run first entered the current unbroken Deferred streak; null while the run
			// is not deferred. SearchRunner::guardAccess() uses it to cut a deferred run off by
			// elapsed time rather than a count of retries.
			(new DatetimeField('DEFERRED_AT'))->configureNullable(),
			(new DatetimeField('CREATED_AT'))->configureDefaultValue(static fn(): DateTime => new DateTime()),
			(new DatetimeField('UPDATED_AT'))->configureDefaultValue(static fn(): DateTime => new DateTime()),
		];
	}
}

