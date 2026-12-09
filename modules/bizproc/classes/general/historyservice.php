<?php

use Bitrix\Bizproc\Internal\Model\HistoryTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Context;
use Bitrix\Main\ObjectException;
use Bitrix\Main\ORM\Fields\BooleanField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;

class CBPHistoryService extends CBPRuntimeService
{
	/** Columns of HistoryTable that the service writes: column => whether the value is an integer. */
	private const TABLE_COLUMNS = [
		'ID' => true,
		'MODULE_ID' => false,
		'ENTITY' => false,
		'DOCUMENT_ID' => false,
		'NAME' => false,
		'DOCUMENT' => false,
		'USER_ID' => true,
	];

	private const UPDATE_BATCH_SIZE = 500;

	private const FIELD_TYPES = [
		'ID' => 'int',
		'MODULE_ID' => 'string',
		'ENTITY' => 'string',
		'DOCUMENT_ID' => 'string',
		'NAME' => 'string',
		'DOCUMENT' => 'string',
		'MODIFIED' => 'datetime',
		'USER_ID' => 'int',
		'USER_NAME' => 'string',
		'USER_LAST_NAME' => 'string',
		'USER_SECOND_NAME' => 'string',
		'USER_LOGIN' => 'string',
	];

	private const USER_FIELDS = [
		'USER_NAME' => 'USER.NAME',
		'USER_LAST_NAME' => 'USER.LAST_NAME',
		'USER_SECOND_NAME' => 'USER.SECOND_NAME',
		'USER_LOGIN' => 'USER.LOGIN',
	];

	private const RAW_PREFIX = 'RAW_';

	private const AGGREGATE_FUNCTIONS = ['COUNT', 'AVG', 'MIN', 'MAX', 'SUM'];

	/** Legacy filter operation => ORM operator. */
	private const FILTER_OPERATORS = [
		'=' => '=',
		'>=' => '>=',
		'>' => '>',
		'<=' => '<=',
		'<' => '<',
		'LIKE' => 'like',
	];

	private static int $expressionCounter = 0;

	protected $useGZipCompression = false;

	public function __construct()
	{
		$this->useGZipCompression = \CBPWorkflowTemplateLoader::useGZipCompression();
	}

	protected function parseFields(&$arFields, $id = 0)
	{
		$id = (int)$id;
		$updateMode = ($id > 0);
		$addMode = !$updateMode;

		if ($addMode && !is_set($arFields, "DOCUMENT_ID"))
			throw new CBPArgumentNullException("DOCUMENT_ID");

		if (is_set($arFields, "DOCUMENT_ID") || $addMode)
		{
			$arDocumentId = CBPHelper::ParseDocumentId($arFields["DOCUMENT_ID"]);
			$arFields["MODULE_ID"] = $arDocumentId[0];
			if ($arFields["MODULE_ID"] == '')
				$arFields["MODULE_ID"] = false;
			$arFields["ENTITY"] = $arDocumentId[1];
			$arFields["DOCUMENT_ID"] = $arDocumentId[2];
		}

		if (is_set($arFields, "NAME") || $addMode)
		{
			$arFields["NAME"] = (string) $arFields["NAME"];
			if ($arFields["NAME"] == '')
				throw new CBPArgumentNullException("NAME");
		}

		if (is_set($arFields, "DOCUMENT"))
		{
			if ($arFields["DOCUMENT"] == null)
			{
				$arFields["DOCUMENT"] = false;
			}
			elseif (is_array($arFields["DOCUMENT"]))
			{
				if (count($arFields["DOCUMENT"]) > 0)
					$arFields["DOCUMENT"] = $this->GetSerializedForm($arFields["DOCUMENT"]);
				else
					$arFields["DOCUMENT"] = false;
			}
			else
			{
				throw new CBPArgumentTypeException("DOCUMENT");
			}
		}

		unset($arFields["MODIFIED"]);
	}

	private function getSerializedForm($arTemplate)
	{
		$buffer = serialize($arTemplate);
		if ($this->useGZipCompression)
			$buffer = gzcompress($buffer, 9);
		return $buffer;
	}

	public static function add($arFields)
	{
		$h = new CBPHistoryService();
		return $h->AddHistory($arFields);
	}

	public static function update($id, $arFields)
	{
		$h = new CBPHistoryService();
		return $h->UpdateHistory($id, $arFields);
	}

	private static function generateFilePath($documentId)
	{
		$arDocumentId = CBPHelper::ParseDocumentId($documentId);

		$dest = "/bizproc/";
		if ($arDocumentId[0] <> '')
			$dest .= preg_replace("/[^a-zA-Z0-9._]/i", "_", $arDocumentId[0]);
		else
			$dest .= "NA";
		$documentIdMD5 = md5($arDocumentId[2]);
		$dest .= "/".preg_replace("/[^a-zA-Z0-9_]/i", "_", $arDocumentId[1])."/".mb_substr($documentIdMD5, 0, 3)."/".$documentIdMD5;

		return $dest;
	}

