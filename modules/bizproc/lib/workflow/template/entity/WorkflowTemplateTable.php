<?php

namespace Bitrix\Bizproc\Workflow\Template\Entity;

use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Access\PermissionCache;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Internal\Model\PermissionTable;
use Bitrix\Bizproc\Internal\Model\AiAgent\AgentAccessRequestTable;
use Bitrix\Bizproc\Internal\Model\AiAgent\AgentMemberTable;
use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowTemplatePilotTable;
use Bitrix\Bizproc\Internal\Model\Trigger\WorkflowTemplateTriggerKeyTable;
use Bitrix\Bizproc\Internal\Model\WorkflowTemplateFileTable;
use Bitrix\Bizproc\Internal\Feature\AiAgent\TemplateDigestFlag;
use Bitrix\Bizproc\Internal\Helper\RowLockHelper;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\PilotVersionRepository;
use Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version\TemplateRevisionService;
use Bitrix\Bizproc\Internal\Service\DayPlanBot\DayPlanBotSyncService;
use Bitrix\Bizproc\Internal\Service\LastValues\CaptureService;
use Bitrix\Bizproc\Internal\Service\Pilot\CommonRevisionWriter;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotCascadeHandler;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotPresence;
use Bitrix\Bizproc\Internal\Service\StartPoint\StartPointRegistryReader;
use Bitrix\Bizproc\Internal\Service\TemplateDigest\TemplateDigestWriter;
use Bitrix\Bizproc\Internal\Service\WorkflowTemplate\ConstantsFileService;
use Bitrix\Bizproc\Workflow\Template\Note\Entity\TemplateNoteMessageTable;
use Bitrix\Bizproc\Workflow\Template\Note\Entity\TemplateNoteTable;
use Bitrix\Bizproc\Workflow\Template\Tpl;
use Bitrix\Bizproc\Workflow\Template\UpdateByFilterTrait;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateChangeTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable;
use Bitrix\Bizproc\Workflow\Template\WorkflowTemplateLockTable;
use Bitrix\Main;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\ORM;
use Bitrix\Main\ORM\Event;
use Bitrix\Main\Web\Json;
use Bitrix\Bizproc\Api\Enum\Template\CreateSource;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;

/**
 * Class WorkflowTemplateTable
 *
 * DO NOT WRITE ANYTHING BELOW THIS
 *
 * <<< ORMENTITYANNOTATION
 * @method static EO_WorkflowTemplate_Query query()
 * @method static EO_WorkflowTemplate_Result getByPrimary($primary, array $parameters = [])
 * @method static EO_WorkflowTemplate_Result getById($id)
 * @method static EO_WorkflowTemplate_Result getList(array $parameters = [])
 * @method static EO_WorkflowTemplate_Entity getEntity()
 * @method static \Bitrix\Bizproc\Workflow\Template\Tpl createObject($setDefaultValues = true)
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection createCollection()
 * @method static \Bitrix\Bizproc\Workflow\Template\Tpl wakeUpObject($row)
 * @method static \Bitrix\Bizproc\Workflow\Template\Entity\EO_WorkflowTemplate_Collection wakeUpCollection($rows)
 */
class WorkflowTemplateTable extends Main\ORM\Data\DataManager
{
	// the owner of a launched copy is handed over only while it is still the expected one;
	// the static updateByFilter() is internal, used only by AiAgentRepository::changeOwnerIfCurrent() for this CAS,
	// and writes past ORM events and cache resets
	use UpdateByFilterTrait;

	/**
	 * MODIFIED a template had before an update that keeps its body, by ID, until the update is done.
	 *
	 * @var array<int, Main\Type\DateTime|null>
	 */
	private static array $modifiedBeforeUpdate = [];

	/**
	 * @return string
	 */
	public static function getTableName()
	{
		return 'b_bp_workflow_template';
	}

	public static function getObjectClass()
	{
		return Tpl::class;
	}

