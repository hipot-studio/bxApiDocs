<?php

namespace Bitrix\Sign\Internal;

use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Data\Internal\DeleteByFilterTrait;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\Security\Random;
use Bitrix\Main\Text\Emoji;
use Bitrix\Sign\File;
use Bitrix\Sign\Internal\Document\TemplateTable;
use Bitrix\Sign\Type\Document\CreationSourceType;
use Bitrix\Sign\Type\Document\ExternalDateCreateSourceType;
use Bitrix\Sign\Type\Document\ExternalIdSourceType;
use Bitrix\Sign\Type\Document\InitiatedByType;
use Bitrix\Sign\Type\Document\ProcessingMethod;
use Bitrix\Sign\Type\DocumentStatus;

/**
 * Class DocumentTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_Document_Query query()
 * @method static EO_Document_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_Document_Result getById($id)
 * @method static EO_Document_Result getList(array $parameters = [])
 * @method static EO_Document_Entity getEntity()
 * @method static \Bitrix\Sign\Internal\Document createObject($setDefaultValues = true)
 * @method static \Bitrix\Sign\Internal\DocumentCollection createCollection()
 * @method static \Bitrix\Sign\Internal\Document wakeUpObject($row)
 * @method static \Bitrix\Sign\Internal\DocumentCollection wakeUpCollection($rows)
 */
class DocumentTable extends Entity\DataManager
{
	use DeleteByFilterTrait;

	public static function getObjectClass()
	{
		return Document::class;
	}

	public static function getCollectionClass()
	{
		return DocumentCollection::class;
	}

	/**
	 * Returns DB table name for entity.
	 * @return string
	 */
	public static function getTableName(): string
	{
		return 'b_sign_document';
	}