	public function deleteHistory($id, $documentId = null)
	{
		$id = intval($id);
		if ($id <= 0)
			throw new Exception("id");

		$arFilter = array("ID" => $id);
		if ($documentId != null)
			$arFilter["DOCUMENT_ID"] = $documentId;

		$db = $this->GetHistoryList(
			array(),
			$arFilter,
			false,
			false,
			array("ID", "MODULE_ID", "ENTITY", "DOCUMENT_ID")
		);
		if ($ar = $db->Fetch())
		{
			$deleteFile = true;
			foreach(GetModuleEvents("bizproc", "OnBeforeDeleteFileFromHistory", true) as $event)
			{
				if(ExecuteModuleEventEx($event, array($id, $documentId)) !== true)
				{
					$deleteFile = false;
					break;
				}
			}

			if ($deleteFile)
			{
				$dest = self::GenerateFilePath($ar["DOCUMENT_ID"]);
				DeleteDirFilesEx("/".(COption::GetOptionString("main", "upload_dir", "upload")).$dest."/".$ar["ID"]);
				if(CModule::IncludeModule('clouds'))
					CCloudStorage::DeleteDirFilesEx($dest."/".$ar["ID"]);
			}

			try
			{
				HistoryTable::delete($id);
			}
			catch (SqlQueryException)
			{
				// errors are ignored, as before
			}
		}
	}

	public static function delete($id, $documentId = null)
	{
		$h = new CBPHistoryService();
		$h->DeleteHistory($id, $documentId);
	}

	public function deleteHistoryByDocument($documentId)
	{
		$arDocumentId = CBPHelper::ParseDocumentId($documentId);

		$dest = self::GenerateFilePath($documentId);
		DeleteDirFilesEx("/".(COption::GetOptionString("main", "upload_dir", "upload")).$dest);
		if(CModule::IncludeModule('clouds'))
			CCloudStorage::DeleteDirFilesEx($dest);

		$filter = Query::filter()
			->where('DOCUMENT_ID', $arDocumentId[2])
			->where('ENTITY', $arDocumentId[1])
		;
		if ($arDocumentId[0] <> '')
		{
			$filter->where('MODULE_ID', $arDocumentId[0]);
		}
		else
		{
			$filter->whereNull('MODULE_ID');
		}

		try
		{
			HistoryTable::deleteByFilter($filter);
		}
		catch (SqlQueryException)
		{
			// errors are ignored, as before
		}
	}

	public static function deleteByDocument($documentId)
	{
		$h = new CBPHistoryService();
		$h->DeleteHistoryByDocument($documentId);
	}

	public static function getById($id)
	{
		$id = intval($id);
		if ($id <= 0)
			throw new CBPArgumentNullException("id");

		$h = new CBPHistoryService();
		$db = $h->GetHistoryList(array(), array("ID" => $id));
		return $db->GetNext();
	}

	public static function getList($arOrder = array("ID" => "DESC"), $arFilter = array(), $arGroupBy = false, $arNavStartParams = false, $arSelectFields = array())
	{
		$h = new CBPHistoryService();
		return $h->GetHistoryList($arOrder, $arFilter, $arGroupBy, $arNavStartParams, $arSelectFields);
	}

	public static function recoverDocumentFromHistory($id)
	{
		$history = self::GetById($id);
		if (!$history)
		{
			throw new CBPArgumentException(str_replace("#ID#", intval($id), GetMessage("BPCGHIST_INVALID_ID")));
		}

		return CBPRuntime::getRuntime()->getDocumentService()->recoverDocumentFromHistory(
			$history["DOCUMENT_ID"], $history["DOCUMENT"]
		);
	}

	public static function prepareFileForHistory($documentId, $arFileId, $historyIndex)
	{
		$dest = self::GenerateFilePath($documentId);

		$fileParameterIsArray = true;
		if (!is_array($arFileId))
		{
			$arFileId = array($arFileId);
			$fileParameterIsArray = false;
		}

		$result = array();

		foreach ($arFileId as $fileId)
		{
			if($ar = CFile::GetFileArray($fileId))
			{
				$newFilePath = CFile::CopyFile($fileId, false, $dest."/".$historyIndex."/".$ar["FILE_NAME"]);
				if ($newFilePath)
					$result[] = $newFilePath;
			}
		}

		if (!$fileParameterIsArray)
		{
			if (count($result) > 0)
				$result = $result[0];
			else
				$result = "";
		}

		return $result;
	}