	/**
	 * Locks the row of one template until the transaction of the caller ends - the point every write that
	 * has to see the template the way it will leave it serializes on.
	 *
	 * Outside a transaction the lock is taken and given back at once, which buys the caller nothing.
	 *
	 * @return bool whether there is a row of that template to lock at all
	 */
	public static function lockRow(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		return RowLockHelper::lockRows(static::class, ['=ID' => $templateId], ['ID']) !== [];
	}

	/**
	 * @return array
	 */
	public static function getMap()
	{
		$serializeCallback = [__CLASS__, 'toSerializedForm'];
		$unserializeCallback = [__CLASS__, 'getFromSerializedForm'];

		return [
			'ID' => [
				'data_type' => 'integer',
				'primary' => true,
				'autocomplete' => true,
			],
			'MODULE_ID' => [
				'data_type' => 'string',
			],
			'ENTITY' => [
				'data_type' => 'string',
			],
			'DOCUMENT_TYPE' => [
				'data_type' => 'string',
			],
			'DOCUMENT_STATUS' => [
				'data_type' => 'string',
			],
			'AUTO_EXECUTE' => [
				'data_type' => 'integer',
			],
			'NAME' => [
				'data_type' => 'string',
			],
			'DESCRIPTION' => [
				'data_type' => 'string',
			],
			'TEMPLATE' => (
				(new Main\ORM\Fields\ArrayField('TEMPLATE'))
					->configureSerializeCallback($serializeCallback)
					->configureUnserializeCallback($unserializeCallback)
			),
			'PARAMETERS' => (
				(new Main\ORM\Fields\ArrayField('PARAMETERS'))
					->configureSerializeCallback($serializeCallback)
					->configureUnserializeCallback($unserializeCallback)
			),
			'VARIABLES' => (
				(new Main\ORM\Fields\ArrayField('VARIABLES'))
					->configureSerializeCallback($serializeCallback)
					->configureUnserializeCallback($unserializeCallback)
			),
			'CONSTANTS' => (
				(new Main\ORM\Fields\ArrayField('CONSTANTS'))
					->configureSerializeCallback($serializeCallback)
					->configureUnserializeCallback($unserializeCallback)
			),
			'MODIFIED' => [
				'data_type' => 'datetime',
			],
			'IS_MODIFIED' => [
				'data_type' => 'boolean',
				'values' => ['N', 'Y'],
			],
			'USER_ID' => [
				'data_type' => 'integer',
			],
			'SYSTEM_CODE' => [
				'data_type' => 'string',
			],
			'ACTIVE' => [
				'data_type' => 'boolean',
				'values' => ['N', 'Y'],
			],
			'ORIGINATOR_ID' => [
				'data_type' => 'string',
			],
			'ORIGIN_ID' => [
				'data_type' => 'string',
			],
			'USER' => [
				'data_type' => Main\UserTable::class,
				'reference' => [
					'=this.USER_ID' => 'ref.ID',
				],
				'join_type' => 'LEFT',
			],
			'IS_SYSTEM' => [
				'data_type' => 'boolean',
				'values' => ['N', 'Y'],
			],
			'SORT' => [
				'data_type' => 'integer',
				'default_value' => 10,
			],
			'TYPE' => [
				'data_type' => 'enum',
				'values' => array_column(WorkflowTemplateType::cases(), 'value'),
				'default_value' => 'default',
			],
			new \Bitrix\Main\ORM\Fields\Relations\OneToMany(
				'TEMPLATE_SETTINGS',
				\Bitrix\Bizproc\Workflow\Template\WorkflowTemplateSettingsTable::class,
				'TEMPLATE'
			),
			new \Bitrix\Main\ORM\Fields\Relations\OneToMany(
				'TEMPLATE_DRAFT',
				\Bitrix\Bizproc\Workflow\Template\WorkflowTemplateDraftTable::class,
				'TEMPLATE'
			),
			'CREATED_BY' => [
				'data_type' => 'integer',
			],
			'UPDATED_BY' => [
				'data_type' => 'integer',
			],
			'ACTIVATED_BY' => [
				'data_type' => 'integer',
			],
			'ACTIVATED_AT' => [
				'data_type' => 'datetime',
			],
			'CREATE_SOURCE' => [
				'data_type' => 'enum',
				'values' => array_column(CreateSource::cases(), 'value'),
			],
			// The moment the template first became a published process. Empty for the templates that
			// existed before the column: they are not treated as new.
			(new ORM\Fields\DatetimeField('FIRST_PUBLISHED_AT'))->configureNullable(),
			new ORM\Fields\Relations\Reference(
				'UPDATED_USER',
				Main\UserTable::class,
				ORM\Query\Join::on('this.UPDATED_BY', 'ref.ID'),
				['join_type' => 'LEFT'],
			),
			new ORM\Fields\Relations\Reference(
				'CREATED_USER',
				Main\UserTable::class,
				ORM\Query\Join::on('this.CREATED_BY', 'ref.ID'),
				['join_type' => 'LEFT'],
			),
		];
	}

