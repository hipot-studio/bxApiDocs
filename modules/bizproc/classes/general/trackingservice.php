<?php

use Bitrix\Bizproc;
use Bitrix\Bizproc\Internal\Entity\Debugger\TraceType;
use Bitrix\Bizproc\Service\Entity\TrackingTable;
use Bitrix\Main;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Text\Emoji;

class CBPTrackingService extends CBPRuntimeService
{
	protected const CLEAR_LOG_SELECT_LIMIT = 50000;
	protected const CLEAR_LOG_DELETE_LIMIT = 1000;

	/**
	 * Track types both cleanups work on: every journalled type except the report and the debug ones, which
	 * are owned and removed by their own subsystems. One list for the retention agent and for the per-workflow
	 * size limit alike - kept apart, a newly journalled type gets added to one and forgotten in the other, and
	 * then never expires on a box.
	 */
	protected const CLEAR_LOG_TYPES = [
		CBPTrackingType::Unknown,
		CBPTrackingType::ExecuteActivity,
		CBPTrackingType::CloseActivity,
		CBPTrackingType::CancelActivity,
		CBPTrackingType::FaultActivity,
		CBPTrackingType::Custom,
		CBPTrackingType::AttachedEntity,
		CBPTrackingType::Trigger,
		CBPTrackingType::Error,
		CBPTrackingType::SkipActivity,
	];
	protected $skipTypes = [];
	protected $forcedModeWorkflows = [];
	protected static $userGroupsCache = [];

	private $cutQueue = [];
	private ?Bizproc\Internal\Service\RunDiagnostics\DiagnosticTrackingPolicy $diagnosticTrackingPolicy = null;

	public const DEBUG_TRACK_TYPES = [
		\CBPTrackingType::Debug,
		\CBPTrackingType::DebugAutomation,
		\CBPTrackingType::DebugDesigner,
		\CBPTrackingType::DebugLink
	];

	public function start(CBPRuntime $runtime = null)
	{
		parent::Start($runtime);

		$skipTypes = \Bitrix\Main\Config\Option::get("bizproc", "log_skip_types", CBPTrackingType::ExecuteActivity.','.CBPTrackingType::CloseActivity);
		if ($skipTypes !== '')
		{
			$this->skipTypes = explode(',', $skipTypes);
		}
	}

	public function deleteAllWorkflowTracking($workflowId)
	{
		self::DeleteByWorkflow($workflowId);
	}

	public static function dumpWorkflow($workflowId)
	{
		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$query = TrackingTable::query()
			->setSelect([
				'ID',
				'TYPE',
				'MODIFIED',
				'ACTION_NAME',
				'ACTION_TITLE',
				'EXECUTION_STATUS',
				'EXECUTION_RESULT',
				'ACTION_NOTE',
				'MODIFIED_BY',
			])
			->where('WORKFLOW_ID', $workflowId)
			->setOrder(['ID' => 'ASC'])
		;
		$dbResult = self::createResult($query, ['MODIFIED']);

		$r = array();
		$level = 0;
		while ($arResult = $dbResult->GetNext())
		{
			if ($arResult["TYPE"] == CBPTrackingType::CloseActivity)
			{
				$level--;
				$arResult["PREFIX"] = str_repeat("&nbsp;&nbsp;&nbsp;", $level > 0 ? $level : 0);
				$arResult["LEVEL"] = $level;
			}
			elseif ($arResult["TYPE"] == CBPTrackingType::ExecuteActivity)
			{
				$arResult["PREFIX"] = str_repeat("&nbsp;&nbsp;&nbsp;", $level > 0 ? $level : 0);
				$arResult["LEVEL"] = $level;
				$level++;
			}
			else
			{
				$arResult["PREFIX"] = str_repeat("&nbsp;&nbsp;&nbsp;", $level > 0 ? $level : 0);
				$arResult["LEVEL"] = $level;
			}

			$r[] = $arResult;
		}

		return $r;
	}

	public function loadReport($workflowId, int $limit = 0)
	{
		$result = [];
		$navStartParams = $limit > 0 ? ['nTopCount' => $limit] : false;
		$order = ['ID' => $limit > 0 ? 'DESC' : 'ASC'];

		$dbResult = static::getList(
			$order,
			["WORKFLOW_ID" => $workflowId, "TYPE" => CBPTrackingType::Report],
			false,
			$navStartParams,
			["ID", "MODIFIED", "ACTION_NOTE"]
		);
		while ($arResult = $dbResult->GetNext())
		{
			$result[] = $arResult;
		}

		if ($limit > 0)
		{
			return array_reverse($result);
		}

		return $result;
	}

