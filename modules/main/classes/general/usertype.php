<?php

/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage main
 * @copyright 2001-2026 Bitrix
 */

use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\Callback;
use Bitrix\Main\UserFieldTable;
use Bitrix\Main\UserFieldLangTable;
use Bitrix\Main\UserField\Internal\UserFieldHelper;
use Bitrix\Main\ORM\Fields;

IncludeModuleLangFile(__FILE__);

/**
 * This class is used to manage metadata of user properties.
 *
 * <p>Selections, Deletion, Addition, and Update of metadata in the b_user_field table.</p>
 * ID
 * ENTITY_ID (example: IBLOCK_SECTION, USER ....)
 * FIELD_NAME (example: UF_EMAIL, UF_SOME_COUNTER ....)
 * SORT -- used to do check in the specified order
 * BASE_TYPE - String, Number, Integer, Enumeration, File, DateTime
 * USER_TYPE_ID
 * SETTINGS (blob) -- to store some settings which may be useful for a field instance
 * [some base settings common to all types: mandatory or no, etc.]
 */
class CAllUserTypeEntity extends CDBResult
{
	protected static $cache = [];

	protected function CreatePropertyTables($entityId)
	{
		$entityId = strtolower($entityId);

		$connection = Application::getConnection();

		if (!$connection->isTableExists("b_utm_" . $entityId))
		{
			$connection->createTable("b_utm_" . $entityId, [
				'ID' => new Fields\IntegerField('ID'),
				'VALUE_ID' => new Fields\IntegerField('VALUE_ID'),
				'FIELD_ID' => new Fields\IntegerField('FIELD_ID'),
				'VALUE' => new Fields\TextField('VALUE', ['nullable' => true]),
				'VALUE_INT' => new Fields\IntegerField('VALUE_INT', ['nullable' => true]),
				'VALUE_DOUBLE' => new Fields\FloatField('VALUE_DOUBLE', ['nullable' => true]),
				'VALUE_DATE' => new Fields\DatetimeField('VALUE_DATE', ['nullable' => true]),
			], ['ID'], ['ID']);

			$connection->createIndex("b_utm_" . $entityId, "ix_utm_" . $entityId . "_2", ["VALUE_ID"]);
			$connection->createIndex("b_utm_" . $entityId, "ix_utm_" . $entityId . "_4", ["FIELD_ID", "VALUE_ID", "VALUE_INT"]);
		}

		if (!$connection->isTableExists("b_uts_" . $entityId))
		{
			$connection->createTable("b_uts_" . $entityId, [
				'VALUE_ID' => new Fields\IntegerField('VALUE_ID'),
			], ['VALUE_ID']);
		}
	}

	/**
	 * Function to fetch metadata of a user property.
	 *
	 * <p>Returns an associative array of metadata that can be passed to Update.</p>
	 * @param integer $ID Property identifier
	 * @return array If the property is not found, false is returned
	 * @static
	 */
	public static function GetByID($ID)
	{
		global $DB;

		static $arLabels = ["EDIT_FORM_LABEL", "LIST_COLUMN_LABEL", "LIST_FILTER_LABEL", "ERROR_MESSAGE", "HELP_MESSAGE"];

		if (!array_key_exists($ID, static::$cache))
		{
			$rsUserField = CUserTypeEntity::GetList([], ["ID" => intval($ID)]);
			if ($arUserField = $rsUserField->Fetch())
			{
				$rs = $DB->Query("SELECT * FROM b_user_field_lang WHERE USER_FIELD_ID = " . intval($ID));
				while ($ar = $rs->Fetch())
				{
					foreach ($arLabels as $label)
					{
						$arUserField[$label][$ar["LANGUAGE_ID"]] = $ar[$label];
					}
				}
				static::$cache[$ID] = $arUserField;
			}
			else
			{
				static::$cache[$ID] = false;
			}
		}
		return static::$cache[$ID];
	}