	public static function getFromSerializedForm($value)
	{
		if (!empty($value))
		{
			if (!str_starts_with($value, 'a:') && function_exists('gzuncompress'))
			{
				$value1 = @gzuncompress($value);
				if ($value1 !== false)
				{
					$value = $value1;
				}
			}

			$value = unserialize($value, ['allowed_classes' => false]);
			if (!is_array($value))
			{
				$value = [];
			}
		}
		else
		{
			$value = [];
		}

		return $value;
	}

	public static function toSerializedForm($value)
	{
		if (empty($value))
		{
			return null;
		}

		$buffer = serialize($value);
		if (self::shouldUseCompression())
		{
			$buffer = gzcompress($buffer, 9);
		}

		return $buffer;
	}

	public static function getIdsByDocument(array $documentType): array
	{
		$documentType = \CBPHelper::ParseDocumentId($documentType);
		$rows = static::getList([
			'select' => ['ID'],
			'filter' => [
				'=MODULE_ID' => $documentType[0],
				'=ENTITY' => $documentType[1],
				'=DOCUMENT_TYPE' => $documentType[2],
			],
		])->fetchAll();

		return array_column($rows, 'ID');
	}

	private static function shouldUseCompression(): bool
	{
		static $useCompression;
		if ($useCompression === null)
		{
			$useCompression = \CBPWorkflowTemplateLoader::useGZipCompression();
		}

		return $useCompression;
	}

	public static function encodeJson($value)
	{
		if (empty($value))
		{
			return null;
		}

		return Json::encode($value, 0);
	}

	public static function decodeJson($value)
	{
		if (!empty($value))
		{
			return Json::decode($value);
		}

		return $value;
	}

	/**
	 * The ORM calls it after every add, update and delete, a write by SQL is expected to call it too. The start
	 * points of the catalogue depend on the active, the type and the system code of a template.
	 */
	public static function cleanCache(): void
	{
		parent::cleanCache();
		StartPointRegistryReader::invalidateCatalog();
	}

	public static function add(array $data)
	{
		$connection = Main\Application::getConnection();
		$connection->startTransaction();
		try
		{
			$result = parent::add($data);
		}
		catch (\Throwable $exception)
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (\Throwable)
			{
			}

			throw $exception;
		}
		if ($result->isSuccess())
		{
			$connection->commitTransaction();
		}
		else
		{
			try
			{
				$connection->rollbackTransaction();
			}
			catch (Main\DB\TransactionException $exception)
			{
				// MySQL reports a nested rollback after successfully rolling back the savepoint.
				if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
				{
					throw $exception;
				}
			}
		}