	public static function deleteByWorkflow($workflowId)
	{
		$workflowId = trim($workflowId);
		if (!$workflowId)
		{
			throw new Exception("workflowId");
		}

		$ids = self::fetchIds(
			TrackingTable::query()
				->setSelect(['ID'])
				->where('WORKFLOW_ID', $workflowId)
		);

		self::deleteByIds($ids);
	}

	public function setCompletedByWorkflow($workflowId, $flag = true)
	{
		$workflowId = trim($workflowId);

		if (!$workflowId)
		{
			throw new Exception("workflowId");
		}

		TrackingTable::updateByFilter(
			['=WORKFLOW_ID' => mb_substr($workflowId, 0, 32)],
			['COMPLETED' => $flag ? 'Y' : 'N']
		);
	}

	public static function clearOldAgent()
	{
		if (Main\ModuleManager::isModuleInstalled('bitrix24'))
		{
			static::clearB24();
		}
		else
		{
			static::ClearOld(COption::GetOptionString("bizproc", "log_cleanup_days", "90"));
		}

		return "CBPTrackingService::ClearOldAgent();";
	}

	/**
	 * @internal
	 * @deprecated for now
	 */
	public static function clearB24Agent()
	{
		return '';
	}

	/**
	 * @internal
	 * @return void
	 */
	public static function clearB24(): bool
	{
		$ids = self::selectExpiredIds(90, null, null);
		self::deleteByIds($ids);

		global $pPERIOD;
		if (count($ids) === static::CLEAR_LOG_SELECT_LIMIT)
		{
			$pPERIOD = 900; // 15 min
		}
		else
		{
			$pPERIOD = strtotime('tomorrow 01:00') - time();
		}

		return true;
	}

	public static function parseStringParameter($string, $documentType = null, $htmlSpecialChars = true)
	{
		if (!$documentType)
		{
			$documentType = ['', '', ''];
		}

		return preg_replace_callback(
			CBPActivity::ValueInlinePattern,
			static function ($matches) use ($documentType, $htmlSpecialChars)
			{
				return CBPAllTrackingService::parseStringParameterMatches(
					$matches,
					[$documentType[0], $documentType[1], $documentType[2]],
					$htmlSpecialChars
				);
			},
			$string
		);
	}

	public static function parseStringParameterMatches($matches, $documentType = null, $htmlSpecialChars = true)
	{
		$result = "";
		$documentType = is_array($documentType) ? array_filter($documentType) : null;

		if ($matches[1] === "user")
		{
			$user = $matches[2];

			$l = mb_strlen("user_");
			if (mb_strpos($user, "user_") === 0)
			{
				$result = CBPHelper::ConvertUserToPrintableForm((int)(mb_substr($user, $l)), '', $htmlSpecialChars);
			}
			elseif (mb_strpos($user, 'group_') === 0)
			{
				$result =
					$htmlSpecialChars
						? htmlspecialcharsbx(CBPHelper::getExtendedGroupName($user))
						: CBPHelper::getExtendedGroupName($user)
				;
			}
			elseif ($documentType)
			{
				$v = implode(",", $documentType);
				if (!array_key_exists($v,self::$userGroupsCache ))
				{
					self::$userGroupsCache[$v] = CBPDocument::GetAllowableUserGroups($documentType);
				}

				$result = self::$userGroupsCache[$v][$user];
			}
			else
			{
				$result = $user;
			}
		}
		elseif ($matches[1] === "group")
		{
			if (mb_strpos($matches[2], 'group_') === 0)
			{
				$result =
					$htmlSpecialChars
						? htmlspecialcharsbx(CBPHelper::getExtendedGroupName($matches[2]))
						: CBPHelper::getExtendedGroupName($matches[2])
				;
			}
			elseif ($documentType)
			{
				$v = implode(",", $documentType);
				if (!array_key_exists($v, self::$userGroupsCache))
				{
					self::$userGroupsCache[$v] = CBPDocument::GetAllowableUserGroups($documentType);
				}

				$result = self::$userGroupsCache[$v][$matches[2]];
			}
			else
			{
				$result = $matches[2];
			}
		}
		else
		{
			$result = $matches[0];
		}

		return $result;
	}

	/**
	 * Takes the raw note (`~ACTION_NOTE` of GetNext() or `ACTION_NOTE` of fetch()) and returns ready HTML:
	 * entities stored by older versions are decoded once, so the result must not be escaped again.
	 */
	public static function formatActionNoteHtml($note, $documentType = null): string
	{
		if (!is_string($note) || $note === '')
		{
			return '';
		}

		$note = self::decodeActionNoteEntities($note);
		$note = self::parseStringParameter($note, $documentType, false);
		$note = htmlspecialcharsbx($note, ENT_COMPAT | ENT_SUBSTITUTE);

		return nl2br(str_replace("\r\n", "\n", $note), false);
	}