	/**
	 * Returns entity map definition.
	 * @return array
	 */
	public static function getMap(): array
	{
		return [
			'ID' => new Entity\IntegerField('ID', [
				'primary' => true,
				'autocomplete' => true,
				'title' => 'ID',
			]),
			'TITLE' => new Entity\StringField('TITLE', [
				'title' => 'Title',
			]),
			'HASH' => new Entity\StringField('HASH', [
				'title' => 'Hash',
			]),
			'SEC_CODE' => new Entity\StringField('SEC_CODE', [
				'title' => 'Access code',
				'default_value' => Random::getString(20, true),
			]),
			'HOST' => new Entity\StringField('HOST', [
				'title' => 'Host',
			]),
			'BLANK_ID' => new Entity\IntegerField('BLANK_ID', [
				'title' => 'Blank id',
				'required' => true,
			]),
			'ENTITY_TYPE' => new Entity\StringField('ENTITY_TYPE', [
				'title' => 'Entity type',
				'required' => true,
			]),
			'ENTITY_ID' => new Entity\IntegerField('ENTITY_ID', [
				'title' => 'Entity id',
				'required' => true,
			]),
			'META' => (new \Bitrix\Main\ORM\Fields\ArrayField('META', [
				'title' => 'Meta information',
			]))->configureSerializationJson(),
			'PROCESSING_STATUS' => new Entity\StringField('PROCESSING_STATUS', [
				'title' => 'Processing status',
				'required' => true,
				'default_value' => 'B',
			]),
			'PROCESSING_ERROR' => new Entity\StringField('PROCESSING_ERROR', [
				'title' => 'Processing error message',
			]),
			'LANG_ID' => new Entity\StringField('LANG_ID', [
				'title' => 'Language id (used for communications)',
				'default_value' => LANGUAGE_ID,
			]),
			'RESULT_FILE_ID' => new Entity\IntegerField('RESULT_FILE_ID', [
				'title' => 'Result file',
			])
			,'CREATED_BY_ID' => new Entity\IntegerField('CREATED_BY_ID', [
				'title' => 'Created by user ID',
				'required' => true,
			]),
			'MODIFIED_BY_ID' => new Entity\IntegerField('MODIFIED_BY_ID', [
				'title' => 'Modified by user ID',
				'required' => true,
			]),
			'DATE_CREATE' => new Entity\DatetimeField('DATE_CREATE', [
				'title' => 'Created on',
				'required' => true,
			]),
			'DATE_MODIFY' => new Entity\DatetimeField('DATE_MODIFY', [
				'title' => 'Modified on',
				'required' => true,
			]),
			'DATE_SIGN' => new Entity\DatetimeField('DATE_SIGN', [
				'title' => 'Signed on',
			]),
			'STATUS' => new Entity\StringField('STATUS', [
				'title' => 'Status',
				'required' => true,
				'default_value' => DocumentStatus::NEW,
			]),
			'UID' => new Entity\StringField('UID', [
				'title' => 'UID',
			]),
			'SCENARIO' => (new Entity\IntegerField('SCENARIO', [
				'title' => 'SCENARIO',
			]))
				->configureNullable()
			,
			'VERSION' => (new Entity\IntegerField('VERSION', [
				'title' => 'VERSION',
			]))
				->configureDefaultValue(1)
			,
			'COMPANY_ENTITY_ID' => (new Entity\IntegerField('COMPANY_ENTITY_ID'))
				->configureNullable()
			,
			'COMPANY_UID' => (new Entity\StringField('COMPANY_UID'))
				->configureNullable()
				->addValidator(new Entity\Validator\Length(32, 32))
			,
			'REPRESENTATIVE_ID' => (new Entity\IntegerField('REPRESENTATIVE_ID'))
				->configureNullable()
			,
			'PARTIES' => (new Entity\IntegerField('PARTIES'))
				->configureNullable()
				->configureDefaultValue(2)
			,
			'EXTERNAL_ID' => (new Entity\StringField('EXTERNAL_ID'))
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 255))
			,
			'REGION_DOCUMENT_TYPE' => (new Entity\StringField('REGION_DOCUMENT_TYPE'))
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 255))
			,
			(new IntegerField('SCHEME'))
				->configureTitle('Scheme')
				->configureNullable(false)
				->configureDefaultValue(0)
			,
			(new IntegerField('STOPPED_BY_ID'))
				->configureTitle('Stopped by id')
				->configureNullable()
				->configureRequired(false)
			,
			(new Entity\DatetimeField('EXTERNAL_DATE_CREATE'))
				->configureTitle('External Registration date')
				->configureNullable()
				->configureRequired(false)
			,
			(new Entity\StringField('PROVIDER_CODE'))
				->configureTitle("Provider code")
				->configureSize(255)
				->configureNullable()
			,
			(new IntegerField('TEMPLATE_ID'))
				->configureTitle('Template ID')
				->configureNullable()
			,
			(new IntegerField('GROUP_ID'))
				->configureTitle('Group ID')
				->configureNullable()
			,
			(new Entity\ReferenceField(
				'TEMPLATE',
				TemplateTable::class,
				['=this.TEMPLATE_ID' => 'ref.ID'],
			)),
			(new Entity\ReferenceField(
				'MEMBER',
				MemberTable::class,
				['=this.ID' => 'ref.DOCUMENT_ID'],
			)),
			(new IntegerField('CHAT_ID'))
				->configureTitle('Chat ID')
				->configureNullable()
			,
			(new IntegerField('CREATED_FROM_DOCUMENT_ID'))
				->configureTitle('Created from document ID')
				->configureNullable()
			,
			(new IntegerField('INITIATED_BY_TYPE'))
				->configureTitle('Initiated by type')
				->configureRequired()
				->configureDefaultValue(InitiatedByType::COMPANY->toInt())
			,
			(new IntegerField('HCMLINK_COMPANY_ID'))
				->configureTitle('HcmLink Company ID')
				->configureNullable()
			,
			(new Entity\DatetimeField('DATE_STATUS_CHANGED'))
				->configureTitle('Status changed date')
				->configureNullable()
			,
			(new IntegerField('EXTERNAL_ID_SOURCE_TYPE'))
				->configureTitle('External ID source type')
				->configureRequired()
				->configureDefaultValue(ExternalIdSourceType::MANUAL->toInt())
			,
			(new IntegerField('EXTERNAL_DATE_CREATE_SOURCE_TYPE'))
				->configureTitle('Date source type')
				->configureRequired()
				->configureDefaultValue(ExternalDateCreateSourceType::MANUAL->toInt())
			,
			(new IntegerField('HCMLINK_EXTERNAL_ID_SETTING_ID'))
				->configureTitle('HcmLink external ID setting ID')
				->configureNullable()
			,
			(new IntegerField('HCMLINK_DATE_SETTING_ID'))
				->configureTitle('HcmLink date setting id')
				->configureNullable()
			,
			(new IntegerField('HCMLINK_DOCUMENT_TYPE_SETTING_ID'))
				->configureTitle('HcmLink document type setting id')
				->configureNullable()
			,
			(new Entity\DatetimeField('DATE_SIGN_UNTIL'))
				->configureTitle('Sign until date')
				->configureNullable()
			,
			(new Entity\StringField('CONFIGURED_DATE_FORMAT'))
				->configureTitle('Configured date format')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 50))
			,
			(new IntegerField('CREATION_SOURCE_TYPE'))
				->configureTitle('Creation source type')
				->configureRequired()
				->configureDefaultValue(CreationSourceType::UNKNOWN->toInt())
			,
			(new Entity\StringField('CREATION_SOURCE_ID'))
				->configureTitle('Creation source ID')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 32))
			,
			(new IntegerField('CREATION_SOURCE_ENTITY_TYPE_ID'))
				->configureTitle('Creation source entity type ID')
				->configureNullable()
			,
			(new IntegerField('CREATION_SOURCE_ENTITY_ID'))
				->configureTitle('Creation source entity ID')
				->configureNullable()
			,
			(new Entity\TextField('INVITE_MESSAGE'))
				->configureTitle('Message attached to the invitation to sign')
				->configureNullable()
				// free user text: four-byte characters are lost when the connection charset is utf8mb3.
				// Only strings are converted: Emoji turns null into an empty string, which would
				// replace "no message" with "an empty message" on the nullable column.
				// Emoji::decode is a preg_replace_callback with the /u modifier and returns null on a
				// broken UTF-8 sequence: keep the stored text so the next update cannot overwrite it.
				->addSaveDataModifier(static fn($value) => is_string($value) ? Emoji::encode($value) : $value)
				->addFetchDataModifier(
					static fn($value) => is_string($value) ? (Emoji::decode($value) ?? $value) : $value,
				)
			,
			(new Entity\StringField('MUTATION_TOKEN'))
				->configureTitle('Active mutation token')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 64))
			,
			(new Entity\DatetimeField('MUTATION_STARTED_AT'))
				->configureTitle('Active mutation start time')
				->configureNullable()
			,
			(new Entity\StringField('MUTATION_KIND'))
				->configureTitle('Active mutation kind')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 32))
			,
			(new Entity\StringField('MUTATION_PHASE'))
				->configureTitle('Active mutation phase')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 32))
			,
			(new Entity\IntegerField('MUTATION_OPERATION_ID'))
				->configureTitle('Active wizard operation ID')
				->configureNullable()
			,
			(new \Bitrix\Main\ORM\Fields\ArrayField('MUTATION_CONTEXT'))
				->configureTitle('Active mutation context')
				->configureSerializationJson()
			,
			(new IntegerField('PROCESSING_METHOD'))
				->configureTitle('Processing method')
				->configureRequired()
				->configureDefaultValue(ProcessingMethod::SIGN->toInt())
			,
			(new Entity\StringField('RESPONSIBLE_ENTITY_TYPE'))
				->configureTitle('Entity of the responsible for the processing')
				->configureNullable()
				->addValidator(new Entity\Validator\Length(null, 20))
			,
			(new IntegerField('RESPONSIBLE_ENTITY_ID'))
				->configureTitle('Responsible for the processing')
				->configureNullable()
			,
			(new Entity\BooleanField('TASK_ENABLED'))
				->configureTitle('Task for the responsible is asked for')
				->configureRequired()
				->configureValues(0, 1)
				->configureDefaultValue(false)
			,
			(new IntegerField('TASK_DEADLINE_DAYS'))
				->configureTitle('Days given to the responsible')
				->configureNullable()
			,
			(new IntegerField('TASK_ID'))
				->configureTitle('Task created for the responsible')
				->configureNullable()
			,
			(new IntegerField('RESPONSIBLE_SET_BY_ID'))
				->configureTitle('User who set the responsible and the task')
				->configureNullable()
			,
			(new Entity\TextField('CANCEL_REASON'))
				->configureTitle('Reason the representative cancelled the document')
				->configureNullable()
				// free user text shown to the employee: treated as INVITE_MESSAGE above, and the
				// conditional write of DocumentRepository encodes the value the same way.
				->addSaveDataModifier(static fn($value) => is_string($value) ? Emoji::encode($value) : $value)
				->addFetchDataModifier(
					static fn($value) => is_string($value) ? (Emoji::decode($value) ?? $value) : $value
				)
			,
		];
	}

	/**
	 * Before delete handler.
	 * @param Entity\Event $event Event instance.
	 * @return Entity\EventResult
	 */
	public static function onBeforeDelete(Entity\Event $event): Entity\EventResult
	{
		$result = new Entity\EventResult();
		$primary = $event->getParameter('primary');

		if ($primary['ID'] ?? null)
		{
			// delete document file
			$res = self::getList([
				'select' => [
					'RESULT_FILE_ID',
				],
				'filter' => [
					'ID' => $primary['ID'],
				],
				'limit' => 1,
			]);
			if ($row = $res->fetch())
			{
				if ($row['RESULT_FILE_ID'])
				{
					File::delete($row['RESULT_FILE_ID']);
				}
			}

			// delete linked data
			$entities = [
				MemberTable::class,
			];
			/** @var \Bitrix\Main\Entity\DataManager $entity */
			foreach ($entities as $entity)
			{
				$res = $entity::getList([
					'select' => [
						'ID',
					],
					'filter' => [
						'DOCUMENT_ID' => $primary['ID'],
					],
				]);
				while ($row = $res->fetch())
				{
					$resDel = $entity::delete($row['ID']);

					if (!$resDel->isSuccess())
					{
						$error = $resDel->getErrors()[0];
						$result->addError(new \Bitrix\Main\ORM\EntityError(
							$error->getMessage(),
							$error->getCode(),
						));

						break;
					}
				}
			}
		}

		return $result;
	}
}