		return $result;
	}

	public static function onAfterAdd(Event $event): void
	{
		$id = $event->getParameter('primary')['ID'];
		// The insert owns the new row until commit. Purge a reused ID before any new-generation hooks run,
		// without acquiring a global membership lock while the caller already owns a transaction.
		AgentAccessRequestTable::deleteByFilter(['=TEMPLATE_ID' => (int)$id]);
		AgentMemberTable::deleteByFilter(['=TEMPLATE_ID' => (int)$id]);
		$template = $event->getParameter('fields')['TEMPLATE'] ?? null;
		$revision = is_array($template) ? self::calculateRevision($template) : null;
		if (is_array($template))
		{
			$active = ($event->getParameter('fields')['ACTIVE'] ?? 'Y') === 'Y';
			WorkflowTemplateTriggerTable::onTemplateAdd(
				$id,
				$template,
				$active,
				self::findGraphAuthorId($event->getParameter('fields')),
			);
			(new CommonRevisionWriter())->writeCommonRevision((int)$id, $template, $revision);
		}

		$constants = $event->getParameter('fields')['CONSTANTS'] ?? null;
		if (is_array($constants))
		{
			self::getConstantsFileService()->add($id, $constants);
		}

		// unconditional: a row left by a deletion past the ORM under the same ID is overwritten or deleted
		if (self::writesTypeOtherThanNodes($event->getParameter('fields') ?? []))
		{
			self::getTemplateDigestWriter()->forget((int)$id);
		}
		else
		{
			self::getTemplateDigestWriter()->rewrite((int)$id, is_array($template) ? $template : null, $revision);
		}
	}

	public static function onBeforeUpdate(Event $event): ORM\EventResult
	{
		$fields = $event->getParameter('fields') ?? [];
		$id = (int)$event->getParameter('primary')['ID'];
		unset(self::$modifiedBeforeUpdate[$id]);

		if (self::writesBodyOrType($fields))
		{
			self::getTemplateDigestWriter()->forgetBeforeBodyWrite($id);
		}
		elseif (self::findWrittenModified($fields) !== false && Feature::isEnabled(TemplateDigestFlag::class))
		{
			self::$modifiedBeforeUpdate[$id] = self::readModified($id);
		}

		return new ORM\EventResult();
	}

	public static function onAfterUpdate(Event $event): void
	{
		$fields = $event->getParameter('fields');
		$template = $fields['TEMPLATE'] ?? null;
		$active = $fields['ACTIVE'] ?? null;
		$id = $event->getParameter('primary')['ID'];
		CaptureService::forgetTemplateVersion((int)$id);
		$revision = is_array($template) ? self::calculateRevision($template) : null;
		$hasModifiedBefore = array_key_exists((int)$id, self::$modifiedBeforeUpdate);
		$modifiedBefore = self::$modifiedBeforeUpdate[(int)$id] ?? null;
		unset(self::$modifiedBeforeUpdate[(int)$id]);

		if (is_array($template))
		{
			WorkflowTemplateDraftTable::deleteByTemplateId($id);

			// the pilot is stopped only once the fingerprint of the new common scheme is really stored:
			// stopping it without one would leave the template marked as published to a pilot and with no
			// common version recorded, and the visibility rule hides such a template from everyone
			if ((new CommonRevisionWriter())->writeCommonRevisionForUpdate((int)$id, $template, $revision))
			{
				(new PilotCascadeHandler())->onCommonSchemeWritten(
					(int)$id,
					deferCacheInvalidation: true,
				);
			}
		}

		if (self::writesBodyOrType($fields ?? []))
		{
			// a template of another type has no digest, and the one it had is deleted before the write
			if (!self::writesTypeOtherThanNodes($fields))
			{
				self::getTemplateDigestWriter()->rewrite(
					(int)$id,
					is_array($template) ? $template : null,
					$revision,
				);
			}
		}
		elseif ($hasModifiedBefore)
		{
			$modifiedAfter = self::findWrittenModified($fields ?? []);
			if ($modifiedAfter !== false)
			{
				self::getTemplateDigestWriter()->shiftSnapshot((int)$id, $modifiedBefore, $modifiedAfter);
			}
		}

		if (is_array($template) || $active !== null)
		{
			// an activation alone keeps the author of the stored rows
			$graphAuthorId = is_array($template) ? self::findGraphAuthorId($fields) : null;
			WorkflowTemplateTriggerTable::onTemplateUpdate($id, $graphAuthorId);
		}

		$constants = $fields['CONSTANTS'] ?? null;
		if (is_array($constants))
		{
			self::getConstantsFileService()->update($id, $constants);
		}

		DayPlanBotSyncService::onTemplateUpdate($id, $fields ?? []);
	}

	/**
	 * The user who writes the graph by this add or update: the loader puts the actor of the write into UPDATED_BY,
	 * a write by no user (an agent, a conversion) leaves it empty or zero.
	 */
	private static function findGraphAuthorId(array $fields): ?int
	{
		$updatedBy = $fields['UPDATED_BY'] ?? null;

		return is_numeric($updatedBy) && (int)$updatedBy > 0 ? (int)$updatedBy : null;
	}

	public static function onAfterDelete(Event $event): void
	{
		self::cleanupDeletedTemplate((int)$event->getParameter('primary')['ID']);
	}

	/** Replays the ID-scoped ORM cleanup after a partial deletion. */
	public static function cleanupDeletedTemplate(int $id): void
	{
		if ($id <= 0)
		{
			return;
		}

		CaptureService::forgetTemplateVersion($id);
		self::getTemplateDigestWriter()->forget((int)$id);

		WorkflowTemplateUserDataTable::deleteByFilter(['=TEMPLATE_ID' => $id]);
		WorkflowTemplateChangeTable::deleteByFilter(['=TEMPLATE_ID' => $id]);
		WorkflowTemplateDraftTable::deleteByFilter(['=TEMPLATE_ID' => $id]);
		WorkflowTemplateLockTable::deleteByFilter(['=TEMPLATE_ID' => $id]);
		self::deleteNotesWithMessages((int)$id);

		WorkflowTemplateTriggerTable::onTemplateDelete($id);
		self::getConstantsFileService()->delete($id);

		// unconditional as the ACL cleanup below: a reused template ID must not inherit a foreign pilot
		if ((new PilotVersionRepository())->deleteByTemplateId((int)$id))
		{
			$presence = new PilotPresence();
			$presence->synchronize();
			$presence->invalidate();
		}

		// the area of the visibility rule is not answered here: it is defined by the settings of the template,
		// which outlive this cleanup and are removed by the loader, so the loader answers it anew after them

		self::cleanOrphanedAccessPermissions((int)$id);
	}

	/** Native cleanup can return a failed result without throwing, so its remaining rows are verified. */
	public static function hasDeletionRemainders(int $templateId): bool
	{
		if ($templateId <= 0)
		{
			return false;
		}

		foreach ([
			WorkflowTemplateUserDataTable::class,
			WorkflowTemplateChangeTable::class,
			WorkflowTemplateDraftTable::class,
			WorkflowTemplateLockTable::class,
			TemplateNoteTable::class,
			WorkflowTemplateTriggerTable::class,
			WorkflowTemplateTriggerKeyTable::class,
			WorkflowTemplateSectionTable::class,
			WorkflowTemplatePilotTable::class,
			WorkflowTemplateFileTable::class,
		] as $table)
		{
			$row = $table::query()
				->setSelect(['TEMPLATE_ID'])
				->where('TEMPLATE_ID', $templateId)
				->setLimit(1)
				->fetch()
			;
			if (is_array($row))
			{
				return true;
			}
		}

		$permissionIds = self::getTemplateScopedPermissionIds();
		if ($permissionIds === [])
		{
			return false;
		}

		$row = PermissionTable::query()
			->setSelect(['ROLE_ID'])
			->whereIn('PERMISSION_ID', $permissionIds)
			->where('VALUE', (string)$templateId)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/**
	 * A message is addressed through its note, so the notes are listed while they are still there:
	 * deleting them first would leave the messages of the template with nothing to reach them by.
	 */
	private static function deleteNotesWithMessages(int $templateId): void
	{
		$noteIds = array_column(
			TemplateNoteTable::getList([
				'select' => ['ID'],
				'filter' => ['=TEMPLATE_ID' => $templateId],
			])->fetchAll(),
			'ID',
		);

		if (!$noteIds)
		{
			return;
		}

		TemplateNoteMessageTable::deleteByFilter(['@NOTE_ID' => $noteIds]);
		TemplateNoteTable::deleteByFilter(['@ID' => $noteIds]);
	}

	/**
	 * Drops ACL matrix rows that scoped this template ID so a later reuse of the ID cannot leak access to
	 * a foreign template, then invalidates the effective-permission cache globally. Sentinel scope values
	 * ({@see PermissionDictionary::isSentinelValue()}) are never template IDs, so they stay untouched.
	 *
	 * Only multivariables permissions store a template ID in VALUE; toggler permissions (e.g. CREATE) keep a
	 * yes/no flag there, so the cleanup is narrowed to multivariables PERMISSION_IDs to avoid wiping toggler
	 * grants whose VALUE happens to equal the deleted template ID.
	 */
	private static function cleanOrphanedAccessPermissions(int $templateId): void
	{
		if ($templateId <= 0)
		{
			return;
		}

		$permissionIds = self::getTemplateScopedPermissionIds();
		if (!$permissionIds)
		{
			return;
		}

		if (Container::getAccessRepository()->deleteOrphanPermissionsByTemplate($templateId, $permissionIds))
		{
			PermissionCache::getInstance()->clearGlobal();
		}
	}

	/**
	 * @return string[] PERMISSION_IDs of multivariables (template-scoped) permissions from the dictionary.
	 */
	private static function getTemplateScopedPermissionIds(): array
	{
		$permissionIds = [];
		foreach (array_keys(PermissionDictionary::getList()) as $permissionId)
		{
			$descriptor = PermissionDictionary::getPermission((string)$permissionId);
			if (($descriptor['type'] ?? null) === PermissionDictionary::TYPE_MULTIVARIABLES)
			{
				$permissionIds[] = (string)$permissionId;
			}
		}

		return $permissionIds;
	}

	private static function getConstantsFileService(): ConstantsFileService
	{
		return Main\DI\ServiceLocator::getInstance()->get(ConstantsFileService::class);
	}

	/**
	 * Only these fields change what the digest is derived from: CONSTANTS, ACTIVE or a name keep it.
	 */
	private static function writesBodyOrType(array $fields): bool
	{
		return array_key_exists('TEMPLATE', $fields) || array_key_exists('TYPE', $fields);
	}

	private static function writesTypeOtherThanNodes(array $fields): bool
	{
		$type = $fields['TYPE'] ?? null;

		return is_string($type) && $type !== WorkflowTemplateType::Nodes->value;
	}

	/**
	 * The loader sets MODIFIED on every write, a direct write through the ORM usually does not.
	 *
	 * @return Main\Type\DateTime|null|false false when the write sets no MODIFIED the digest can follow
	 */
	private static function findWrittenModified(array $fields): Main\Type\DateTime|null|false
	{
		if (!array_key_exists('MODIFIED', $fields))
		{
			return false;
		}

		$modified = $fields['MODIFIED'];

		return $modified === null || $modified instanceof Main\Type\DateTime ? $modified : false;
	}

	private static function readModified(int $templateId): ?Main\Type\DateTime
	{
		$row = static::query()
			->setSelect(['MODIFIED'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;
		$modified = $row['MODIFIED'] ?? null;

		return $modified instanceof Main\Type\DateTime ? $modified : null;
	}

	/**
	 * The fingerprint of the written body, calculated once for every consumer of the write. Null when it
	 * cannot be calculated: each consumer then calculates it on its own and handles the failure as before.
	 */
	private static function calculateRevision(array $template): ?string
	{
		if (!$template)
		{
			return null;
		}

		try
		{
			return Main\DI\ServiceLocator::getInstance()
				->get(TemplateRevisionService::class)
				->calculateRevision($template)
			;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private static function getTemplateDigestWriter(): TemplateDigestWriter
	{
		return Main\DI\ServiceLocator::getInstance()->get(TemplateDigestWriter::class);
	}
}