	public static function mergeHistory($firstDocumentId, $secondDocumentId)
	{
		$arFirstDocumentId = CBPHelper::ParseDocumentId($firstDocumentId);
		$arSecondDocumentId = CBPHelper::ParseDocumentId($secondDocumentId);

		// MODULE_ID is compared and written as a string: an empty module matches '' and is stored as ''
		$filter = Query::filter()
			->where('DOCUMENT_ID', (string)$arSecondDocumentId[2])
			->where('ENTITY', (string)$arSecondDocumentId[1])
			->where('MODULE_ID', (string)$arSecondDocumentId[0])
		;

		self::updateHistoryRows(
			$filter,
			[
				'DOCUMENT_ID' => (string)$arFirstDocumentId[2],
				'ENTITY' => (string)$arFirstDocumentId[1],
				'MODULE_ID' => (string)$arFirstDocumentId[0],
			]
		);
	}

	public static function migrateDocumentType($oldType, $newType, $workflowTemplateIds)
	{
		$arOldType = CBPHelper::ParseDocumentId($oldType);
		$arNewType = CBPHelper::ParseDocumentId($newType);

		$templateIds = array_values(array_filter(array_map('intval', (array)$workflowTemplateIds)));
		if (empty($templateIds))
		{
			return;
		}

		$documentIds = WorkflowStateTable::query()
			->setSelect(['DOCUMENT_ID'])
			->whereIn('WORKFLOW_TEMPLATE_ID', $templateIds)
			->where('MODULE_ID', (string)$arOldType[0])
			->where('ENTITY', (string)$arOldType[1])
		;

		$filter = Query::filter()
			->where('ENTITY', (string)$arOldType[1])
			->where('MODULE_ID', (string)$arOldType[0])
			->whereIn('DOCUMENT_ID', $documentIds)
		;

		self::updateHistoryRows(
			$filter,
			[
				'ENTITY' => (string)$arNewType[1],
				'MODULE_ID' => (string)$arNewType[0],
			]
		);
	}

	/**
	 * Updates the rows by their IDs in batches: an UPDATE with a subquery to the same table fails on MySQL.
	 */
	private static function updateHistoryRows(ConditionTree $filter, array $data): void
	{
		$lastId = 0;
		do
		{
			$rows = HistoryTable::query()
				->setSelect(['ID'])
				->where($filter)
				->where('ID', '>', $lastId)
				->setOrder(['ID' => 'ASC'])
				->setLimit(self::UPDATE_BATCH_SIZE)
				->fetchAll()
			;
			$ids = array_map(static fn(array $row): int => (int)$row['ID'], $rows);
			if (empty($ids))
			{
				break;
			}

			$result = HistoryTable::updateMulti($ids, $data, true);
			if (!$result->isSuccess())
			{
				throw new SystemException(implode('; ', $result->getErrorMessages()));
			}

			$lastId = max($ids);
		}
		while (count($ids) === self::UPDATE_BATCH_SIZE);
	}

	public function addHistory($arFields)
	{
		self::ParseFields($arFields, 0);

		$data = self::toTableData($arFields);
		$data['MODIFIED'] = self::currentDbTime();

		$addResult = HistoryTable::add($data);
		if (!$addResult->isSuccess())
		{
			throw new SystemException(implode('; ', $addResult->getErrorMessages()));
		}

		$ID = (int)$addResult->getId();

		$arEventParams = array(
			"ID" => $ID,
			"DOCUMENT_ID" => array($arFields['MODULE_ID'], $arFields['ENTITY'], $arFields['DOCUMENT_ID']),
		);
		foreach (GetModuleEvents('bizproc', 'OnAddToHistory', true) as $arEvent)
			$result = ExecuteModuleEventEx($arEvent, array($arEventParams));

		return $ID;
	}

	public function updateHistory($id, $arFields)
	{
		$id = intval($id);
		if ($id <= 0)
			throw new CBPArgumentNullException("id");

		self::ParseFields($arFields, $id);

		$data = self::toTableData($arFields);
		unset($data['ID']);
		$data['MODIFIED'] = self::currentDbTime();

		$updateResult = HistoryTable::update($id, $data);
		if (!$updateResult->isSuccess())
		{
			throw new SystemException(implode('; ', $updateResult->getErrorMessages()));
		}

		return $id;
	}

	private static function toTableData(array $fields): array
	{
		$data = [];
		foreach (self::TABLE_COLUMNS as $column => $isInt)
		{
			if (!isset($fields[$column]))
			{
				continue;
			}

			$value = $fields[$column];
			if ($value === false)
			{
				$data[$column] = null;
			}
			else
			{
				$data[$column] = $isInt ? (int)$value : $value;
			}
		}

		return $data;
	}

	private static function currentDbTime(): SqlExpression
	{
		$helper = Application::getConnection()->getSqlHelper();

		return new SqlExpression($helper->getCurrentDateTimeFunction());
	}