	private static function decodeActionNoteEntities(string $note): string
	{
		return str_replace(
			['&#039;', '&#39;', '&#34;'],
			["'", "'", '"'],
			str_ireplace(
				['&#x27;', '&#x22;'],
				["'", '"'],
				htmlspecialcharsback($note)
			)
		);
	}

	public function setForcedMode($workflowId)
	{
		$this->forcedModeWorkflows[] = $workflowId;
		return $this;
	}

	public function isForcedMode($workflowId)
	{
		return in_array($workflowId, $this->forcedModeWorkflows);
	}

	public function canWrite($type, $workflowId)
	{
		if (in_array((int)$type, self::DEBUG_TRACK_TYPES, true))
		{
			return false;
		}

		return (
			!$this->isSkippedType($type)
			|| $this->getDiagnosticTrackingPolicy()->allows((int)$type, (string)$workflowId, $this->runtime)
			|| $this->isForcedMode($workflowId)
		);
	}

	/**
	 * The node progress of a run in its own debug session is kept for the diagnostics of the run past the skip
	 * types, the skip record included even while the execution record it stands in for is skipped.
	 */
	protected function getDiagnosticTrackingPolicy(): Bizproc\Internal\Service\RunDiagnostics\DiagnosticTrackingPolicy
	{
		$this->diagnosticTrackingPolicy ??= new Bizproc\Internal\Service\RunDiagnostics\DiagnosticTrackingPolicy();

		return $this->diagnosticTrackingPolicy;
	}

	/**
	 * Whether the log settings of the portal keep records of this type out of the journal. A skip record
	 * follows the rule of the execution it stands in for, otherwise it would be the one record type no log
	 * setting bounds - written on every run of every process.
	 */
	private function isSkippedType($type): bool
	{
		if (in_array($type, $this->skipTypes))
		{
			return true;
		}

		return (int)$type === CBPTrackingType::SkipActivity
			&& in_array(CBPTrackingType::ExecuteActivity, $this->skipTypes)
		;
	}

	public function write(
		$workflowId,
		$type,
		$actionName,
		$executionStatus,
		$executionResult,
		$actionTitle = "",
		$actionNote = "",
		$modifiedBy = 0,
	): ?int
	{
		return $this->writeInternal(
			$workflowId,
			$type,
			$actionName,
			$executionStatus,
			$executionResult,
			$actionTitle,
			$actionNote,
			$modifiedBy,
			false,
		);
	}

	public function writeForced(
		$workflowId,
		$type,
		$actionName,
		$executionStatus,
		$executionResult,
		$actionTitle = "",
		$actionNote = "",
		$modifiedBy = 0,
	): ?int
	{
		return $this->writeInternal(
			$workflowId,
			$type,
			$actionName,
			$executionStatus,
			$executionResult,
			$actionTitle,
			$actionNote,
			$modifiedBy,
			true,
		);
	}

	private function writeInternal(
		$workflowId,
		$type,
		$actionName,
		$executionStatus,
		$executionResult,
		$actionTitle,
		$actionNote,
		$modifiedBy,
		bool $isForcedWrite,
	): ?int
	{
		// Before the masking of a protected test run: the trace keeps the identity of the node, and saving the run
		// turns it into the opaque alias its start and outcome get.
		$this->traceError($workflowId, $type, $actionName);

		$safeTracking = $this->runtime?->getDebugSessionService()?->sanitizeTestRunTrackingForWorkflow(
			(string)$workflowId,
			(int)$type,
			(string)$actionName,
			is_string($actionTitle) ? $actionTitle : '',
			is_string($actionNote) ? $actionNote : '',
		);
		if ($safeTracking !== null)
		{
			$actionName = $safeTracking['name'];
			$actionTitle = $safeTracking['title'];
			$actionNote = $safeTracking['note'];
		}

		if (!$isForcedWrite && !$this->canWrite($type, $workflowId))
		{
			return null;
		}

		$workflowId = trim($workflowId);
		if ($workflowId == '')
			throw new Exception("workflowId");

		$actionName = trim($actionName);
		if ($actionName == '')
			throw new Exception("actionName");

		$type = intval($type);
		$executionStatus = intval($executionStatus);
		$executionResult = intval($executionResult);
		$actionNote = trim($actionNote);

		$modifiedBy = intval($modifiedBy);

		$actionTitle = is_string($actionTitle) ? $actionTitle : '';

		$result = TrackingTable::add([
			'WORKFLOW_ID' => mb_substr($workflowId, 0, 32),
			'TYPE' => $type,
			'ACTION_NAME' => mb_substr($actionName, 0, 128),
			'ACTION_TITLE' => mb_substr($actionTitle, 0, 255),
			'EXECUTION_STATUS' => $executionStatus,
			'EXECUTION_RESULT' => $executionResult,
			'ACTION_NOTE' => $actionNote !== '' ? $actionNote : null,
			'MODIFIED_BY' => $modifiedBy > 0 ? $modifiedBy : null,
		]);
		if (!$result->isSuccess())
		{
			throw new Main\SystemException(implode('; ', $result->getErrorMessages()));
		}
		$id = (int)$result->getId();

		if (self::getLogSizeLimit() && !$isForcedWrite && !$this->isForcedMode($workflowId))
		{
			$this->cutLogSizeDeferred($workflowId);
		}

		return $id;
	}

