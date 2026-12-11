<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\AvailabilityRule;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\InsertIgnore;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddInsertIgnoreTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\UserAccessTable;

/**
 * Sparse storage of who may see a system field of a CRM entity: a row grants one access code the
 * right to one field, the absence of rows for a field leaves it visible to everyone. A row saying
 * "visible to everyone" is never written - its equivalent is having no rows at all.
 *
 * The shape of a row is taken from the platform permission model
 * ({@see \Bitrix\Main\UserField\Access\Permission\UserFieldPermissionTable}): `ACCESS_CODE` +
 * `PERMISSION_ID` + `VALUE`, with the access code joined to {@see UserAccessTable}. Its storage
 * itself cannot be reused - it addresses a field by the id of a user field record, which a system
 * field does not have - so the key differs in exactly two things: the field is addressed by its
 * canonical name, and a pipeline is part of the address.
 *
 * `CATEGORY_ID` {@see AvailabilityRule::CATEGORY_ID_ALL} is the special "all pipelines" level,
 * inherited by pipelines created later; `ACCESS_CODE` {@see AvailabilityRule::ACCESS_CODE_ALL} is the
 * record that lifts that level for one pipeline. Both are values of the columns and not separate
 * flags: a row carries no second mark of its kind. Every other value of `CATEGORY_ID`, zero included,
 * is a pipeline of the entity type.
 *
 * Written through {@see \Bitrix\Crm\V2\Internal\Repository\SystemField\AvailabilityRepository} only.
 * A raw query would bypass the ORM cache purge this model does on every write, and the setting would
 * keep answering with the old value until the cache expires.
 *
 * @internal
 */
final class FieldAvailabilityTable extends DataManager
{
	use AddInsertIgnoreTrait;
	use DeleteByFilterTrait;

	/** The columns of the unique index of the table: one addressee of one field of one pipeline along one axis. */
	private const UNIQUE_KEY = ['ENTITY_TYPE_ID', 'CATEGORY_ID', 'FIELD_NAME', 'PERMISSION_ID', 'ACCESS_CODE'];

	public static function getTableName(): string
	{
		return 'b_crm_system_field_availability';
	}

	/**
	 * The insert that leaves a row of the same address alone instead of failing on it. The address is named
	 * rather than left to the primary key, so that the row the insert met is the one its result points to.
	 */
	protected static function getInsertIgnoreStrategy(): AddStrategy
	{
		return new InsertIgnore(static::getEntity(), self::UNIQUE_KEY);
	}

	public static function getMap(): array
	{
		return [
			(new IntegerField('ID'))
				->configurePrimary()
				->configureAutocomplete()
			,
			(new IntegerField('ENTITY_TYPE_ID'))
				->configureRequired()
			,
			(new IntegerField('CATEGORY_ID'))
				->configureRequired()
				->configureDefaultValue(AvailabilityRule::CATEGORY_ID_ALL)
			,
			(new StringField('FIELD_NAME'))
				->configureRequired()
				->configureSize(64)
			,
			(new StringField('PERMISSION_ID'))
				->configureRequired()
				->configureSize(20)
			,
			(new StringField('ACCESS_CODE'))
				->configureRequired()
				->configureSize(100)
			,
			(new IntegerField('VALUE'))
				->configureRequired()
			,
			(new DatetimeField('CREATED_TIME'))
				->configureRequired()
			,
			new Reference(
				'USER_ACCESS',
				UserAccessTable::class,
				Join::on('this.ACCESS_CODE', 'ref.ACCESS_CODE'),
			),
		];
	}
}