	public function getHistoryList($arOrder = array("ID" => "DESC"), $arFilter = array(), $arGroupBy = false, $arNavStartParams = false, $arSelectFields = array())
	{
		if (!is_array($arOrder))
		{
			$arOrder = [];
		}
		if (!is_array($arFilter))
		{
			$arFilter = [];
		}
		if (!is_array($arSelectFields))
		{
			$arSelectFields = [];
		}

		if (count($arSelectFields) <= 0)
			$arSelectFields = array("ID", "MODULE_ID", "ENTITY", "DOCUMENT_ID", "NAME", "DOCUMENT", "MODIFIED", "USER_ID");

		if (count(array_intersect($arSelectFields, array("MODULE_ID", "ENTITY", "DOCUMENT_ID"))) > 0)
		{
			if (!in_array("MODULE_ID", $arSelectFields))
				$arSelectFields[] = "MODULE_ID";
			if (!in_array("ENTITY", $arSelectFields))
				$arSelectFields[] = "ENTITY";
			if (!in_array("DOCUMENT_ID", $arSelectFields))
				$arSelectFields[] = "DOCUMENT_ID";
		}

		if (array_key_exists("DOCUMENT_ID", $arFilter))
		{
			$d = CBPHelper::ParseDocumentId($arFilter["DOCUMENT_ID"]);
			$arFilter["MODULE_ID"] = $d[0];
			$arFilter["ENTITY"] = $d[1];
			$arFilter["DOCUMENT_ID"] = $d[2];
		}

		if (is_array($arGroupBy) && count($arGroupBy) == 0)
		{
			$row = $this->buildQuery($arOrder, $arFilter, $arGroupBy, $arSelectFields, 0)->fetch();

			return $row ? (string)$row['CNT'] : false;
		}

		$topCount = is_array($arNavStartParams) ? (int)($arNavStartParams['nTopCount'] ?? 0) : 0;

		$timeZoneOffset = CTimeZone::Enabled() ? (int)CTimeZone::GetOffset() : 0;
		$query = $this->buildQuery($arOrder, $arFilter, $arGroupBy, $arSelectFields, $timeZoneOffset);

		if (is_array($arNavStartParams) && $topCount <= 0)
		{
			$loadPage = static function (int $offset, ?int $limit) use ($query): array
			{
				if ($limit !== null && $limit <= 0)
				{
					return [[], null];
				}

				$pageQuery = clone $query;
				$pageQuery->setOffset($offset);
				if ($limit !== null)
				{
					$pageQuery->setLimit($limit);
				}

				$resource = self::queryResource($pageQuery);
				$page = new CDBResult($resource);
				$rows = [];
				while ($row = $page->Fetch())
				{
					$rows[] = $row;
				}

				return [$rows, $resource];
			};

			$count = (int)(clone $query)->queryCountTotal();
			$sql = isset($arNavStartParams['SubstitutionFunction']) ? (clone $query)->getQuery() : '';

			$dbResult = new CBPHistoryResult(null, $this->useGZipCompression);
			// the public methods of CBPHistoryResult stay as they were, so the navigation is called in its scope
			(fn() => $this->navigateRows($count, $arNavStartParams, $loadPage, $sql))->call($dbResult);

			return $dbResult;
		}

		if ($topCount > 0)
		{
			$query->setLimit($topCount);
		}

		// as the legacy query: the rows stay in the driver result, a late NavStart reads only its page
		return new CBPHistoryResult(self::queryResource($query), $this->useGZipCompression);
	}

	/**
	 * Runs the query without the hidden primary key columns that Query::exec adds, so the driver result holds
	 * exactly the legacy columns.
	 */
	private static function queryResource(Query $query): mixed
	{
		return $query->getEntity()->getConnection()->query($query->getQuery())->getResource();
	}