	/**
	 * Function to fetch metadata of user properties.
	 *
	 * <p>Returns CDBResult - a selection based on filter and sorting.</p>
	 * <p>The aSort parameter defaults to array("SORT"=>"ASC", "ID"=>"ASC").</p>
	 * <p>If LANG is passed in aFilter, language messages are additionally selected.</p>
	 * @param array $aSort Associative array for sorting (ID, ENTITY_ID, FIELD_NAME, SORT, USER_TYPE_ID)
	 * @param array $aFilter Associative array for filtering with strict matching (<b>equals</b>) (ID, ENTITY_ID, FIELD_NAME, USER_TYPE_ID, SORT, MULTIPLE, MANDATORY, SHOW_FILTER)
	 * @return CDBResult
	 * @static
	 */
	public static function GetList($aSort = [], $aFilter = [])
	{
		global $DB, $CACHE_MANAGER;

		$aFilter = array_change_key_case($aFilter, CASE_UPPER);

		if (CACHED_b_user_field !== false)
		{
			$cacheId = "b_user_type" . md5(serialize($aSort) . "." . serialize($aFilter));
			$cachDir = isset($aFilter['ENTITY_ID']) ? "b_user_field_" . strtolower($aFilter['ENTITY_ID']) : "b_user_field";
			if ($CACHE_MANAGER->Read(CACHED_b_user_field, $cacheId, $cachDir))
			{
				$arResult = $CACHE_MANAGER->Get($cacheId);
				$res = new CDBResult;
				$res->InitFromArray($arResult);
				return new CUserTypeEntity($res);
			}
		}

		$bLangJoin = false;
		$arFilter = [];
		foreach ($aFilter as $key => $val)
		{
			if (is_array($val) || (string)$val == '')
			{
				continue;
			}

			$val = $DB->ForSql($val);

			switch ($key)
			{
				case "ID":
				case "ENTITY_ID":
				case "FIELD_NAME":
				case "USER_TYPE_ID":
				case "XML_ID":
				case "SORT":
				case "MULTIPLE":
				case "MANDATORY":
				case "SHOW_FILTER":
				case "SHOW_IN_LIST":
				case "EDIT_IN_LIST":
				case "IS_SEARCHABLE":
					$arFilter[] = "UF." . $key . " = '" . $val . "'";
					break;
				case "LANG":
					$bLangJoin = $val;
					break;
			}
		}

		$arOrder = [];
		foreach ($aSort as $key => $val)
		{
			$key = strtoupper($key);
			$ord = (strtoupper($val) <> "ASC" ? "DESC" : "ASC");
			switch ($key)
			{
				case "ID":
				case "ENTITY_ID":
				case "FIELD_NAME":
				case "USER_TYPE_ID":
				case "XML_ID":
				case "SORT":
					$arOrder[] = "UF." . $key . " " . $ord;
					break;
			}
		}
		if (empty($arOrder))
		{
			$arOrder[] = "UF.SORT asc";
			$arOrder[] = "UF.ID asc";
		}
		DelDuplicateSort($arOrder);
		$sOrder = "\nORDER BY " . implode(", ", $arOrder);

		if (empty($arFilter))
		{
			$sFilter = "";
		}
		else
		{
			$sFilter = "\nWHERE " . implode("\nAND ", $arFilter);
		}

		$strSql = "
			SELECT
				UF.ID
				,UF.ENTITY_ID
				,UF.FIELD_NAME
				,UF.USER_TYPE_ID
				,UF.XML_ID
				,UF.SORT
				,UF.MULTIPLE
				,UF.MANDATORY
				,UF.SHOW_FILTER
				,UF.SHOW_IN_LIST
				,UF.EDIT_IN_LIST
				,UF.IS_SEARCHABLE
				,UF.SETTINGS
				" . ($bLangJoin ? "
					,UFL.EDIT_FORM_LABEL
					,UFL.LIST_COLUMN_LABEL
					,UFL.LIST_FILTER_LABEL
					,UFL.ERROR_MESSAGE
					,UFL.HELP_MESSAGE
				" : "") . "
			FROM
				b_user_field UF
				" . ($bLangJoin ? "LEFT JOIN b_user_field_lang UFL on UFL.LANGUAGE_ID = '" . $bLangJoin . "' AND UFL.USER_FIELD_ID = UF.ID" : "") . "
			" . $sFilter . $sOrder;

		if (CACHED_b_user_field === false)
		{
			$res = $DB->Query($strSql);
		}
		else
		{
			$arResult = [];
			$res = $DB->Query($strSql);
			while ($ar = $res->Fetch())
			{
				$arResult[] = $ar;
			}

			/** @noinspection PhpUndefinedVariableInspection */
			$CACHE_MANAGER->SetImmediate($cacheId, $arResult);

			$res = new CDBResult;
			$res->InitFromArray($arResult);
		}

		return new CUserTypeEntity($res);
	}

