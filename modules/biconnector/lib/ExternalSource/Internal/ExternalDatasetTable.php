<?php
namespace Bitrix\BIConnector\ExternalSource\Internal;

use Bitrix\BIConnector\Internal\Services\TableLink\TableLinkParentGuard;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Data\DeleteResult;
use Bitrix\Main\ORM\EntityError;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\Validators\LengthValidator;
use Bitrix\Main\ORM\Fields\Validators\RegExpValidator;
use Bitrix\Main\Type\DateTime;

/**
 * Class ExternalDatasetTable
 *
 * Fields:
 * <ul>
 * <li> ID int mandatory
 * <li> TYPE string(50) mandatory
 * <li> NAME string(512) mandatory
 * <li> VERBOSE_NAME string(255) optional
 * <li> DESCRIPTION text optional
 * <li> EXTERNAL_CODE string(512) optional
 * <li> DATE_CREATE datetime mandatory
 * <li> DATE_UPDATE datetime optional
 * <li> CREATED_BY_ID int mandatory
 * <li> UPDATED_BY_ID int optional
 * <li> EXTERNAL_ID int optional
 * <li> CSV_DELIMITER string(10) optional
 * <li> CSV_ENCODING string(50) optional
 * <li> CSV_HAS_HEADERS bool optional
 * </ul>
 *
 * @package Bitrix\BIConnector\ExternalSource\Internal
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_ExternalDataset_Query query()
 * @method static EO_ExternalDataset_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_ExternalDataset_Result getById($id)
 * @method static EO_ExternalDataset_Result getList(array $parameters = [])
 * @method static EO_ExternalDataset_Entity getEntity()
 * @method static \Bitrix\BIConnector\ExternalSource\Internal\ExternalDataset createObject($setDefaultValues = true)
 * @method static \Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetCollection createCollection()
 * @method static \Bitrix\BIConnector\ExternalSource\Internal\ExternalDataset wakeUpObject($row)
 * @method static \Bitrix\BIConnector\ExternalSource\Internal\ExternalDatasetCollection wakeUpCollection($rows)
 */

class ExternalDatasetTable extends DataManager
{
	public const TABLE_NAME_REGEXP = '/^[a-z][a-z0-9_]*$/';

	/**
	 * Returns DB table name for entity.
	 *
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_biconnector_external_dataset';
	}

	public static function getObjectClass()
	{
		return ExternalDataset::class;
	}

	public static function getCollectionClass()
	{
		return ExternalDatasetCollection::class;
	}

	/**
	 * Returns entity map definition.
	 *
	 * @return array
	 */
	public static function getMap()
	{
		return [
			new IntegerField(
				'ID',
				[
					'primary' => true,
					'autocomplete' => true,
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_ID_FIELD'),
				]
			),
			new StringField(
				'TYPE',
				[
					'required' => true,
					'validation' => function()
					{
						return[
							new LengthValidator(null, 50),
							new Validator\TypeValidator(),
						];
					},
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_TYPE_FIELD'),
				]
			),
			new StringField(
				'NAME',
				[
					'required' => true,
					'validation' => function()
					{
						return[
							new LengthValidator(null, 250),
							new RegExpValidator(self::TABLE_NAME_REGEXP)
						];
					},
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_NAME_FIELD'),
				]
			),
			new StringField(
				'VERBOSE_NAME',
				[
					'validation' => fn() => [new LengthValidator(null, 255)],
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_VERBOSE_NAME_FIELD'),
				]
			),
			new TextField(
				'DESCRIPTION',
				[
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_DESCRIPTION_FIELD'),
				]
			),
			new StringField(
				'EXTERNAL_CODE',
				[
					'validation' => function()
					{
						return[
							new LengthValidator(null, 512),
						];
					},
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_EXTERNAL_CODE_FIELD'),
				]
			),
			new StringField(
				'EXTERNAL_NAME',
				[
					'validation' => fn() => [new LengthValidator(null, 512)],
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_EXTERNAL_NAME_FIELD'),
				]
			),
			new DatetimeField(
				'DATE_CREATE',
				[
					'required' => true,
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_DATE_CREATE_FIELD'),
					'default_value' => fn() => new DateTime()
				]
			),
			new DatetimeField(
				'DATE_UPDATE',
				[
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_DATE_UPDATE_FIELD'),
				]
			),
			new IntegerField(
				'CREATED_BY_ID',
				[
					'required' => true,
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_CREATED_BY_ID_FIELD'),
				]
			),
			new IntegerField(
				'UPDATED_BY_ID',
				[
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_UPDATED_BY_ID_FIELD'),
				]
			),
			new IntegerField(
				'EXTERNAL_ID',
				[
					'title' => Loc::getMessage('EXTERNAL_DATASET_SETTINGS_ENTITY_EXTERNAL_ID_FIELD'),
				]
			),
			new StringField(
				'CSV_DELIMITER',
				[
					'validation' => fn() => [
						new LengthValidator(null, 10),
						new Validator\DelimiterValidator(),
					],
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_CSV_DELIMITER_FIELD'),
				]
			),
			new StringField(
				'CSV_ENCODING',
				[
					'validation' => fn() => [
						new LengthValidator(null, 50),
						new Validator\EncodingValidator(),
					],
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_CSV_ENCODING_FIELD'),
				]
			),
			new BooleanField(
				'CSV_HAS_HEADERS',
				[
					'values' => ['N', 'Y'],
					'title' => Loc::getMessage('EXTERNAL_DATASET_ENTITY_CSV_HAS_HEADERS_FIELD'),
				]
			),
		];
	}

	/**
	 * Every way to delete a dataset ends here, the deletion of an object included. A dataset whose table is the
	 * parent of a link between tables is not deleted.
	 *
	 * @param mixed $primary
	 *
	 * @return DeleteResult
	 */
	public static function delete($primary)
	{
		static::normalizePrimary($primary);

		try
		{
			return (new TableLinkParentGuard())->deleteDataset(
				$primary,
				static fn(): DeleteResult => parent::delete($primary),
			);
		}
		finally
		{
			// A refused deletion of an object must not leave the object to the next deletion of the same primary
			$primaryAsString = EntityObject::sysSerializePrimary($primary, static::getEntity());
			unset(static::$currentDeletingObjects[static::getEntity()->getDataClass()][$primaryAsString]);
		}
	}

	/**
	 * Deletes related fields, settings and relation with source
	 *
	 * @param Event $event
	 * @return EventResult
	 */
	public static function onBeforeDelete(Event $event): EventResult
	{
		$result = new EventResult();

		$primary = $event->getParameter('id');
		$id = $primary['ID'];

		$deleteFieldsResult = ExternalDatasetFieldTable::deleteByDatasetId($id);
		if (!$deleteFieldsResult->isSuccess())
		{
			$result->addError(new EntityError($deleteFieldsResult->getError()?->getMessage()));
		}

		$deleteSettingsResult = ExternalDatasetFieldFormatTable::deleteByDatasetId($id);
		if (!$deleteSettingsResult->isSuccess())
		{
			$result->addError(new EntityError($deleteSettingsResult->getError()?->getMessage()));
		}

		$deleteRelationResult = ExternalSourceDatasetRelationTable::deleteByDatasetId($id);
		if (!$deleteRelationResult->isSuccess())
		{
			$result->addError(new EntityError($deleteRelationResult->getError()?->getMessage()));
		}

		return $result;
	}
}