	/**
	 * Translates legacy select, filter, order and group parameters into an ORM query. The query selects the columns
	 * in the raw form of the legacy SQL, so the driver result can be read without the ORM: aliases and order of the
	 * legacy SELECT, MODIFIED in the site format shifted by the given time zone offset.
	 */
	private function buildQuery(
		array $order,
		array $filter,
		array|false $groupBy,
		array $select,
		int $timeZoneOffset
	): Query
	{
		$order = array_change_key_case($order, CASE_UPPER);
		$isCount = is_array($groupBy) && count($groupBy) == 0;

		$groupFields = [];
		if (is_array($groupBy) && !$isCount)
		{
			foreach ($groupBy as $functionKey => $field)
			{
				$field = mb_strtoupper((string)$field);
				if (
					isset(self::FIELD_TYPES[$field])
					&& !in_array(mb_strtoupper((string)$functionKey), self::AGGREGATE_FUNCTIONS, true)
					&& !in_array($field, $groupFields, true)
				)
				{
					$groupFields[] = $field;
				}
			}
			$select = $groupBy;
		}
		$isGrouped = !empty($groupFields);

		if ($isCount)
		{
			$keys = ['CNT' => ['cnt', 'CNT']];
		}
		else
		{
			$keys = $this->buildSelectKeys($select, $order, $groupFields);
			if ($isGrouped)
			{
				$keys['CNT'] = ['cnt', 'CNT'];
			}
		}

		// The driver result must carry the legacy aliases, and the ORM denies an alias equal to another field. So the
		// legacy select form of MODIFIED and of an aggregated column replaces the field of the same name in the entity
		// of this query, and the other parts of the query refer to the raw column of such a field.
		$replaced = ['MODIFIED'];
		foreach ($keys as $alias => [$kind])
		{
			if (str_starts_with($kind, 'agg:') && !isset(self::USER_FIELDS[$alias]) && $alias !== 'MODIFIED')
			{
				$replaced[] = $alias;
			}
		}

		$userJoin = false;
		$filterTree = $this->buildFilter($filter, $userJoin, $replaced);

		$ormOrder = [];
		foreach ($order as $by => $direction)
		{
			$by = (string)$by;
			if (!isset(self::FIELD_TYPES[$by]))
			{
				continue;
			}
			if (isset(self::USER_FIELDS[$by]))
			{
				$userJoin = true;
			}
			// a sort key outside the group would change the groups
			if ($isGrouped && !in_array($by, $groupFields, true))
			{
				continue;
			}
			$direction = $direction ? mb_strtoupper((string)$direction) : '';
			$ormOrder[self::ormField($by, $replaced)] = ($direction === 'ASC' ? 'ASC' : 'DESC');
		}

		foreach ($keys as $alias => [$kind])
		{
			if (isset(self::USER_FIELDS[$alias]) && $kind !== 'x1')
			{
				$userJoin = true;
			}
		}

		$query = HistoryTable::query();
		foreach ($replaced as $field)
		{
			$entityField = $query->getEntity()->getField($field);
			$fieldClass = get_class($entityField);
			$query->registerRuntimeField(
				new $fieldClass(self::RAW_PREFIX . $field, ['column_name' => $entityField->getColumnName()])
			);
		}

		if ($isCount || $isGrouped)
		{
			$query->registerRuntimeField(new ExpressionField('CNT', 'COUNT(%s)', self::ormField('ID', $replaced)));
		}

		if ($userJoin)
		{
			$query->registerRuntimeField(
				new Reference(
					'USER',
					UserTable::class,
					Join::on('this.' . self::ormField('USER_ID', $replaced), 'ref.ID'),
					['join_type' => 'INNER']
				)
			);
			// the inner join must stay even when no user field is referenced by the query itself
			$query->whereNotNull('USER.ID');
		}

		$ormSelect = [];
		foreach ($keys as $alias => [$kind, $ormAlias])
		{
			if ($kind === 'cnt')
			{
				$ormSelect[$alias] = 'CNT';
			}
			elseif ($kind === 'x1')
			{
				$ormSelect[$alias] = self::ormField('MODIFIED', $replaced);
			}
			elseif ($kind === 'modified')
			{
				$query->registerRuntimeField(
					new ExpressionField(
						$alias,
						self::siteDateTimeExpression($timeZoneOffset),
						self::ormField($alias, $replaced)
					)
				);
				$ormSelect[$alias] = $alias;
			}
			elseif (str_starts_with($kind, 'agg:'))
			{
				$name = in_array($alias, $replaced, true) ? $alias : $ormAlias;
				$query->registerRuntimeField(
					new ExpressionField($name, substr($kind, 4) . '(%s)', self::ormField($alias, $replaced))
				);
				$ormSelect[$alias] = $name;
			}
			else
			{
				$ormSelect[$alias] = self::ormField($alias, $replaced);
			}
		}

		$query->setSelect($ormSelect);
		$query->where($filterTree);

		if ($isGrouped)
		{
			$query->setGroup(array_map(static fn(string $field) => self::ormField($field, $replaced), $groupFields));
		}

		if (!$isCount)
		{
			$query->setOrder($ormOrder);
		}

		return $query;
	}