	/**
	 * Function to validate metadata values of user properties.
	 *
	 * <p>Called in Add and Update methods to check the correctness of the entered values.</p>
	 * <p>Validations:</p>
	 * <ul>
	 * <li>ENTITY_ID - required
	 * <li>ENTITY_ID - no more than 50 characters
	 * <li>ENTITY_ID - must not contain any characters other than 0-9, A-Z, and _
	 * <li>FIELD_NAME - required
	 * <li>FIELD_NAME - at least 4 characters
	 * <li>FIELD_NAME - no more than 50 characters
	 * <li>FIELD_NAME - must not contain any characters other than 0-9, A-Z, and _
	 * <li>FIELD_NAME - must start with UF_
	 * <li>USER_TYPE_ID - required
	 * <li>USER_TYPE_ID - must be registered
	 * </ul>
	 * <p>In case of an error, catch the application exception!</p>
	 * @param integer $ID - property identifier. 0 - for new.
	 * @param array $arFields Property metadata
	 * @param bool $bCheckUserType
	 * @return boolean false - if any validation fails.
	 */
	public function CheckFields($ID, $arFields, $bCheckUserType = true)
	{
		/** @global CUserTypeManager $USER_FIELD_MANAGER */
		global $APPLICATION, $USER_FIELD_MANAGER;
		$aMsg = [];
		static $columnNames = [
			'ID' => true,
			'ENTITY_ID' => true,
			'FIELD_NAME' => true,
			'USER_TYPE_ID' => true,
			'XML_ID' => true,
			'SORT' => true,
			'MULTIPLE' => true,
			'MANDATORY' => true,
			'SHOW_FILTER' => true,
			'SHOW_IN_LIST' => true,
			'EDIT_IN_LIST' => true,
			'IS_SEARCHABLE' => true,
			'SETTINGS' => true,
		];

		foreach ($arFields as $fieldName => $value)
		{
			if (!isset($columnNames[$fieldName]))
			{
				continue;
			}

			$isValidType = $fieldName === 'SETTINGS'
				? (is_array($value) || $value === null)
				: (is_scalar($value) || $value === null)
			;
			if (!$isValidType)
			{
				$aMsg[] = [
					'id' => $fieldName,
					'text' => GetMessage(
						'USER_TYPE_FIELD_VALUE_TYPE_INVALID',
						['#FIELD_NAME#' => htmlspecialcharsbx((string)$fieldName)]
					),
				];
			}
		}

		if (!empty($aMsg))
		{
			$e = new CAdminException($aMsg);
			$APPLICATION->ThrowException($e);
			return false;
		}

		$ID = intval($ID);

		if (($ID <= 0 || array_key_exists("ENTITY_ID", $arFields)) && $arFields["ENTITY_ID"] == '')
		{
			$aMsg[] = ["id" => "ENTITY_ID", "text" => GetMessage("USER_TYPE_ENTITY_ID_MISSING")];
		}
		if (array_key_exists("ENTITY_ID", $arFields))
		{
			if (mb_strlen($arFields["ENTITY_ID"]) > 50)
			{
				$aMsg[] = ["id" => "ENTITY_ID", "text" => GetMessage("USER_TYPE_ENTITY_ID_TOO_LONG1")];
			}
			if (!preg_match('/^[0-9A-Z_]+$/', $arFields["ENTITY_ID"]))
			{
				$aMsg[] = ["id" => "ENTITY_ID", "text" => GetMessage("USER_TYPE_ENTITY_ID_INVALID")];
			}
		}

		if (($ID <= 0 || array_key_exists("FIELD_NAME", $arFields)) && $arFields["FIELD_NAME"] == '')
		{
			$aMsg[] = ["id" => "FIELD_NAME", "text" => GetMessage("USER_TYPE_FIELD_NAME_MISSING")];
		}
		if (array_key_exists("FIELD_NAME", $arFields))
		{
			if (mb_strlen($arFields["FIELD_NAME"]) < 4)
			{
				$aMsg[] = ["id" => "FIELD_NAME", "text" => GetMessage("USER_TYPE_FIELD_NAME_TOO_SHORT")];
			}
			if (mb_strlen($arFields["FIELD_NAME"]) > 50)
			{
				$aMsg[] = ["id" => "FIELD_NAME", "text" => GetMessage("USER_TYPE_FIELD_NAME_TOO_LONG1")];
			}
			if (strncmp($arFields["FIELD_NAME"], "UF_", 3) !== 0)
			{
				$aMsg[] = ["id" => "FIELD_NAME", "text" => GetMessage("USER_TYPE_FIELD_NAME_NOT_UF")];
			}
			if (!preg_match('/^[0-9A-Z_]+$/', $arFields["FIELD_NAME"]))
			{
				$aMsg[] = ["id" => "FIELD_NAME", "text" => GetMessage("USER_TYPE_FIELD_NAME_INVALID")];
			}
		}

		if (($ID <= 0 || array_key_exists("USER_TYPE_ID", $arFields)) && $arFields["USER_TYPE_ID"] == '')
		{
			$aMsg[] = ["id" => "USER_TYPE_ID", "text" => GetMessage("USER_TYPE_USER_TYPE_ID_MISSING")];
		}
		if (
			$bCheckUserType
			&& array_key_exists("USER_TYPE_ID", $arFields)
			&& !$USER_FIELD_MANAGER->GetUserType($arFields["USER_TYPE_ID"])
		)
		{
			$aMsg[] = ["id" => "USER_TYPE_ID", "text" => GetMessage("USER_TYPE_USER_TYPE_ID_INVALID")];
		}

		if (!empty($aMsg))
		{
			$e = new CAdminException($aMsg);
			$APPLICATION->ThrowException($e);
			return false;
		}
		return true;
	}