	/**
	 * An activity that reports a failure through the journal alone closes normally, so the engine has no
	 * exception to trace: without this the debug journal of the run stays silent and its node looks passed.
	 * The note and the title are free text of the activity: the trace names the node and nothing more.
	 */
	private function traceError($workflowId, $type, $actionName): void
	{
		if ((int)$type !== CBPTrackingType::Error)
		{
			return;
		}

		$debugSessionService = $this->runtime?->getDebugSessionService();
		if ($debugSessionService?->findDebugSession()?->getWorkflowId() !== trim((string)$workflowId))
		{
			return;
		}

		$context = ['name' => trim((string)$actionName)];
		$debugSessionService->addTrace(
			TraceType::Error,
			'CBPTrackingService::write',
			Bizproc\Internal\Service\Debugger\TraceMessageCatalog::forTrace(
				TraceType::Error,
				'CBPTrackingService::write',
				$context,
			),
			$context,
		);
	}

	public static function getList(
		$arOrder = ["ID" => "DESC"],
		$arFilter = [],
		$arGroupBy = false,
		$arNavStartParams = false,
		$arSelectFields = []
	)
	{
		if (is_array($arSelectFields) && count($arSelectFields) <= 0)
		{
			$arSelectFields = [
				"ID",
				"WORKFLOW_ID",
				"TYPE",
				"MODIFIED",
				"ACTION_NAME",
				"ACTION_TITLE",
				"EXECUTION_STATUS",
				"EXECUTION_RESULT",
				"ACTION_NOTE",
				"MODIFIED_BY",
			];
		}

		static $arFields = [
			"ID" => ["FIELD" => "T.ID", "TYPE" => "int"],
			"WORKFLOW_ID" => ["FIELD" => "T.WORKFLOW_ID", "TYPE" => "string"],
			"TYPE" => ["FIELD" => "T.TYPE", "TYPE" => "int"],
			"ACTION_NAME" => ["FIELD" => "T.ACTION_NAME", "TYPE" => "string"],
			"ACTION_TITLE" => ["FIELD" => "T.ACTION_TITLE", "TYPE" => "string"],
			"MODIFIED" => ["FIELD" => "T.MODIFIED", "TYPE" => "datetime"],
			"EXECUTION_STATUS" => ["FIELD" => "T.EXECUTION_STATUS", "TYPE" => "int"],
			"EXECUTION_RESULT" => ["FIELD" => "T.EXECUTION_RESULT", "TYPE" => "int"],
			"ACTION_NOTE" => ["FIELD" => "T.ACTION_NOTE", "TYPE" => "string"],
			"MODIFIED_BY" => ["FIELD" => "T.MODIFIED_BY", "TYPE" => "int"],
		];

		$arSqls = CBPHelper::PrepareSql($arFields, $arOrder, $arFilter, $arGroupBy, $arSelectFields);
		$where = (string)$arSqls["WHERE"];

		// The filter of the list is the WHERE condition CBPHelper::prepareSql builds over the alias T.
		$createQuery = static function () use ($where): Query
		{
			$query = TrackingTable::query()->setCustomBaseTableAlias('T');
			if ($where !== '')
			{
				$query->whereExpr('%s', [static fn() => new \Bitrix\Main\DB\SqlExpression($where)]);
			}

			return $query;
		};

		if (is_array($arGroupBy) && count($arGroupBy) == 0)
		{
			$row = $createQuery()
				->registerRuntimeField(new ExpressionField('CNT', 'COUNT(%s)', 'ID'))
				->setSelect(['CNT'])
				->fetch()
			;

			return $row ? (string)$row['CNT'] : false;
		}

		$fieldTypes = array_map(static fn(array $field): string => $field['TYPE'], $arFields);

		$query = $createQuery();
		[$rawDateKeys, $aliases] = self::applyListShape($query, $fieldTypes, $arOrder, $arGroupBy, $arSelectFields);

		if (!is_array($arNavStartParams))
		{
			return self::createResult($query, $rawDateKeys, aliases: $aliases);
		}

		$topCount = (int)($arNavStartParams['nTopCount'] ?? 0);
		if ($topCount > 0)
		{
			$query->setLimit($topCount);

			return self::createResult($query, $rawDateKeys, aliases: $aliases);
		}

		// A limit of one row keeps the rows unread: past it ORM counts them (or the groups) over a derived table.
		$countQuery = $createQuery();
		self::applyListShape($countQuery, $fieldTypes, $arOrder, $arGroupBy, $arSelectFields);
		$total = (int)$countQuery->setOrder([])->setLimit(1)->countTotal(true)->exec()->getCount();

		return self::createResult($query, $rawDateKeys, $arNavStartParams, $total, $aliases);
	}