	/**
	 * Keys of the result row in the order of the legacy SELECT: alias => [kind, ORM alias].
	 *
	 * @return array<string, array{string, string}>
	 */
	private function buildSelectKeys(array $select, array $order, array $groupFields): array
	{
		$keys = [];

		if (count($select) <= 0 || in_array('*', $select))
		{
			foreach (self::FIELD_TYPES as $field => $type)
			{
				if ($type === 'datetime')
				{
					if (array_key_exists($field, $order))
					{
						$keys[$field . '_X1'] = ['x1', 'MODIFIED'];
					}
					$keys[$field] = ['modified', $field];
				}
				else
				{
					$keys[$field] = ['field', $field];
				}
			}

			return $keys;
		}

		foreach ($order as $by => $direction)
		{
			$by = (string)$by;
			if (
				isset(self::FIELD_TYPES[$by])
				&& self::FIELD_TYPES[$by] === 'datetime'
				&& !in_array($by, $select)
				&& (empty($groupFields) || in_array($by, $groupFields, true))
			)
			{
				$select[] = $by;
			}
		}

		foreach ($select as $functionKey => $field)
		{
			$field = mb_strtoupper((string)$field);
			$functionKey = mb_strtoupper((string)$functionKey);
			if (!isset(self::FIELD_TYPES[$field]) || isset($keys[$field]))
			{
				continue;
			}

			if (in_array($functionKey, self::AGGREGATE_FUNCTIONS, true))
			{
				$keys[$field] = ['agg:' . $functionKey, 'AGG_' . $field];
			}
			elseif (self::FIELD_TYPES[$field] === 'datetime')
			{
				if (array_key_exists($field, $order))
				{
					$keys[$field . '_X1'] = ['x1', 'MODIFIED'];
				}
				$keys[$field] = ['modified', $field];
			}
			else
			{
				$keys[$field] = ['field', $field];
			}
		}

		return $keys;
	}

	/**
	 * ExpressionField text of the legacy DateToCharFunction for '%s': the column plus the time zone offset taken
	 * at the query time, in the full date format of the site.
	 */
	private static function siteDateTimeExpression(int $timeZoneOffset): string
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$placeholder = '#FIELD#';

		$field = $timeZoneOffset !== 0 ? $helper->addSecondsToDateTime($timeZoneOffset, $placeholder) : $placeholder;
		$format = self::fullDateFormat();
		$sql = $helper->formatDate($format, $field);
		if ($connection->getType() === 'mysql' && str_contains(str_replace('TT', '', $format), 'T'))
		{
			// the single "T" gave the lower case am/pm in the legacy DATE_FORMAT of MySQL
			$sql = "REPLACE(REPLACE(" . $sql . ", 'PM', 'pm'), 'AM', 'am')";
		}