	/**
	 * Function to add a user property.
	 *
	 * <p>First, the instance method CheckFields is called (i.e., $this->CheckFields($arFields) ).</p>
	 * <p>If the validation is successful, a check is performed to see if such a field already exists for the given entity.</p>
	 * <p>Then, if necessary, tables of the form <b>b_uts_[ENTITY_ID]</b> and <b>b_utm_[ENTITY_ID]</b> are created.</p>
	 * <p>After that, the metadata is saved in the database.</p>
	 * <p>Only after this, <b>the structure of the table b_uts_[ENTITY_ID] is modified</b>.</p>
	 * <p>Array arFields:</p>
	 * <ul>
	 * <li>ENTITY_ID - entity
	 * <li>FIELD_NAME - the actual column name in the database where the property values will be stored.
	 * <li>USER_TYPE_ID - property type
	 * <li>XML_ID - identifier for use in import/export
	 * <li>SORT - sort order (default 100)
	 * <li>MULTIPLE - multiplicity flag Y/N (default N)
	 * <li>MANDATORY - mandatory value input flag Y/N (default N)
	 * <li>SHOW_FILTER - whether to show in the admin list filter and what type to use. See below.
	 * <li>SHOW_IN_LIST - whether to show in the admin list (default Y)
	 * <li>EDIT_IN_LIST - allow editing in forms, but not in API! (default Y)
	 * <li>IS_SEARCHABLE - field participates in search (default N)
	 * <li>SETTINGS - array with property settings dependent on the property type. They are "cleaned" through the type handler PrepareSettings.
	 * <li>EDIT_FORM_LABEL - array of language messages in the form array("ru"=>"привет", "en"=>"hello")
	 * <li>LIST_COLUMN_LABEL
	 * <li>LIST_FILTER_LABEL
	 * <li>ERROR_MESSAGE
	 * <li>HELP_MESSAGE
	 * </ul>
	 * <p>In case of an error, catch the application exception!</p>
	 * <p>Values for SHOW_FILTER:</p>
	 * <ul>
	 * <li>N - do not show
	 * <li>I - exact match
	 * <li>E - mask
	 * <li>S - substring
	 * </ul>
	 * @param array $arFields Metadata of the new property
	 * @param bool $bCheckUserType
	 * @return integer - identifier of the added property, false - if the property was not added.
	 */
	public function Add($arFields, $bCheckUserType = true)
	{
		global $DB, $APPLICATION, $USER_FIELD_MANAGER;

		if (!$this->CheckFields(0, $arFields, $bCheckUserType))
		{
			return false;
		}

		$rs = CUserTypeEntity::GetList([], [
			"ENTITY_ID" => $arFields["ENTITY_ID"],
			"FIELD_NAME" => $arFields["FIELD_NAME"],
		]);

		if ($rs->Fetch())
		{
			$aMsg = [];
			$aMsg[] = [
				"id" => "FIELD_NAME",
				"text" => GetMessage("USER_TYPE_ADD_ALREADY_ERROR", [
					"#FIELD_NAME#" => htmlspecialcharsbx($arFields["FIELD_NAME"]),
					"#ENTITY_ID#" => htmlspecialcharsbx($arFields["ENTITY_ID"]),
				]),
			];
			$e = new CAdminException($aMsg);
			$APPLICATION->ThrowException($e);
			return false;
		}

		unset($arFields["ID"]);
		if (!isset($arFields["SORT"]) || intval($arFields["SORT"]) <= 0)
		{
			$arFields["SORT"] = 100;
		}
		if (!isset($arFields["MULTIPLE"]) || $arFields["MULTIPLE"] !== "Y")
		{
			$arFields["MULTIPLE"] = "N";
		}
		if (!isset($arFields["MANDATORY"]) || $arFields["MANDATORY"] !== "Y")
		{
			$arFields["MANDATORY"] = "N";
		}
		$arFields["SHOW_FILTER"] = mb_substr($arFields["SHOW_FILTER"] ?? '', 0, 1);
		if ($arFields["SHOW_FILTER"] == '' || mb_strpos("NIES", $arFields["SHOW_FILTER"]) === false)
		{
			$arFields["SHOW_FILTER"] = "N";
		}
		if (!isset($arFields["SHOW_IN_LIST"]) || $arFields["SHOW_IN_LIST"] !== "N")
		{
			$arFields["SHOW_IN_LIST"] = "Y";
		}
		if (!isset($arFields["EDIT_IN_LIST"]) || $arFields["EDIT_IN_LIST"] !== "N")
		{
			$arFields["EDIT_IN_LIST"] = "Y";
		}
		if (!isset($arFields["IS_SEARCHABLE"]) || $arFields["IS_SEARCHABLE"] !== "Y")
		{
			$arFields["IS_SEARCHABLE"] = "N";
		}

		if (!array_key_exists("SETTINGS", $arFields))
		{
			$arFields["SETTINGS"] = [];
		}
		$arFields["SETTINGS"] = serialize($USER_FIELD_MANAGER->PrepareSettings(0, $arFields, $bCheckUserType));

		/**
		 * events
		 * PROVIDE_STORAGE - use own uf subsystem to store data (uts/utm tables)
		 */
		$commonEventResult = ['PROVIDE_STORAGE' => true];

		foreach (GetModuleEvents("main", "OnBeforeUserTypeAdd", true) as $arEvent)
		{
			$eventResult = ExecuteModuleEventEx($arEvent, [&$arFields]);

			if ($eventResult === false)
			{
				if ($APPLICATION->GetException())
				{
					return false;
				}

				$aMsg = [];
				$aMsg[] = [
					"id" => "FIELD_NAME",
					"text" => GetMessage("USER_TYPE_ADD_ERROR", [
						"#FIELD_NAME#" => htmlspecialcharsbx($arFields["FIELD_NAME"]),
						"#ENTITY_ID#" => htmlspecialcharsbx($arFields["ENTITY_ID"]),
					]),
				];

				$e = new CAdminException($aMsg);
				$APPLICATION->ThrowException($e);

				return false;
			}
			elseif (is_array($eventResult))
			{
				$commonEventResult = array_merge($commonEventResult, $eventResult);
			}
		}

		if (is_object($USER_FIELD_MANAGER))
		{
			$USER_FIELD_MANAGER->CleanCache();
		}

		$entityId = strtolower($arFields['ENTITY_ID']);

		$connection = Application::getConnection();

		$lockName = 'uf_sync_' . $entityId;
		if (!$connection->lock($lockName, -1))
		{
			throw new SystemException('Could not acquire user field schema lock.');
		}

		try
		{
			$result = true;
			if ($commonEventResult['PROVIDE_STORAGE'])
			{
				$strType = $USER_FIELD_MANAGER->getUtsDBColumnType($arFields);

				if (!$strType)
				{
					$aMsg = [[
						"id" => "FIELD_NAME",
						"text" => GetMessage("USER_TYPE_ADD_ERROR", [
							"#FIELD_NAME#" => htmlspecialcharsbx($arFields["FIELD_NAME"]),
							"#ENTITY_ID#" => htmlspecialcharsbx($arFields["ENTITY_ID"]),
						]),
					]];
					$e = new CAdminException($aMsg);
					$APPLICATION->ThrowException($e);

					return false;
				}

				$this->CreatePropertyTables($arFields["ENTITY_ID"]);

				$tableName = 'b_uts_' . $entityId;
				$tableFields = $DB->GetTableFields($tableName, false);

				if (isset($tableFields[$arFields['FIELD_NAME']]))
				{
					// delayed drop hasn't finished job yet, call it manually
					static::syncColumns($entityId);
				}

				$result = (bool)$DB->DDL(
					'ALTER TABLE ' . $tableName . ' ADD ' . $arFields['FIELD_NAME'] . ' ' . $strType,
					true,
				);

				if (!$result)
				{
					$aMsg = [[
						"id" => "FIELD_NAME",
						"text" => GetMessage("USER_TYPE_ADD_ERROR", [
							"#FIELD_NAME#" => htmlspecialcharsbx($arFields["FIELD_NAME"]),
							"#ENTITY_ID#" => htmlspecialcharsbx($arFields["ENTITY_ID"]),
						]),
					]];
					$e = new CAdminException($aMsg);
					$APPLICATION->ThrowException($e);
				}
			}

			if ($result)
			{
				if ($ID = $DB->Add("b_user_field", $arFields, ["SETTINGS"], '', true))
				{
					$arLabels = [
						"EDIT_FORM_LABEL",
						"LIST_COLUMN_LABEL",
						"LIST_FILTER_LABEL",
						"ERROR_MESSAGE",
						"HELP_MESSAGE",
					];
					$arLangs = [];
					foreach ($arLabels as $label)
					{
						if (isset($arFields[$label]) && is_array($arFields[$label]))
						{
							foreach ($arFields[$label] as $lang => $value)
							{
								$arLangs[mb_strtolower($lang)][$label] = $value;
							}
						}
					}

					foreach ($arLangs as $lang => $arLangFields)
					{
						$arLangFields["USER_FIELD_ID"] = $ID;
						$arLangFields["LANGUAGE_ID"] = $lang;
						$arInsert = $DB->PrepareInsert("b_user_field_lang", $arLangFields);
						$DB->Query(
							"INSERT INTO b_user_field_lang (" . $arInsert[0] . ") VALUES (" . $arInsert[1] . ")"
						);
					}

					static::cleanCache($entityId);
				}
				else
				{
					$result = false;
				}
			}
		}
		finally
		{
			$connection->unlock($lockName);
		}

		if (!$result)
		{
			return false;
		}

		// post event
		$arFields['ID'] = $ID;

		foreach (GetModuleEvents("main", "OnAfterUserTypeAdd", true) as $arEvent)
		{
			ExecuteModuleEventEx($arEvent, [$arFields]);
		}

		return $ID;
	}