	/**
	 * Puts the fields, the groups and the order of getList into the query by the rules of the legacy list: keys in
	 * any case, unknown fields ignored, a date in the order is also given raw under the key with the "_X1" suffix.
	 * In an aggregated query a field outside of the groups is taken as its maximum, so that the query stays valid
	 * where every column has to be grouped or aggregated.
	 *
	 * @param array<string, string> $fieldTypes field => type
	 * @return array{list<string>, array<string, string>} keys of the dates given raw; aliases of the query => keys
	 *     of the rows
	 */
	private static function applyListShape(Query $query, array $fieldTypes, $order, $groupBy, $selectFields): array
	{
		$aggregates = ['COUNT', 'AVG', 'MIN', 'MAX', 'SUM'];
		$order = array_change_key_case($order, CASE_UPPER);

		$groups = [];
		if (is_array($groupBy) && $groupBy)
		{
			$selectFields = $groupBy;
			foreach ($groupBy as $key => $value)
			{
				$value = mb_strtoupper((string)$value);
				if (isset($fieldTypes[$value]) && !in_array(mb_strtoupper((string)$key), $aggregates, true))
				{
					$groups[$value] = true;
				}
			}
		}

		if (is_string($selectFields) && isset($fieldTypes[$selectFields]))
		{
			$selectFields = [$selectFields];
		}

		if (!is_array($selectFields) || !$selectFields || in_array('*', $selectFields))
		{
			$selectFields = array_keys($fieldTypes);
		}
		else
		{
			foreach ($order as $by => $direction)
			{
				if (
					($fieldTypes[$by] ?? null) === 'datetime'
					&& !in_array($by, $selectFields)
				)
				{
					$selectFields[] = $by;
				}
			}
		}

		// alias => [aggregate function or null, field]
		$columns = [];
		foreach ($selectFields as $key => $value)
		{
			$value = mb_strtoupper((string)$value);
			$key = mb_strtoupper((string)$key);
			if (!isset($fieldTypes[$value]))
			{
				continue;
			}

			if (in_array($key, $aggregates, true))
			{
				$columns[$value] = [$key, $value];
				continue;
			}

			$columns[$value] = [null, $value];
			if ($fieldTypes[$value] === 'datetime' && array_key_exists($value, $order))
			{
				$columns[$value . '_X1'] = [null, $value];
			}
		}

		$isAggregated = (bool)$groups;
		foreach ($columns as [$function])
		{
			$isAggregated = $isAggregated || $function !== null;
		}

		$rawDateKeys = [];
		$aliases = [];
		foreach ($columns as $alias => [$function, $field])
		{
			// A date under an aggregate of the list is given as the database gives it.
			if ($alias !== $field || ($function !== null && $fieldTypes[$field] === 'datetime'))
			{
				$rawDateKeys[] = $alias;
			}

			if ($function === null && $isAggregated && !isset($groups[$field]))
			{
				$function = 'MAX';
				$name = self::registerMaxOutsideGroups($query, $field, $fieldTypes[$field]);
			}
			elseif ($function !== null)
			{
				$name = 'LIST_' . $function . '_' . $field;
				if (!$query->getEntity()->hasField($name))
				{
					$query->registerRuntimeField(new ExpressionField($name, $function . '(%s)', $field));
				}
			}

			if ($function === null)
			{
				$query->addSelect($field, $alias === $field ? '' : $alias);
			}
			else
			{
				// ORM denies an alias equal to a field of the entity: the key is given its name back in the rows.
				$aliases['LIST_COLUMN_' . $alias] = $alias;
				$query->addSelect($name, 'LIST_COLUMN_' . $alias);
			}
		}

		if ($groups)
		{
			$query->setGroup(array_keys($groups));
			$query->registerRuntimeField(new ExpressionField('CNT', 'COUNT(%s)', 'ID'));
			$query->addSelect('CNT');
		}

		foreach ($order as $by => $direction)
		{
			if (!isset($fieldTypes[$by]))
			{
				continue;
			}

			$direction = $direction ? mb_strtoupper($direction) : '';
			$direction = $direction === 'ASC' ? 'ASC' : 'DESC';

			if ($isAggregated && !isset($groups[$by]))
			{
				$query->addOrder(self::registerMaxOutsideGroups($query, $by, $fieldTypes[$by]), $direction);
			}
			else
			{
				$query->addOrder($by, $direction);
			}
		}

		return [$rawDateKeys, $aliases];
	}

