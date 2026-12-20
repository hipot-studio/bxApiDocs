<?php

namespace Bitrix\Mail\Internals;

use Bitrix\Mail\Internals\Entity\SharedSignature;
use Bitrix\Main\Application;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Fields\Field;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\Text\Emoji;

/**
 * Class SharedSignatureTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_SharedSignature_Query query()
 * @method static EO_SharedSignature_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_SharedSignature_Result getById($id)
 * @method static EO_SharedSignature_Result getList(array $parameters = [])
 * @method static EO_SharedSignature_Entity getEntity()
 * @method static \Bitrix\Mail\Internals\Entity\SharedSignature createObject($setDefaultValues = true)
 * @method static \Bitrix\Mail\Internals\EO_SharedSignature_Collection createCollection()
 * @method static \Bitrix\Mail\Internals\Entity\SharedSignature wakeUpObject($row)
 * @method static \Bitrix\Mail\Internals\EO_SharedSignature_Collection wakeUpCollection($rows)
 */
class SharedSignatureTable extends DataManager
{
	public const MYSQL_TEXT_MAX_BYTES = 65535;

	/** Visible to the owner only — the former personal signature. */
	const SCOPE_OWNER = 'owner';

	/** Visible to everyone who uses the assigned mailboxes — the former corporate signature. */
	const SCOPE_SHARED = 'shared';

	/**
	 * @return string[]
	 */
	public static function getScopes(): array
	{
		return [self::SCOPE_OWNER, self::SCOPE_SHARED];
	}

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_mail_shared_signature';
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		return [
			new Entity\IntegerField('ID', [
				'primary' => true,
				'autocomplete' => true,
			]),
			new Entity\IntegerField('CREATED_BY', [
				'required' => true,
			]),
			new Entity\IntegerField('OWNER_ID', [
				'required' => true,
				'default_value' => 0,
			]),
			new Entity\StringField('SCOPE', [
				'required' => true,
				'default_value' => self::SCOPE_SHARED,
			]),
			(new Entity\TextField('SIGNATURE', [
				'save_data_modification' => [Emoji::class, 'getSaveModificator'],
				'fetch_data_modification' => [Emoji::class, 'getFetchModificator'],
			]))->addValidator([self::class, 'validateSignatureStorageLength']),
			// Row of the legacy personal-signature table this signature was copied from. Empty for
			// signatures created straight in the unified model. A unique index over the column is
			// what makes the migration idempotent, see SignatureMigrator.
			// Nullable on purpose: a unique index tolerates any number of NULLs but only one 0.
			new Entity\IntegerField('LEGACY_ID', [
				'nullable' => true,
			]),
			new Entity\DatetimeField('DATE_CREATE', [
				'required' => true,
			]),
			new Entity\DatetimeField('DATE_MODIFY'),
		];
	}

	public static function isSignatureStorageLengthValid(string $signature): bool
	{
		if (Application::getConnection()->getType() !== 'mysql')
		{
			return true;
		}

		return strlen(Emoji::encode($signature)) <= self::MYSQL_TEXT_MAX_BYTES;
	}

	/**
	 * @return bool|string
	 */
	public static function validateSignatureStorageLength(
		mixed $value,
		mixed $primary = null,
		array $row = [],
		?Field $field = null,
	): bool|string
	{
		if (self::isSignatureStorageLengthValid((string)$value))
		{
			return true;
		}

		$field ??= self::getEntity()->getField('SIGNATURE');

		return (new LengthValidator(null, self::MYSQL_TEXT_MAX_BYTES))->validate(
			str_repeat('x', self::MYSQL_TEXT_MAX_BYTES + 1),
			$primary,
			$row,
			$field,
		);
	}

	/**
	 * @return \Bitrix\Main\ORM\Objectify\EntityObject|string
	 */
	public static function getObjectClass()
	{
		return SharedSignature::class;
	}
}