	/**
	 * Function to modify metadata of a user property.
	 *
	 * <p>It should be noted that for the sake of faster development, it was decided not to implement
	 * the same flexibility as in infoblocks (we will do without alters and other things for now).</p>
	 * <p>First, the instance method CheckFields is called (i.e., $this->CheckFields($arFields) ).</p>
	 * <p>After that, the metadata is saved in the database.</p>
	 * <p>Array arFields (only what can be changed):</p>
	 * <ul>
	 * <li>SORT - sort order
	 * <li>MANDATORY - mandatory value input flag Y/N
	 * <li>SHOW_FILTER - flag to show in the list filter Y/N
	 * <li>SHOW_IN_LIST - flag to show in the list Y/N
	 * <li>EDIT_IN_LIST - allow editing the field in admin forms or not Y/N
	 * <li>IS_SEARCHABLE - search flag Y/N
	 * <li>SETTINGS - array with property settings dependent on the property type. They are "cleaned" through the type handler PrepareSettings.
	 * <li>EDIT_FORM_LABEL - array of language messages in the form array("ru"=>"привет", "en"=>"hello")
	 * <li>LIST_COLUMN_LABEL
	 * <li>LIST_FILTER_LABEL
	 * <li>ERROR_MESSAGE
	 * <li>HELP_MESSAGE
	 * </ul>
	 * <p>In case of an error, catch the application exception!</p>
	 * @param integer $ID Property identifier
	 * @param array $arFields New property metadata
	 * @return boolean - true if the update is successful, false otherwise.
	 */
	public function Update($ID, $arFields)
	{
		global $DB, $USER_FIELD_MANAGER, $APPLICATION;

		$ID = intval($ID);

		$entityId = $arFields["ENTITY_ID"] ?? null;

		unset($arFields["ENTITY_ID"]);
		unset($arFields["FIELD_NAME"]);
		unset($arFields["USER_TYPE_ID"]);
		unset($arFields["MULTIPLE"]);

		if (!$this->CheckFields($ID, $arFields))
		{
			return false;
		}

		if (array_key_exists("SETTINGS", $arFields))
		{
			$arFields["SETTINGS"] = serialize($USER_FIELD_MANAGER->PrepareSettings($ID, $arFields));
		}
		if (array_key_exists("MANDATORY", $arFields) && $arFields["MANDATORY"] !== "Y")
		{
			$arFields["MANDATORY"] = "N";
		}
		if (array_key_exists("SHOW_FILTER", $arFields))
		{
			$arFields["SHOW_FILTER"] = mb_substr($arFields["SHOW_FILTER"], 0, 1);
			if (mb_strpos("NIES", $arFields["SHOW_FILTER"]) === false)
			{
				$arFields["SHOW_FILTER"] = "N";
			}
		}
		if (array_key_exists("SHOW_IN_LIST", $arFields) && $arFields["SHOW_IN_LIST"] !== "N")
		{
			$arFields["SHOW_IN_LIST"] = "Y";
		}
		if (array_key_exists("EDIT_IN_LIST", $arFields) && $arFields["EDIT_IN_LIST"] !== "N")
		{
			$arFields["EDIT_IN_LIST"] = "Y";
		}
		if (array_key_exists("IS_SEARCHABLE", $arFields) && $arFields["IS_SEARCHABLE"] !== "Y")
		{
			$arFields["IS_SEARCHABLE"] = "N";
		}

		// events
		foreach (GetModuleEvents("main", "OnBeforeUserTypeUpdate", true) as $arEvent)
		{
			if (ExecuteModuleEventEx($arEvent, [&$arFields, $ID]) === false)
			{
				if ($APPLICATION->GetException())
				{
					return false;
				}

				$aMsg = [];
				$aMsg[] = [
					"id" => "FIELD_NAME",
					"text" => GetMessage("USER_TYPE_UPDATE_ERROR", [
						"#FIELD_NAME#" => htmlspecialcharsbx($arFields["FIELD_NAME"]),
						"#ENTITY_ID#" => htmlspecialcharsbx($arFields["ENTITY_ID"]),
					]),
				];

				$e = new CAdminException($aMsg);
				$APPLICATION->ThrowException($e);

				return false;
			}
		}

		if (is_object($USER_FIELD_MANAGER))
		{
			$USER_FIELD_MANAGER->CleanCache();
		}

		$strUpdate = $DB->PrepareUpdate("b_user_field", $arFields);

		static $arLabels = ["EDIT_FORM_LABEL", "LIST_COLUMN_LABEL", "LIST_FILTER_LABEL", "ERROR_MESSAGE", "HELP_MESSAGE"];
		$arLangs = [];
		foreach ($arLabels as $label)
		{
			if (isset($arFields[$label]) && is_array($arFields[$label]))
			{
				foreach ($arFields[$label] as $lang => $value)
				{
					$arLangs[mb_strtolower($lang)][$label] = $value;
				}
			}
		}

		if ($strUpdate <> "" || !empty($arLangs))
		{
			if ($entityId === null)
			{
				$rsUserField = CUserTypeEntity::GetList([], ["ID" => $ID]);
				if ($usersField = $rsUserField->Fetch())
				{
					$entityId = $usersField["ENTITY_ID"];
				}
			}

			if ($strUpdate <> "")
			{
				$strSql = "UPDATE b_user_field SET " . $strUpdate . " WHERE ID = " . $ID;
				if (array_key_exists("SETTINGS", $arFields))
				{
					$arBinds = ["SETTINGS" => $arFields["SETTINGS"]];
				}
				else
				{
					$arBinds = [];
				}
				$DB->QueryBind($strSql, $arBinds);
			}

			if (!empty($arLangs))
			{
				$DB->StartTransaction();

				$DB->Query("DELETE FROM b_user_field_lang WHERE USER_FIELD_ID = " . $ID);

				foreach ($arLangs as $lang => $arLangFields)
				{
					$arLangFields["USER_FIELD_ID"] = $ID;
					$arLangFields["LANGUAGE_ID"] = $lang;
					$arInsert = $DB->PrepareInsert("b_user_field_lang", $arLangFields);
					$DB->Query("INSERT INTO b_user_field_lang (" . $arInsert[0] . ") VALUES (" . $arInsert[1] . ")");
				}

				$DB->Commit();
			}

			static::cleanCache(strtolower($entityId ?? ''));

			foreach (GetModuleEvents("main", "OnAfterUserTypeUpdate", true) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, [$arFields, $ID]);
			}
		}