	/**
	 * @return string name of the runtime field with the maximum of the field, a date one keeps its type
	 */
	private static function registerMaxOutsideGroups(Query $query, string $field, string $type): string
	{
		$name = 'LIST_GROUP_MAX_' . $field;
		if (!$query->getEntity()->hasField($name))
		{
			$expression = new ExpressionField($name, 'MAX(%s)', $field);
			if ($type === 'datetime')
			{
				$expression->configureValueType(Main\ORM\Fields\DatetimeField::class);
			}
			$query->registerRuntimeField($expression);
		}

		return $name;
	}

	public static function clearOld($days = 0)
	{
		$days = (int)$days;
		if ($days <= 0)
		{
			$days = 90;
		}

		$completed = self::shouldClearCompletedTracksOnly() ? ['Y'] : ['N', 'Y'];
		self::deleteByIds(self::selectExpiredIds($days, static::CLEAR_LOG_TYPES, $completed));

		return true;
	}

	private function cutLogSize(string $workflowId, int $size): bool
	{
		// The limit is set through ORM without an offset: the MySQL form of LIMIT with an offset is rejected
		// by PostgreSQL, so the first $size rows (the kept ones) are skipped while reading.
		$result = TrackingTable::query()
			->setSelect(['ID'])
			->where('WORKFLOW_ID', $workflowId)
			->whereIn('TYPE', static::CLEAR_LOG_TYPES)
			->setOrder(['ID' => 'DESC'])
			->setLimit($size + 100)
			->exec()
		;

		$ids = [];
		$position = 0;
		while (($row = $result->fetch()) && count($ids) < 100)
		{
			if ($position++ >= $size)
			{
				$ids[] = (int)$row['ID'];
			}
		}

		try
		{
			self::deleteByIds($ids);
		}
		catch (Main\DB\SqlQueryException)
		{
			// The journal is cut again on the next write of the process.
		}

		return true;
	}

	private static function getClearLogTypesSql(): string
	{
		return implode(',', array_map('intval', static::CLEAR_LOG_TYPES));
	}

	/**
	 * Rows older than the given number of days, at most CLEAR_LOG_SELECT_LIMIT of them.
	 *
	 * @param list<int>|null $types null - of any type
	 * @param list<string>|null $completed values of COMPLETED, null - any
	 * @return list<int>
	 */
	private static function selectExpiredIds(int $days, ?array $types, ?array $completed): array
	{
		$helper = Main\Application::getConnection()->getSqlHelper();

		$query = TrackingTable::query()
			->setSelect(['ID'])
			->registerRuntimeField(new ExpressionField('CLEAR_BORDER', $helper->addDaysToDateTime(-$days)))
			->whereColumn('MODIFIED', '<', 'CLEAR_BORDER')
			->setLimit(static::CLEAR_LOG_SELECT_LIMIT)
		;

		if ($types !== null)
		{
			$query->whereIn('TYPE', $types);
		}
		if ($completed !== null)
		{
			$query->whereIn('COMPLETED', $completed);
		}

		return self::fetchIds($query);
	}

