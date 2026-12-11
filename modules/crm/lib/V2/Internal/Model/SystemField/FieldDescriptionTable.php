<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Model\SystemField;

use Bitrix\Crm\V2\Internal\Entity\SystemField\FieldDescription;
use Bitrix\Main\ORM\Data\AddStrategy\Contract\AddStrategy;
use Bitrix\Main\ORM\Data\AddStrategy\Merge;
use Bitrix\Main\ORM\Data\AddStrategy\Trait\AddMergeTrait;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;

/**
 * Per-language storage of the descriptions an administrator writes for the system fields of a CRM
 * entity: a row is the text of one language of one field of one pipeline, and a field nobody
 * described has no rows at all.
 *
 * The address of a row - entity type, pipeline, canonical name of the field, language - is the unique
 * key of the table, so one language of one field is one row and a repeated write updates it instead
 * of adding a second text. `LANGUAGE_ID` is as wide as in `b_user_field_lang`, the language storage of
 * user fields; `UPDATED_TIME` is what that storage lacks and what the choice of the language of a
 * reader needs ({@see FieldDescription}).
 *
 * `DESCRIPTION` is wider than the limit an administrator is allowed to type
 * ({@see \Bitrix\Crm\V2\Internal\Service\SystemField\SystemFieldGuard}): the limit is a rule of the
 * setting and is checked on the write, while the column only has to hold what the rule lets through.
 *
 * Written through {@see \Bitrix\Crm\V2\Internal\Repository\SystemField\DescriptionRepository} only.
 * A raw query would bypass the ORM cache purge this model does on every write, and a description
 * would keep being shown in its previous wording until the cache expires.
 *
 * @internal
 */
final class FieldDescriptionTable extends DataManager
{
	use AddMergeTrait;
	use DeleteByFilterTrait;

	/** The columns of the unique index of the table, which are the whole address of a text. */
	private const UNIQUE_KEY = ['ENTITY_TYPE_ID', 'CATEGORY_ID', 'FIELD_NAME', 'LANGUAGE_ID'];

	public static function getTableName(): string
	{
		return 'b_crm_system_field_description';
	}

	/**
	 * The write that replaces the text a row of the same address already holds instead of failing on it. The
	 * address is named rather than left to the primary key: PostgreSQL resolves a conflict only on the index
	 * it is told about, and a conflict on this one would fail the statement instead of updating the row.
	 */
	protected static function getMergeStrategy(): AddStrategy
	{
		return new Merge(static::getEntity(), self::UNIQUE_KEY);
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
				->configureDefaultValue(FieldDescription::CATEGORY_ID_ALL)
			,
			(new StringField('FIELD_NAME'))
				->configureRequired()
				->configureSize(64)
			,
			(new StringField('LANGUAGE_ID'))
				->configureRequired()
				->configureSize(2)
			,
			(new StringField('DESCRIPTION'))
				->configureSize(255)
			,
			(new StringField('HELP_ARTICLE_CODE'))
				->configureSize(50)
			,
			(new DatetimeField('UPDATED_TIME'))
				->configureRequired()
			,
			(new IntegerField('UPDATED_BY'))
				->configureRequired()
			,
		];
	}
}
