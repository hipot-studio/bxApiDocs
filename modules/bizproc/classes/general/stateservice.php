<?php

use Bitrix\Bizproc\Internal\Model\Pilot\WorkflowPilotStateTable;
use Bitrix\Bizproc\Internal\Model\WorkflowPermissionsTable;
use Bitrix\Bizproc\Internal\Model\WorkflowStateIdentifyTable;
use Bitrix\Bizproc\Internal\Service\Pilot\PilotDiagnosticsReadiness;
use Bitrix\Bizproc\Workflow\Entity\WorkflowDurationStatTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;

class CBPStateService extends CBPRuntimeService
{
	public const COUNTERS_CACHE_TAG_PREFIX = 'b_bp_wfi_cnt_';
	private const NEW_STATE_VALUE = 'Queued';

	protected static array $statesCache = [];

	public function setStateTitle($workflowId, $stateTitle)
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception("workflowId");
		}

		WorkflowStateTable::update($workflowId, ['STATE_TITLE' => $stateTitle]);
	}

	public function setStatePermissions($workflowId, $arStatePermissions = array(), $bRewrite = true)
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		if ($bRewrite === true || ($bRewrite['setMode'] ?? null) === CBPSetPermissionsMode::Clear)
		{
			self::deletePermissions($workflowId);
		}
		$arState = self::GetWorkflowState($workflowId);
		$documentService = $this->runtime->GetService("DocumentService");
		$documentService->SetPermissions($arState["DOCUMENT_ID"], $workflowId, $arStatePermissions, $bRewrite);
		$documentType = $documentService->GetDocumentType($arState["DOCUMENT_ID"]);
		if ($documentType)
			$arStatePermissions = $documentService->toInternalOperations($documentType, $arStatePermissions);

		foreach ($arStatePermissions as $permission => $arObjects)
		{
			foreach ($arObjects as $object)
			{
				self::addPermission($workflowId, $object, $permission);
			}
		}
	}

	private static function deletePermissions(string $workflowId): void
	{
		WorkflowPermissionsTable::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);
	}

	private static function addPermission(string $workflowId, mixed $objectId, mixed $permission): void
	{
		$fields = [
			'WORKFLOW_ID' => $workflowId,
			'OBJECT_ID' => (string)$objectId,
			'PERMISSION' => (string)$permission,
		];

		// the ORM cuts a long value, as MySQL with sql_mode = '' did; PostgreSQL refused it, so keep refusing there
		if (Main\Application::getConnection()->getType() === 'pgsql')
		{
			foreach (['OBJECT_ID', 'PERMISSION'] as $column)
			{
				if (mb_strlen($fields[$column]) > 64)
				{
					throw new Main\DB\SqlQueryException(
						WorkflowPermissionsTable::getTableName() . ".{$column} is longer than 64 characters",
					);
				}
			}
		}

		$result = WorkflowPermissionsTable::add($fields);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
		}
	}

	public function getStateTitle($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception("workflowId");
		}

		$result = WorkflowStateTable::query()
			->setSelect(['STATE_TITLE'])
			->where('ID', $workflowId)
			->fetch();

		return $result['STATE_TITLE'] ?? '';
	}

	public static function getStateDocumentId($workflowId)
	{
		static $cache = [];
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception("workflowId");
		}

		if (isset($cache[$workflowId]))
		{
			return $cache[$workflowId];
		}

		$result = WorkflowStateTable::query()
			->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_ID'])
			->where('ID', $workflowId)
			->fetch();

		if ($result)
		{
			$cache[$workflowId] = [$result['MODULE_ID'], $result['ENTITY'], $result['DOCUMENT_ID']];

			return $cache[$workflowId];
		}

		return false;
	}

	/**
	 * @param Main\Type\DateTime|null $startedAt the moment of the start the instance is created with; the
	 *     mapping of the entity takes the current one when the caller names none
	 */
	public function	addWorkflow(
		$workflowId,
		$workflowTemplateId,
		$documentId,
		$starterUserId = 0,
		?Main\Type\DateTime $startedAt = null,
	)
	{
		$docId = CBPHelper::ParseDocumentId($documentId);

		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception("workflowId");
		}

		if (!CBPRuntime::isValidWorkflowId($workflowId))
		{
			throw new Exception("InvalidWorkflowId");
		}

		$workflowTemplateId = (int)$workflowTemplateId;
		if ($workflowTemplateId <= 0)
		{
			throw new Exception("workflowTemplateId");
		}

		$starterUserId = (int)$starterUserId;

		if (WorkflowStateTable::exists($workflowId))
		{
			throw new Exception("WorkflowAlreadyExists");
		}

		$fields = [
			'ID' => $workflowId,
			'MODULE_ID' => $docId[0] ?: null,
			'ENTITY' => $docId[1],
			'DOCUMENT_ID' => $docId[2],
			'DOCUMENT_ID_INT' => (int)$docId[2],
			'WORKFLOW_TEMPLATE_ID' => $workflowTemplateId,
			'STARTED_BY' => $starterUserId ?: null,
			'STATE' => self::NEW_STATE_VALUE,
			'STATE_TITLE' => Loc::getMessage('BP_STATE_SERVICE_QUEUED_STATE_TITLE'),
		];

		if ($startedAt !== null)
		{
			$fields['STARTED'] = $startedAt;
		}

		$addResult = WorkflowStateTable::add($fields);

		if ($starterUserId > 0 && $addResult->isSuccess())
		{
			self::cleanRunningCountersCache($starterUserId);
		}
		self::clearStatesCache();
	}

	public static function deleteWorkflow($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception("workflowId");
		}

		$info = self::getWorkflowStateInfo($workflowId);

		if (!empty($info['STARTED_BY']))
		{
			self::cleanRunningCountersCache($info['STARTED_BY']);
		}

		self::deletePermissions($workflowId);

		WorkflowStateTable::delete($workflowId);
		self::clearStatesCache();
	}

	public function deleteAllDocumentWorkflows($documentId)
	{
		self::DeleteByDocument($documentId);
	}

	public function onStatusChange(string $workflowId, int $status): void
	{
		self::clearStatesCache();
		if ($status == CBPWorkflowStatus::Completed || $status == CBPWorkflowStatus::Terminated)
		{
			$info = $this->getWorkflowStateInfo($workflowId);
			$userId = isset($info['STARTED_BY']) ? (int)$info['STARTED_BY'] : 0;
			if ($userId > 0)
			{
				self::cleanRunningCountersCache($userId);
			}

			foreach (GetModuleEvents('bizproc', 'OnWorkflowComplete', true) as $event)
			{
				ExecuteModuleEventEx($event, array($workflowId, $status));
			}

			// Clean workflow subscriptions
			\Bitrix\Bizproc\SchedulerEventTable::deleteByWorkflow($workflowId);

			if ($info)
			{
				$this->fillWorkflowDurationStat($info, $status);
			}
		}
	}

	private static function extractState(&$arStates, $arResult): void
	{
		if (!array_key_exists($arResult["ID"], $arStates))
		{
			$arStates[$arResult["ID"]] = array(
				"ID" => $arResult["ID"],
				"TEMPLATE_ID" => $arResult["WORKFLOW_TEMPLATE_ID"],
				"TEMPLATE_NAME" => $arResult["NAME"],
				"TEMPLATE_DESCRIPTION" => $arResult["DESCRIPTION"],
				"STATE_MODIFIED" => $arResult["MODIFIED"],
				"STATE_NAME" => $arResult["STATE"],
				"STATE_TITLE" => $arResult["STATE_TITLE"],
				"STATE_PARAMETERS" => ($arResult["STATE_PARAMETERS"] <> '' ? unserialize($arResult["STATE_PARAMETERS"], ['allowed_classes' => false]) : array()),
				"WORKFLOW_STATUS" => $arResult["STATUS"],
				"STATE_PERMISSIONS" => array(),
				"DOCUMENT_ID" => array($arResult["MODULE_ID"], $arResult["ENTITY"], $arResult["DOCUMENT_ID"]),
				"STARTED" => $arResult["STARTED"],
				"STARTED_BY" => $arResult["STARTED_BY"],
				"STARTED_FORMATTED" => $arResult["STARTED_FORMATTED"],
			);
		}

		if ($arResult["PERMISSION"] <> '' && $arResult["OBJECT_ID"] <> '')
		{
			$arResult["PERMISSION"] = mb_strtolower($arResult["PERMISSION"]);

			if (!array_key_exists($arResult["PERMISSION"], $arStates[$arResult["ID"]]["STATE_PERMISSIONS"]))
				$arStates[$arResult["ID"]]["STATE_PERMISSIONS"][$arResult["PERMISSION"]] = array();

			$arStates[$arResult["ID"]]["STATE_PERMISSIONS"][$arResult["PERMISSION"]][] = $arResult["OBJECT_ID"];
		}
	}

	public static function countDocumentWorkflows($documentId)
	{
		$documentId = \CBPHelper::ParseDocumentId($documentId);

		return WorkflowInstanceTable::getCount([
			'=MODULE_ID' => $documentId[0],
			'=ENTITY' => $documentId[1],
			'=DOCUMENT_ID' => $documentId[2],
			'!=STARTED_EVENT_TYPE' => CBPDocumentEventType::Automation,
		]);
	}

	public static function getDocumentStates(array $documentId, array|string $workflowId = ''): array
	{
		[$moduleId, $entity, $ids] = $documentId;

		$cacheKey = self::getStatesCacheKey($documentId, $workflowId);

		if (!isset(static::$statesCache[$cacheKey]))
		{
			$documentIds = array_map(static fn($id) => (string)$id, (array)$ids);
			if (empty($documentIds))
			{
				static::$statesCache[$cacheKey] = [];

				return [];
			}

			$query = self::queryStates(true)
				->whereIn('DOCUMENT_ID', $documentIds)
				->where('ENTITY', (string)$entity)
			;

			if ($moduleId)
			{
				$query->where('MODULE_ID', (string)$moduleId);
			}
			else
			{
				$query->whereNull('MODULE_ID');
			}

			if (is_array($workflowId) && count($workflowId) > 0)
			{
				$query->whereIn('ID', array_map(static fn($id) => (string)$id, $workflowId));
			}
			elseif (is_string($workflowId) && $workflowId)
			{
				$query->where('ID', trim($workflowId));
			}

			$states = [];
			$result = $query->exec();
			while ($row = $result->fetch())
			{
				self::extractState($states, self::normalizeStateRow($row));
			}

			static::$statesCache[$cacheKey] = $states;
		}

		return static::$statesCache[$cacheKey];
	}

	public static function getIdsByDocument(array $documentId, int $limit = null)
	{
		return WorkflowStateTable::getIdsByDocument($documentId, $limit);
	}

	public static function getWorkflowState($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$arStates = array();
		$result = self::queryStates(true)->where('ID', $workflowId)->exec();
		while ($row = $result->fetch())
		{
			self::extractState($arStates, self::normalizeStateRow($row));
		}

		$keys = array_keys($arStates);
		if (count($keys) > 0)
			$arStates = $arStates[$keys[0]];

		return $arStates;
	}

	public static function getWorkflowStateInfo($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId === '')
		{
			throw new Exception('workflowId');
		}

		$row = self::queryStates(false)
			->addSelect('TEMPLATE.NAME', 'WORKFLOW_TEMPLATE_NAME')
			->where('ID', $workflowId)
			->fetch()
		;

		$state = false;
		if ($row)
		{
			$result = self::normalizeStateRow($row);
			$state = [
				'ID' => $result["ID"],
				'WORKFLOW_TEMPLATE_ID' => $result['WORKFLOW_TEMPLATE_ID'],
				'WORKFLOW_TEMPLATE_NAME' => $result['WORKFLOW_TEMPLATE_NAME'],
				'STATE_TITLE' => $result['STATE_TITLE'],
				'WORKFLOW_STATUS' => $result['STATUS'],
				'DOCUMENT_ID' => [$result['MODULE_ID'], $result['ENTITY'], $result['DOCUMENT_ID']],
				'STARTED_BY' => $result['STARTED_BY'],
				'STARTED' => $result['STARTED'],
			];
		}

		return $state;
	}

	/**
	 * One query of the states with the template and the instance; with permissions it gives a row per permission
	 * of the state, as the LEFT JOIN of the former SQL did.
	 */
	private static function queryStates(bool $withPermissions): Query
	{
		if (!$withPermissions)
		{
			return WorkflowStateTable::query()
				->setSelect([
					'ID',
					'STATE_TITLE',
					'MODULE_ID',
					'ENTITY',
					'DOCUMENT_ID',
					'STATUS' => 'INSTANCE.STATUS',
					'STARTED_BY',
					'WORKFLOW_TEMPLATE_ID',
					'STARTED',
				])
			;
		}

		return WorkflowStateTable::query()
			->registerRuntimeField(
				new Reference(
					'PERMISSIONS',
					WorkflowPermissionsTable::class,
					Join::on('this.ID', 'ref.WORKFLOW_ID'),
					['join_type' => Join::TYPE_LEFT],
				),
			)
			->setSelect([
				'ID',
				'WORKFLOW_TEMPLATE_ID',
				'STATE',
				'STATE_TITLE',
				'STATE_PARAMETERS',
				'MODIFIED',
				'MODULE_ID',
				'ENTITY',
				'DOCUMENT_ID',
				'NAME' => 'TEMPLATE.NAME',
				'DESCRIPTION' => 'TEMPLATE.DESCRIPTION',
				'OBJECT_ID' => 'PERMISSIONS.OBJECT_ID',
				'PERMISSION' => 'PERMISSIONS.PERMISSION',
				'STATUS' => 'INSTANCE.STATUS',
				'STARTED',
				'STARTED_BY',
			])
		;
	}

	/**
	 * Brings an ORM row to the shape the rows of the legacy reader had: strings and nulls, MODIFIED and
	 * STARTED_FORMATTED in the FULL format shifted by the current offset of the user, STARTED as the raw date of the
	 * database.
	 */
	private static function normalizeStateRow(array $row): array
	{
		$normalized = [];
		foreach ($row as $key => $value)
		{
			if ($value instanceof Main\Type\DateTime)
			{
				$normalized[$key] = $key === 'MODIFIED' ? self::formatFullDate($value) : $value->format('Y-m-d H:i:s');
			}
			elseif ($value === null)
			{
				$normalized[$key] = null;
			}
			else
			{
				$normalized[$key] = is_scalar($value) ? (string)$value : $value;
			}
		}

		if (array_key_exists('STARTED', $row))
		{
			$normalized['STARTED_FORMATTED']
				= $row['STARTED'] instanceof Main\Type\DateTime ? self::formatFullDate($row['STARTED']) : null;
		}

		return $normalized;
	}

	/**
	 * The parity of CDatabase::DateToCharFunction(..., 'FULL'): the format of the culture of the context (of the
	 * language without one) and the shift by the offset CTimeZone gives now, the same for every date.
	 */
	private static function formatFullDate(Main\Type\DateTime $date): string
	{
		$culture = Main\Context::getCurrent()?->getCulture();
		$format = $culture !== null ? $culture->getFormatDatetime() : CLang::GetDateFormat('FULL');
		$offset = CTimeZone::Enabled() ? (int)CTimeZone::GetOffset() : 0;

		return (new DateTimeImmutable($date->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))
			->modify(sprintf('%+d seconds', $offset))
			->format(Main\Type\Date::convertFormatToPhp($format))
		;
	}

	public static function exists(string $workflowId)
	{
		return WorkflowStateTable::exists($workflowId);
	}

	public static function getWorkflowIntegerId($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$row = WorkflowStateIdentifyTable::getList([
			'select' => ['ID'],
			'filter' => ['=WORKFLOW_ID' => $workflowId],
		])->fetch();

		if ($row)
		{
			return (int)$row['ID'];
		}

		// a concurrent insert of the same id is not an error: the existing row gives its ID
		$result = WorkflowStateIdentifyTable::addInsertIgnore(['WORKFLOW_ID' => $workflowId]);

		return (int)$result->getId();
	}

	public static function getWorkflowByIntegerId($integerId)
	{
		$integerId = intval($integerId);
		if ($integerId <= 0)
			throw new Exception("integerId");

		$result = WorkflowStateIdentifyTable::getList([
			'select' => ['WORKFLOW_ID'],
			'filter' => ['=ID' => $integerId],
		])->fetch();

		if ($result)
		{
			return $result['WORKFLOW_ID'];
		}
		return false;
	}

	public static function deleteByDocument(array $documentId): void
	{
		[$moduleId, $entity, $docId] = CBPHelper::ParseDocumentId($documentId);
		$users = [];
		$workflowIds = [];

		$query = WorkflowStateTable::query()
			->setSelect(['ID', 'STARTED_BY'])
			->where('DOCUMENT_ID', (string)$docId)
			->where('ENTITY', (string)$entity)
		;
		if ($moduleId <> '')
		{
			$query->where('MODULE_ID', (string)$moduleId);
		}
		else
		{
			$query->whereNull('MODULE_ID');
		}

		$workflows = $query->exec();
		while ($row = $workflows->fetch())
		{
			self::deletePermissions((string)$row['ID']);

			WorkflowStateTable::delete($row['ID']);
			$workflowIds[] = $row["ID"];

			if (!empty($row['STARTED_BY']))
			{
				$users[] = $row['STARTED_BY'];
			}
			self::clearStatesCache();
		}

		// the same readiness the removal of a single instance asks about: a portal whose schema of the
		// diagnostics never arrived deletes its documents without reaching for a table that is not there
		if (PilotDiagnosticsReadiness::isReady())
		{
			WorkflowPilotStateTable::deleteByWorkflowIds($workflowIds);
		}
		self::cleanRunningCountersCache($users);
	}

	public static function mergeStates($firstDocumentId, $secondDocumentId)
	{
		[$firstModuleId, $firstEntity, $firstDocId] = CBPHelper::ParseDocumentId($firstDocumentId);
		[$secondModuleId, $secondEntity, $secondDocId] = CBPHelper::ParseDocumentId($secondDocumentId);

		// MODULE_ID is compared strictly: an empty module matches '' only, not NULL
		$filter = Query::filter()
			->where('DOCUMENT_ID', (string)$secondDocId)
			->where('ENTITY', (string)$secondEntity)
			->where('MODULE_ID', '=', (string)$secondModuleId)
		;

		WorkflowStateTable::updateByFilter($filter, [
			'DOCUMENT_ID' => (string)$firstDocId,
			'DOCUMENT_ID_INT' => (int)$firstDocId,
			'ENTITY' => (string)$firstEntity,
			'MODULE_ID' => (string)$firstModuleId,
		]);
		self::clearStatesCache();
	}

	public static function migrateDocumentType($oldType, $newType, $workflowTemplateIds)
	{
		$templateIds = array_map('intval', (array)$workflowTemplateIds);
		if (empty($templateIds))
		{
			return;
		}

		[$oldModuleId, $oldEntity] = CBPHelper::ParseDocumentId($oldType);
		[$newModuleId, $newEntity] = CBPHelper::ParseDocumentId($newType);

		// MODULE_ID is compared strictly: an empty module matches '' only, not NULL
		$filter = Query::filter()
			->where('ENTITY', (string)$oldEntity)
			->where('MODULE_ID', '=', (string)$oldModuleId)
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
		;

		WorkflowStateTable::updateByFilter($filter, [
			'ENTITY' => (string)$newEntity,
			'MODULE_ID' => (string)$newModuleId,
		]);
	}

	public function setState($workflowId, $arState, $arStatePermissions = array())
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$state = trim($arState["STATE"]);
		$stateTitle = trim($arState["TITLE"]);
		$stateParameters = "";
		if (count($arState['PARAMETERS'] ?? []) > 0)
		{
			$stateParameters = serialize($arState['PARAMETERS']);
		}

		// MODIFIED is set by WorkflowStateTable::onBeforeUpdate
		WorkflowStateTable::update(
			$workflowId,
			[
				'STATE' => $state <> '' ? $state : null,
				'STATE_TITLE' => $stateTitle <> '' ? $stateTitle : null,
				'STATE_PARAMETERS' => $stateParameters <> '' ? $stateParameters : null,
			],
		);

		if ($arStatePermissions !== false)
		{
			$arState = self::GetWorkflowState($workflowId);
			$runtime = $this->runtime;
			if (!isset($runtime) || !is_object($runtime))
				$runtime = CBPRuntime::GetRuntime();
			$documentService = $runtime->GetService("DocumentService");

			$permissionRewrite = true;
			if (isset($arStatePermissions['__mode']) || isset($arStatePermissions['__scope']))
			{
				$permissionRewrite = [
					'setMode' => $arStatePermissions['__mode'] ?? CBPSetPermissionsMode::Clear,
					'setScope' => $arStatePermissions['__scope'] ?? CBPSetPermissionsMode::ScopeWorkflow,
				];
				unset($arStatePermissions['__mode'], $arStatePermissions['__scope']);
			}

			$documentService->SetPermissions($arState["DOCUMENT_ID"], $workflowId, $arStatePermissions, $permissionRewrite);
			$documentType = $documentService->GetDocumentType($arState["DOCUMENT_ID"]);
			if ($documentType)
			{
				$arStatePermissions = $documentService->toInternalOperations($documentType, $arStatePermissions);
			}

			self::deletePermissions($workflowId);

			foreach ($arStatePermissions as $permission => $arObjects)
			{
				foreach ($arObjects as $object)
				{
					self::addPermission($workflowId, $object, $permission);
				}
			}
		}
		self::clearStatesCache();
	}

	public function setStateParameters($workflowId, $arStateParameters = array())
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$stateParameters = "";
		if (count($arStateParameters) > 0)
			$stateParameters = serialize($arStateParameters);

		// MODIFIED is set by WorkflowStateTable::onBeforeUpdate
		WorkflowStateTable::update(
			$workflowId,
			['STATE_PARAMETERS' => $stateParameters <> '' ? $stateParameters : null],
		);
	}

	public function addStateParameter($workflowId, $arStateParameter)
	{
		$workflowId = trim($workflowId);
		if (empty($workflowId))
		{
			throw new Exception('workflowId');
		}

		$state = WorkflowStateTable::getByPrimary($workflowId, ['select' => ['STATE_PARAMETERS']])->fetch();
		if ($state)
		{
			$stateParameters = [];
			if (!empty($state['STATE_PARAMETERS']))
			{
				$stateParameters = unserialize($state['STATE_PARAMETERS'], ['allowed_classes' => false]);
			}

			$stateParameters[] = $arStateParameter;

			WorkflowStateTable::update($workflowId, ['STATE_PARAMETERS' => serialize($stateParameters)]);
		}
	}

	public function deleteStateParameter($workflowId, $name)
	{
		$workflowId = trim($workflowId);
		if (empty($workflowId))
		{
			throw new Exception('workflowId');
		}

		$state = WorkflowStateTable::getByPrimary($workflowId, ['select' => ['STATE_PARAMETERS']])->fetch();
		if ($state)
		{
			$stateParameters = [];
			if (!empty($state['STATE_PARAMETERS']))
			{
				$stateParameters = unserialize($state['STATE_PARAMETERS'], ['allowed_classes' => false]);
			}

			$newStateParameters = [];
			foreach ($stateParameters as $parameter)
			{
				if ($parameter['NAME'] !== $name)
				{
					$newStateParameters[] = $parameter;
				}
			}

			WorkflowStateTable::update(
				$workflowId,
				['STATE_PARAMETERS' => $newStateParameters ? serialize($newStateParameters) : null]
			);
		}
	}

	public static function getRunningCounters($userId)
	{
		$counters = array('*' => 0);
		$cache = \Bitrix\Main\Application::getInstance()->getManagedCache();
		$cacheTag = self::COUNTERS_CACHE_TAG_PREFIX.$userId;
		if ($cache->read(3600*24*7, $cacheTag))
		{
			$counters = (array) $cache->get($cacheTag);
		}
		else
		{
			$iterator = WorkflowInstanceTable::query()
				->setSelect(['MODULE_ID', 'ENTITY', 'CNT'])
				->registerRuntimeField(new ExpressionField('CNT', 'COUNT(*)'))
				->where('STARTED_BY', (int)$userId)
				->setGroup(['MODULE_ID', 'ENTITY'])
				->exec()
			;
			while ($row = $iterator->fetch())
			{
				$moduleId = (string)$row['MODULE_ID'];
				$entity = (string)$row['ENTITY'];
				$cnt = (int)$row['CNT'];
				$counters[$moduleId][$entity] = $cnt;
				if (!isset($counters[$moduleId]['*']))
					$counters[$moduleId]['*'] = 0;
				$counters[$moduleId]['*'] += $cnt;
				$counters['*'] += $cnt;
			}
			$cache->set($cacheTag, $counters);
		}
		return $counters;
	}

	protected static function cleanRunningCountersCache($users)
	{
		$users = (array) $users;
		$users = array_unique($users);
		$cache = \Bitrix\Main\Application::getInstance()->getManagedCache();
		foreach ($users as $userId)
		{
			$cache->clean(self::COUNTERS_CACHE_TAG_PREFIX.$userId);
		}
	}

	private static function getStatesCacheKey(array $documentId, array|string $workflowId = ''): string
	{
		[$moduleId, $entity, $ids] = $documentId;
		$cacheKey = "$moduleId@$entity@";

		foreach ((array)$ids as $id)
		{
			$cacheKey .= "$id@";
		}

		if (is_array($workflowId))
		{
			$cacheKey .= implode('@', $workflowId);
		}
		else
		{
			$cacheKey .= $workflowId;
		}

		return $cacheKey;
	}

	private static function clearStatesCache(): void
	{
		static::$statesCache = [];
	}

	private function fillWorkflowDurationStat(array $workflowStateInfo, int $status)
	{
		$dateFormat = 'Y-m-d H:i:s';

		if ($status === CBPWorkflowStatus::Completed && Main\Type\DateTime::isCorrect($workflowStateInfo['STARTED'], $dateFormat))
		{
			$templateId = (int)$workflowStateInfo['WORKFLOW_TEMPLATE_ID'];
			$startedDate = new Main\Type\DateTime($workflowStateInfo['STARTED'], $dateFormat);

			WorkflowDurationStatTable::add([
				'WORKFLOW_ID' => (string)$workflowStateInfo['ID'],
				'TEMPLATE_ID' => $templateId,
				'DURATION' => (new Main\Type\DateTime())->getTimestamp() - $startedDate->getTimestamp(),
			]);
		}
	}
}