		return str_replace(['%', $placeholder], ['%%', '%s'], $sql);
	}

	/**
	 * Shifts a naive date time without a time zone, as DATE_ADD and "+ interval" of the database do.
	 */
	private static function shiftNaive(string $ymdHis, int $seconds): string
	{
		$utc = new \DateTimeZone('UTC');

		return \DateTime::createFromFormat('Y-m-d H:i:s', $ymdHis, $utc)
			->modify(sprintf('%+d seconds', $seconds))
			->format('Y-m-d H:i:s')
		;
	}

	private static function fullDateFormat(): string
	{
		$culture = Context::getCurrent()?->getCulture();
		if ($culture !== null)
		{
			return $culture->getFormatDatetime();
		}

		return CLang::GetDateFormat('FULL');
	}

	/**
	 * @param list<string> $replaced Fields replaced by their legacy select form in the query, see buildQuery.
	 */
	private static function ormField(string $field, array $replaced = []): string
	{
		if (in_array($field, $replaced, true))
		{
			return self::RAW_PREFIX . $field;
		}

		return self::USER_FIELDS[$field] ?? $field;
	}

	/**
	 * Translates the legacy filter by the rules of the former SQL builder of the service.
	 */
	private function buildFilter(array $filter, bool &$userJoin, array $replaced = []): ConditionTree
	{
		$tree = Query::filter();

		foreach ($filter as $key => $values)
		{
			if (!is_array($values))
			{
				$values = [$values];
			}

			$operation = CBPHelper::GetFilterOperation((string)$key);
			$field = $operation['FIELD'];
			if (!isset(self::FIELD_TYPES[$field]))
			{
				continue;
			}
			if (isset(self::USER_FIELDS[$field]))
			{
				$userJoin = true;
			}

			$type = self::FIELD_TYPES[$field];
			$column = self::ormField($field, $replaced);
			$negative = ($operation['NEGATIVE'] === 'Y');

			$branches = [];
			for ($j = 0, $count = count($values); $j < $count; $j++)
			{
				$branch = $this->buildFilterBranch(
					$column,
					$type,
					$operation['OPERATION'],
					$negative,
					$values[$j] ?? null
				);
				if ($branch !== null)
				{
					$branches[] = $branch;
				}
			}

			if ($operation['OR_NULL'] === 'Y')
			{
				$branches[] = $negative ? Query::filter()->whereNotNull($column) : Query::filter()->whereNull($column);
				if ($type === 'int')
				{
					$branches[] = Query::filter()->where($column, $negative ? '<>' : '=', 0);
				}
				elseif ($type === 'string')
				{
					$branches[] = Query::filter()->where($column, $negative ? '<>' : '=', '');
				}
			}

			if (empty($branches))
			{
				continue;
			}

			$keyTree = Query::filter()->logic($negative ? ConditionTree::LOGIC_AND : ConditionTree::LOGIC_OR);
			foreach ($branches as $branch)
			{
				$keyTree->where($branch);
			}
			$tree->where($keyTree);
		}

		return $tree;
	}

	private function buildFilterBranch(
		string $column,
		string $type,
		string $operation,
		bool $negative,
		mixed $value
	): ?ConditionTree
	{
		$ormOperator = self::FILTER_OPERATORS[$operation] ?? null;

		if ($type === 'int')
		{
			if ($ormOperator === null)
			{
				// the query language "%" applies to strings only, the legacy SQL failed on other types
				return Query::filter()->whereExpr('1=0', []);
			}

			$value = intval($value);
			if ($value == 0 && str_contains($operation, '='))
			{
				return $negative
					? Query::filter()
						->whereNotNull($column)
						->where(Query::filter()->where($column, $ormOperator, 0)->negative())
					: Query::filter()
						->logic(ConditionTree::LOGIC_OR)
						->whereNull($column)
						->where($column, $ormOperator, 0)
				;
			}

			return self::negateWithNull($column, Query::filter()->where($column, $ormOperator, $value), $negative);
		}

		if ($type === 'string')
		{
			if ($operation === 'QUERY')
			{
				return self::buildQueryLanguageBranch($column, $value);
			}

			if ($value == '' && str_contains($operation, '='))
			{
				$helper = Application::getConnection()->getSqlHelper();
				$emptyLength = Query::filter()->whereExpr($helper->getLengthFunction('%s') . ' <= 0', [$column]);
				$equal = Query::filter()->where($column, $ormOperator, '');

				return $negative
					? Query::filter()
						->whereNotNull($column)
						->where($emptyLength->negative())
						->where($equal->negative())
					: Query::filter()
						->logic(ConditionTree::LOGIC_OR)
						->whereNull($column)
						->where($emptyLength)
						->where($equal)
				;
			}

			if ($operation === 'LIKE')
			{
				// LIKE of the legacy SQL is case-sensitive on PostgreSQL, the ORM operator gives ILIKE there
				$helper = Application::getConnection()->getSqlHelper();
				$pattern = str_replace('%', '%%', $helper->convertToDbString((string)$value));

				return self::negateWithNull(
					$column,
					self::whereNotAggregatedExpr('%s LIKE ' . $pattern, [$column]),
					$negative
				);
			}

			return self::negateWithNull(
				$column,
				Query::filter()->where($column, $ormOperator, (string)$value),
				$negative
			);
		}

		// datetime
		if ($value == '')
		{
			return $negative
				? Query::filter()->where(Query::filter()->whereNull($column)->negative())
				: Query::filter()->whereNull($column)
			;
		}

		if ($ormOperator === null)
		{
			// the query language "%" applies to strings only, the legacy SQL failed on other types
			return Query::filter()->whereExpr('1=0', []);
		}

		$date = self::parseFilterDate((string)$value);
		if ($date === null)
		{
			// as SQL NULL of the legacy query: the comparison with an unparsable value is never true
			return $negative
				? Query::filter()->whereNull($column)
				: Query::filter()->whereExpr('1=0', [])
			;
		}

		return self::negateWithNull($column, Query::filter()->where($column, $ormOperator, $date), $negative);
	}

	/**
	 * "x" or, for a negative key, "IS NULL OR NOT x".
	 */
	private static function negateWithNull(string $column, ConditionTree $condition, bool $negative): ConditionTree
	{
		if (!$negative)
		{
			return $condition;
		}

		return Query::filter()
			->logic(ConditionTree::LOGIC_OR)
			->whereNull($column)
			->where($condition->negative())
		;
	}

	private static function buildQueryLanguageBranch(string $column, mixed $value): ?ConditionTree
	{
		$placeholder = '#FIELD#';
		$sql = (string)GetFilterQuery($placeholder, $value, 'Y');
		if (trim($sql) === '')
		{
			return null;
		}

		$fieldCount = substr_count($sql, $placeholder);
		if ($fieldCount === 0)
		{
			return Query::filter()->whereExpr('1=0', []);
		}

		return self::whereNotAggregatedExpr(
			str_replace(['%', $placeholder], ['%%', '%s'], $sql),
			array_fill(0, $fieldCount, $column)
		);
	}

	/**
	 * As ConditionTree::whereExpr, but the condition always stays in WHERE: the expression holds user values, and
	 * quotes in them must not lead the aggregate detection of ExpressionField to HAVING.
	 */
	private static function whereNotAggregatedExpr(string $expression, array $fields): ConditionTree
	{
		$name = 'BP_HISTORY_EXPR_' . (++self::$expressionCounter);
		$field = new class($name, $expression, $fields) extends ExpressionField
		{
			public function isAggregated()
			{
				return false;
			}
		};
		$field->configureValueType(BooleanField::class);

		return Query::filter()->where($field, 'expr', true);
	}

	/**
	 * Parses a filter value as CDatabase::CharToDateFunction did: the full site format, then the current
	 * time zone offset is subtracted from the naive time.
	 */
	private static function parseFilterDate(string $value): ?DateTime
	{
		try
		{
			$date = new DateTime($value, Date::convertFormatToPhp(self::fullDateFormat()));
		}
		catch (ObjectException)
		{
			return null;
		}

		$naive = $date->format('Y-m-d H:i:s');
		if (CTimeZone::Enabled())
		{
			$offset = (int)CTimeZone::GetOffset();
			if ($offset !== 0)
			{
				$naive = self::shiftNaive($naive, -$offset);
			}
		}

		return new DateTime($naive, 'Y-m-d H:i:s');
	}
}