		return true;
	}

	/**
	 * Function to delete a user property and all its values.
	 *
	 * <p>First, the property metadata is deleted.</p>
	 * <p>Then, all values of multiple properties are deleted from the table of the form <b>b_utm_[ENTITY_ID]</b>.</p>
	 * <p>After that, the column is dropped from the table of the form <b>b_uts_[ENTITY_ID]</b>.</p>
	 * @param integer $ID Property identifier
	 * @return CDBResult | false - result of the last query executed by the function.
	 */
	public function Delete($ID)
	{
		global $DB, $USER_FIELD_MANAGER, $APPLICATION;

		$ID = intval($ID);

		$rs = $this->GetList([], ["ID" => $ID]);
		if ($arField = $rs->Fetch())
		{
			/**
			 * events
			 * PROVIDE_STORAGE - use own uf subsystem to store data (uts/utm tables)
			 */
			$commonEventResult = ['PROVIDE_STORAGE' => true];

			foreach (GetModuleEvents("main", "OnBeforeUserTypeDelete", true) as $arEvent)
			{
				$eventResult = ExecuteModuleEventEx($arEvent, [&$arField]);

				if ($eventResult === false)
				{
					if ($APPLICATION->GetException())
					{
						return false;
					}

					$aMsg = [];
					$aMsg[] = [
						"id" => "FIELD_NAME",
						"text" => GetMessage("USER_TYPE_DELETE_ERROR", [
							"#FIELD_NAME#" => htmlspecialcharsbx($arField["FIELD_NAME"]),
							"#ENTITY_ID#" => htmlspecialcharsbx($arField["ENTITY_ID"]),
						]),
					];

					$e = new CAdminException($aMsg);
					$APPLICATION->ThrowException($e);

					return false;
				}
				elseif (is_array($eventResult))
				{
					$commonEventResult = array_merge($commonEventResult, $eventResult);
				}
			}

			$entityId = strtolower($arField["ENTITY_ID"]);

			$arType = $USER_FIELD_MANAGER->GetUserType($arField["USER_TYPE_ID"]);
			if ($arType)
			{
				$arField['USER_TYPE'] = $arType;
				if (UserFieldHelper::hasValuesDeleteHandler($arField) && $commonEventResult['PROVIDE_STORAGE'])
				{
					$cleanupResult = UserFieldHelper::cleanupUserFieldValuesBeforeDelete(
						$arField,
						static::getStoredValues($arField, $entityId),
					);
					if (!$cleanupResult->isSuccess())
					{
						$APPLICATION->ThrowException(
							$cleanupResult->getError()?->getMessage() ?? 'Could not delete user field values.',
						);

						return false;
					}
				}

				$fieldCleanupResult = UserFieldHelper::cleanupUserFieldDefinitionBeforeDelete($arField);
				if (!$fieldCleanupResult->isSuccess())
				{
					$APPLICATION->ThrowException(
						$fieldCleanupResult->getError()?->getMessage() ?? 'Could not delete user field.',
					);

					return false;
				}
			}

			$rs = $DB->Query("DELETE FROM b_user_field_lang WHERE USER_FIELD_ID = " . $ID);
			if ($rs)
			{
				$rs = $DB->Query("DELETE FROM b_user_field WHERE ID = " . $ID);
			}

			static::cleanCache($entityId);

			foreach (GetModuleEvents("main", "OnAfterUserTypeDelete", true) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, [$arField, $ID]);
			}

			if ($rs && $commonEventResult['PROVIDE_STORAGE'])
			{
				// only if we store values
				$DB->Query("DELETE FROM b_utm_" . $entityId . " WHERE FIELD_ID = '" . $ID . "'");

				// delayed column drop
				$callback = new Callback([CUserTypeEntity::class, 'syncColumnsAgent'], [$arField['ENTITY_ID']]);

				CTimeZone::Disable();
				CAgent::AddAgent(
					$callback,
					'main',
					'N',
					1,
					'',
					'Y',
					ConvertTimeStamp(time() + 30, 'FULL'),
					100,
					false,
					false
				);
				CTimeZone::Enable();
			}
		}

		return $rs;
	}

	/**
	 * Function to delete ALL user properties of an entity.
	 *
	 * <p>First, the property metadata is deleted.</p>
	 * <p>Can be called, for example, when deleting an infoblock.</p>
	 * <p>Then, the tables of the form <b>b_utm_[ENTITY_ID]</b> and <b>b_uts_[ENTITY_ID]</b> are dropped.</p>
	 * @param string $entity_id Entity identifier
	 * @return CDBResult - result of the last query executed by the function.
	 */
	public function DropEntity($entity_id)
	{
		global $DB, $USER_FIELD_MANAGER;

		$entity_id = preg_replace("/[^0-9A-Z_]+/", "", $entity_id);

		$rs = true;
		$rsFields = $this->GetList([], ["ENTITY_ID" => $entity_id]);
		while ($arField = $rsFields->Fetch())
		{
			$arType = $USER_FIELD_MANAGER->GetUserType($arField["USER_TYPE_ID"]);
			if (
				$arType
				&& UserFieldHelper::hasDeleteLifecycle(['USER_TYPE' => $arType])
			)
			{
				if ($this->Delete($arField["ID"]) === false)
				{
					return false;
				}
			}
		}

		$rsFields = $this->GetList([], ["ENTITY_ID" => $entity_id]);
		while ($arField = $rsFields->Fetch())
		{
			$DB->Query("DELETE FROM b_user_field_lang WHERE USER_FIELD_ID = " . $arField["ID"]);
			$rs = $DB->Query("DELETE FROM b_user_field WHERE ID = " . $arField["ID"]);

			foreach (GetModuleEvents("main", "OnAfterUserTypeDelete", true) as $arEvent)
			{
				ExecuteModuleEventEx($arEvent, [$arField, $arField["ID"]]);
			}
		}

		$entityId = strtolower($entity_id);

		static::cleanCache($entityId);

		$DB->Query("DROP TABLE IF EXISTS b_uts_" . $entityId);
		$DB->Query("DROP TABLE IF EXISTS b_utm_" . $entityId);

		return $rs;
	}

	private static function getStoredValues(array $field, string $entityId): iterable
	{
		$connection = Application::getConnection();
		if ($field['MULTIPLE'] === 'Y')
		{
			$query = new SqlExpression(
				'SELECT ?# AS ?# FROM ?# WHERE ?# = ?i',
				static::getMultipleValueColumn($field['USER_TYPE']['BASE_TYPE']),
				'VALUE',
				'b_utm_' . $entityId,
				'FIELD_ID',
				(int)$field['ID'],
			);
		}
		else
		{
			$query = new SqlExpression(
				'SELECT ?# AS ?# FROM ?#',
				$field['FIELD_NAME'],
				'VALUE',
				'b_uts_' . $entityId,
			);
		}

		$queryResult = $connection->query($query->compile());
		while ($row = $queryResult->fetch())
		{
			yield $row['VALUE'];
		}
	}

	private static function getMultipleValueColumn(string $baseType): string
	{
		return match ($baseType)
		{
			'int', 'file', 'enum' => 'VALUE_INT',
			'double' => 'VALUE_DOUBLE',
			'datetime' => 'VALUE_DATE',
			default => 'VALUE',
		};
	}

	protected static function cleanCache(string $entityId): void
	{
		global $CACHE_MANAGER, $USER_FIELD_MANAGER;

		if (CACHED_b_user_field !== false)
		{
			$CACHE_MANAGER->CleanDir("b_user_field_{$entityId}");
			$CACHE_MANAGER->CleanDir("b_user_field");
		}
		UserFieldTable::cleanCache();
		UserFieldLangTable::cleanCache();
		$USER_FIELD_MANAGER->CleanCache();
		static::$cache = [];
	}

	/**
	 * Fetch function.
	 *
	 * <p>Deserializes the SETTINGS field.</p>
	 * @return array Returns false in case of the last record in the selection.
	 */
	function Fetch()
	{
		$res = parent::Fetch();
		if ($res && $res["SETTINGS"] <> '')
		{
			$res["SETTINGS"] = unserialize($res["SETTINGS"], ['allowed_classes' => false]);
		}
		return $res;
	}

	public static function syncColumnsAgent(string $entityId): ?Callback
	{
		$entityId = strtolower($entityId);
		$connection = Application::getConnection();
		$lockName = 'uf_sync_' . $entityId;

		if (!$connection->lock($lockName, -1))
		{
			throw new SystemException('Could not acquire user field schema lock.');
		}

		try
		{
			static::syncColumns($entityId);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		// one time agent
		return null;
	}

	/**
	 * Requires the uf_sync_<entityId> lock to be held by the caller.
	 */
	protected static function syncColumns(string $entityId): void
	{
		global $DB;

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);

		try
		{
			$table = 'b_uts_' . $entityId;
			if (!Application::getConnection()->isTableExists($table))
			{
				return;
			}

			$fields = [];
			$fieldsResult = UserFieldTable::getList([
				'select' => ['FIELD_NAME'],
				'filter' => ['=ENTITY_ID' => strtoupper($entityId)],
			]);
			while ($field = $fieldsResult->fetch())
			{
				$fields[$field["FIELD_NAME"]] = 1;
			}

			$columns = array_keys($DB->GetTableFields($table, false));

			$drops = [];
			foreach ($columns as $column)
			{
				if (str_starts_with($column, 'UF_') && !isset($fields[$column]))
				{
					$drops[] = 'DROP ' . $column;
				}
			}

			if (!empty($drops))
			{
				$DB->DDL('ALTER TABLE ' . $table . ' '. implode(', ', $drops));
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}
}

class CUserTypeEntity extends CAllUserTypeEntity
{
}