	/**
	 * @return list<int>
	 */
	private static function fetchIds(Query $query): array
	{
		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	private static function deleteByIds(array $ids): void
	{
		foreach (array_chunk($ids, static::CLEAR_LOG_DELETE_LIMIT) as $partIds)
		{
			TrackingTable::deleteByFilter(['@ID' => $partIds]);
		}
	}

	/**
	 * The result of a TrackingTable query with rows as CDBResult gave them. The factory of the result is private,
	 * so it is called in the scope of the result class.
	 *
	 * @param list<string> $rawDateKeys date keys given in the database format, without the time zone shift
	 * @param array|false $nav navigation parameters of getList, false - without navigation
	 * @param int|null $total number of rows for the navigation
	 * @param array<string, string> $aliases aliases of the query => keys of the rows
	 */
	private static function createResult(
		Query $query,
		array $rawDateKeys,
		array|false $nav = false,
		?int $total = null,
		array $aliases = []
	): CBPTrackingServiceResult
	{
		$factory = \Closure::bind(
			static fn(): CBPTrackingServiceResult => CBPTrackingServiceResult::fromOrmQuery(
				$query,
				$rawDateKeys,
				$nav,
				$total,
				$aliases
			),
			null,
			CBPTrackingServiceResult::class
		);

		return $factory();
	}

	private function cutLogSizeDeferred(string $workflowId)
	{
		$this->cutQueue[$workflowId] = true;
		$this->setCutJob();
	}

	private function setCutJob()
	{
		static $inserted = false;

		if (!$inserted)
		{
			Main\Application::getInstance()->addBackgroundJob(
				[$this, 'doBackgroundCut'],
				[],
				Main\Application::JOB_PRIORITY_LOW - 10
			);
			$inserted = true;
		}
	}

	public function doBackgroundCut()
	{
		$size = self::getLogSizeLimit();
		$list = array_keys($this->cutQueue);
		$this->cutQueue = [];//clear

		foreach ($list as $workflowId)
		{
			$this->cutLogSize($workflowId, $size);
		}
	}

	private static function getLogSizeLimit(): int
	{
		static $limit;
		if ($limit === null)
		{
			$limit = Main\ModuleManager::isModuleInstalled('bitrix24') ? 50 : 0;
		}

		return $limit;
	}

	public static function shouldClearCompletedTracksOnly(): bool
	{
		if (Main\ModuleManager::isModuleInstalled('bitrix24'))
		{
			//more logic later
			return false;
		}

		return true;
	}
}

class CBPTrackingServiceResult extends CDBResult
{
	public function fetch()
	{
		$result = parent::Fetch();

		if ($result && isset($result['ACTION_NOTE']) && is_string($result['ACTION_NOTE']))
		{
			$actionNote = $result['ACTION_NOTE'];

			if (isset($result['TYPE']) && in_array((int)$result['TYPE'], CBPTrackingService::DEBUG_TRACK_TYPES, true))
			{
				$decodedActionNote = [];
				try
				{
					$decodedActionNote = \Bitrix\Main\Web\Json::decode($actionNote);
				}
				catch (ArgumentException)
				{}

				if (is_array($decodedActionNote))
				{
					array_walk_recursive($decodedActionNote, static function (&$value) {
						if (is_string($value))
						{
							$value = Emoji::decode($value);
						}
					});
				}

				if (isset($decodedActionNote['propertyValue']) && is_string($decodedActionNote['propertyValue']))
				{
					$propertyValue = $decodedActionNote['propertyValue'];
					$propertyValue = \CBPTrackingService::parseStringParameter($propertyValue, null, false);
					$propertyValue = self::convertTimestampTag($propertyValue);
					$decodedActionNote['propertyValue'] = $propertyValue;
				}

				$result['ACTION_NOTE'] = \Bitrix\Main\Web\Json::encode($decodedActionNote);
			}
			else
			{
				$actionNote = \CBPTrackingService::parseStringParameter($actionNote, null, false);
				$actionNote = self::convertTimestampTag($actionNote);

				$result['ACTION_NOTE'] = $actionNote;
			}
		}

		return $result;
	}

	/**
	 * Rows are read from the query result as a stream.
	 *
	 * @param list<string> $rawDateKeys date keys given in the database format, without the time zone shift
	 * @param array|false $nav navigation parameters of getList, false - without navigation
	 * @param int|null $total number of rows for the navigation
	 * @param array<string, string> $aliases aliases of the query => keys of the rows
	 */
	private static function fromOrmQuery(
		Query $query,
		array $rawDateKeys,
		array|false $nav = false,
		?int $total = null,
		array $aliases = []
	): self
	{
		if ($nav !== false)
		{
			$result = new self();
			$result->applyNavigation($query, (int)$total, $nav, $rawDateKeys, $aliases);

			return $result;
		}

		$ormResult = $query->exec();
		$ormResult->addFetchDataModifier(
			static fn(array $row): array => self::toLegacyRow($row, $rawDateKeys, $aliases)
		);

		return new self($ormResult);
	}