class CBPHistoryResult extends CDBResult
{
	private $useGZipCompression = false;

	public function __construct($res, $useGZipCompression)
	{
		$this->useGZipCompression = $useGZipCompression;
		parent::__construct($res);
	}

	private function getFromSerializedForm($value)
	{
		if ($value <> '')
		{
			if ($this->useGZipCompression)
				$value = gzuncompress($value);

			$value = unserialize($value, ['allowed_classes' => false]);
			if (!is_array($value))
				$value = array();
		}
		else
		{
			$value = array();
		}
		return $value;
	}

	/**
	 * Fills the page of the result the way CDBResult::NavQuery does, but with rows loaded by the callback.
	 *
	 * @param int $count Total number of rows (groups for a grouped query).
	 * @param array $navParams Navigation parameters of NavQuery.
	 * @param callable(int, ?int): array $loadPage Returns materialized rows by an offset and a limit (null - all)
	 * and the driver result they were read from.
	 * @param string $sql Query text without limit and offset for SubstitutionFunction.
	 */
	private function navigateRows(int $count, array $navParams, callable $loadPage, string $sql = ''): void
	{
		if (isset($navParams['SubstitutionFunction']))
		{
			$navParams['SubstitutionFunction']($this, $sql, $count, $navParams);

			return;
		}

		$descPageNumbering = $navParams['bDescPageNumbering'] ?? false;

		$this->InitNavStartVars($navParams);
		$this->NavRecordCount = $count;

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
			$this->resetSessionNavVars();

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

			$this->calculatePageNumber(1, true, (bool)($navParams['checkOutOfRange'] ?? false));
			$this->resetSessionNavVars();
			if ($this->NavPageNomer === null)
			{
				return;
			}

			$firstRecord = $this->NavPageSize * ($this->NavPageNomer - 1);
			$lastRecord = $this->NavPageSize * $this->NavPageNomer;
		}

		$additionalRecords = (int)($navParams['iNavAddRecords'] ?? 0);

		[$rows, $this->result] = $this->NavShowAll
			? $loadPage(0, null)
			: $loadPage((int)$firstRecord, (int)($lastRecord - $firstRecord + $additionalRecords))
		;

		$pageRows = [];
		$addRows = [];
		$pageSize = (int)($lastRecord - $firstRecord);
		foreach (array_values($rows) as $index => $row)
		{
			if ($pageSize > 0 && $index >= $pageSize)
			{
				$addRows[] = $row;
			}
			else
			{
				$pageRows[] = $row;
			}
		}

		$this->arResult = (!empty($pageRows) ? $pageRows : false);
		$this->arResultAdd = (!empty($addRows) ? $addRows : false);
		$this->nSelectedCount = $count;
		$this->bDescPageNumbering = $descPageNumbering;
		$this->bFromLimited = true;
	}

	/**
	 * The legacy copy of the NavQuery result carried neither the session keys nor the anchor.
	 */
	private function resetSessionNavVars(): void
	{
		$this->SESS_SIZEN = null;
		$this->SESS_PAGEN = null;
		$this->SESS_ALL = null;
		$this->add_anchor = '';
	}

	function fetch()
	{
		$res = parent::Fetch();

		if ($res)
		{
			if (array_key_exists("DOCUMENT_ID", $res))
				$res["DOCUMENT_ID"] = array($res["MODULE_ID"], $res["ENTITY"], $res["DOCUMENT_ID"]);
			if (array_key_exists("DOCUMENT", $res))
				$res["DOCUMENT"] = $this->GetFromSerializedForm($res["DOCUMENT"]);
		}

		return $res;
	}
}