	/**
	 * The page of the query as CDBResult::NavQuery() gives it: the same navigation parameters, counters and rows
	 * of the page in arResult, the rows over the page size (iNavAddRecords) in arResultAdd.
	 *
	 * @param int $total number of rows (groups) of the query
	 * @param list<string> $rawDateKeys date keys given in the database format, without the time zone shift
	 * @param array<string, string> $aliases aliases of the query => keys of the rows
	 * @return bool false - the rows were not read: a substitution function or a page out of range
	 */
	private function applyNavigation(
		Query $query,
		int $total,
		array $nav,
		array $rawDateKeys,
		array $aliases = []
	): bool
	{
		if (isset($nav['SubstitutionFunction']))
		{
			$nav['SubstitutionFunction']($this, $query->getQuery(), $total, $nav);

			return false;
		}

		$descPageNumbering = $nav['bDescPageNumbering'] ?? false;

		$this->InitNavStartVars($nav);
		$this->NavRecordCount = $total;

		if ($this->NavShowAll)
		{
			$this->NavPageSize = $this->NavRecordCount;
		}

		$this->NavPageCount = ($this->NavPageSize > 0 ? floor($this->NavRecordCount / $this->NavPageSize) : 0);
		if ($descPageNumbering)
		{
			$makeweight = 0;
			if ($this->NavPageSize > 0)
			{
				$makeweight = ($this->NavRecordCount % $this->NavPageSize);
			}
			if ($this->NavPageCount == 0 && $makeweight > 0)
			{
				$this->NavPageCount = 1;
			}

			$this->calculatePageNumber($this->NavPageCount);

			$firstRecord = 0;
			if ($this->NavPageNomer != $this->NavPageCount)
			{
				$firstRecord += $makeweight;
			}

			$firstRecord += ($this->NavPageCount - $this->NavPageNomer) * $this->NavPageSize;
			$lastRecord = $makeweight + ($this->NavPageCount - $this->NavPageNomer + 1) * $this->NavPageSize;
		}
		else
		{
			if ($this->NavPageSize > 0 && ($this->NavRecordCount % $this->NavPageSize > 0))
			{
				$this->NavPageCount++;
			}

			$this->calculatePageNumber(1, true, (bool)($nav['checkOutOfRange'] ?? false));
			if ($this->NavPageNomer === null)
			{
				return false;
			}

			$firstRecord = $this->NavPageSize * ($this->NavPageNomer - 1);
			$lastRecord = $this->NavPageSize * $this->NavPageNomer;
		}

		$additionalRecords = (int)($nav['iNavAddRecords'] ?? 0);

		if (!$this->NavShowAll)
		{
			$query->setLimit((int)($lastRecord - $firstRecord + $additionalRecords))->setOffset((int)$firstRecord);
		}

		$ormResult = $query->exec();
		$this->result = $ormResult->getResource();

		$rows = [];
		$addRows = [];
		$count = 0;
		while ($row = $ormResult->fetch())
		{
			$row = self::toLegacyRow($row, $rawDateKeys, $aliases);
			$count++;
			if ((int)($lastRecord - $firstRecord) > 0 && $count > ($lastRecord - $firstRecord))
			{
				$addRows[] = $row;
			}
			else
			{
				$rows[] = $row;
			}
		}

		$this->arResult = ($rows ?: false);
		$this->arResultAdd = ($addRows ?: false);
		$this->nSelectedCount = $total;
		$this->bDescPageNumbering = $descPageNumbering;
		$this->bFromLimited = true;

		return true;
	}

	/**
	 * Values as CDBResult gave them: numbers as strings, MODIFIED in the site format shifted by CTimeZone.
	 *
	 * @param array<string, string> $aliases aliases of the query => keys of the rows
	 */
	private static function toLegacyRow(array $row, array $rawDateKeys, array $aliases = []): array
	{
		if ($aliases)
		{
			$renamed = [];
			foreach ($row as $key => $value)
			{
				$renamed[$aliases[$key] ?? $key] = $value;
			}
			$row = $renamed;
		}

		foreach ($row as $key => $value)
		{
			if (is_int($value) || is_float($value))
			{
				$row[$key] = (string)$value;
			}
			elseif ($value instanceof Main\Type\DateTime)
			{
				if (in_array($key, $rawDateKeys, true))
				{
					$row[$key] = $value->format('Y-m-d H:i:s');
				}
				elseif ($key === 'MODIFIED')
				{
					$row[$key] = $value->toString();
				}
			}
		}

		return $row;
	}

	private static function convertTimestampTag($string): string
	{
		return preg_replace_callback(
			'/\[timestamp=(\d+)\].*\[\/timestamp\]/i',
			static function ($matches)
			{
				$timestamp = (int)$matches[1];

				$datetime = new \Bitrix\Bizproc\BaseType\Value\DateTime($timestamp, CTimeZone::GetOffset());
				if ($datetime->getTimestamp() === null)
				{
					return '';
				}

				return (string)$datetime;
			},
			$string
		);
	}
}

class CBPTrackingType
{
	public const Unknown = 0;
	public const ExecuteActivity = 1;
	public const CloseActivity = 2;
	public const CancelActivity = 3;
	public const FaultActivity = 4;
	public const Custom = 5;
	public const Report = 6;
	public const AttachedEntity = 7;
	public const Trigger = 8;
	public const Error = 9;
	public const Debug = 10;
	public const DebugAutomation = 11;
	public const DebugDesigner = 12;
	public const DebugLink = 13;

	/**
	 * An activity the engine reached but did not run: switched off, or its condition was not met. The
	 * reason goes into ACTION_NOTE, and the record is journalled under the log rule of ExecuteActivity
	 * ({@see CBPTrackingService::canWrite()}).
	 */
	public const SkipActivity = 14;
}
