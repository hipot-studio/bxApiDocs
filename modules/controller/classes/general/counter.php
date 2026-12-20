<?php
IncludeModuleLangFile(__FILE__);

class CControllerCounter
{
	public static function GetTypeArray()
	{
		return [
			'I' => GetMessage('CTRL_COUNTER_TYPE_INT'),
			'F' => GetMessage('CTRL_COUNTER_TYPE_FLOAT'),
			'S' => GetMessage('CTRL_COUNTER_TYPE_STRING'),
			'D' => GetMessage('CTRL_COUNTER_TYPE_DATETIME'),
			'E' => GetMessage('CTRL_COUNTER_TYPE_EMPTY'),
		];
	}

	public static function GetTypeColumn($TYPE)
	{
		return match ($TYPE)
		{
			'I' => 'VALUE_INT',
			'F' => 'VALUE_FLOAT',
			'D' => 'VALUE_DATE',
			'S' => 'VALUE_STRING',
			'E' => '',
			default => 'VALUE_STRING'
		};
	}

	public static function GetTypeUserType($TYPE)
	{
		return match ($TYPE)
		{
			'I' => 'int',
			'F' => 'float',
			'D' => 'datetime',
			'S' => 'string',
			'E' => '',
			default => 'string'
		};
	}

	public static function CheckFields(&$arFields, $ID = false)
	{
		global $APPLICATION;
		$arMsg = [];

		if ($ID > 0)
		{
			unset($arFields['ID']);
		}

		if (($ID === false || array_key_exists('NAME', $arFields)) && $arFields['NAME'] == '')
		{
			$arMsg[] = ['id' => 'NAME', 'text' => GetMessage('CTRL_COUNTER_ERR_NAME')];
		}

		if (($ID === false || array_key_exists('COUNTER_TYPE', $arFields)) && !array_key_exists($arFields['COUNTER_TYPE'], CControllerCounter::GetTypeArray()))
		{
			$arFields['COUNTER_TYPE'] = 'I';
		}

		if (array_key_exists('COUNTER_FORMAT', $arFields) && !array_key_exists($arFields['COUNTER_FORMAT'], CControllerCounter::GetFormatArray()))
		{
			$arFields['COUNTER_FORMAT'] = false;
		}

		if (!empty($arMsg))
		{
			$e = new CAdminException($arMsg);
			$APPLICATION->ThrowException($e);
			return false;
		}

		return true;
	}

	public static function UpdateGroups($ID, $arGroups)
	{
		global $DB;
		$ID = intval($ID);

		$DB->Query('DELETE FROM b_controller_counter_group WHERE CONTROLLER_COUNTER_ID = ' . $ID);
		if (is_array($arGroups) && !empty($arGroups))
		{
			$DB->Query('
				INSERT INTO b_controller_counter_group
				(CONTROLLER_GROUP_ID, CONTROLLER_COUNTER_ID)
				SELECT ID, ' . $ID . '
				FROM b_controller_group
				WHERE ID in (' . implode(', ', array_map('intval', $arGroups)) . ')
			');
		}
	}

	public static function SetGroupCounters($CONTROLLER_GROUP_ID, $arCounters)
	{
		global $DB;
		$CONTROLLER_GROUP_ID = intval($CONTROLLER_GROUP_ID);

		$DB->Query('DELETE FROM b_controller_counter_group WHERE CONTROLLER_GROUP_ID = ' . $CONTROLLER_GROUP_ID);
		if (is_array($arCounters) && !empty($arCounters))
		{
			$DB->Query('
				INSERT INTO b_controller_counter_group
				(CONTROLLER_GROUP_ID, CONTROLLER_COUNTER_ID)
				SELECT ' . $CONTROLLER_GROUP_ID . ', ID
				FROM b_controller_counter
				WHERE ID in (' . implode(', ', array_map('intval', $arCounters)) . ')
			');
		}
	}

	public static function Add($arFields)
	{
		global $DB, $USER;

		if (!CControllerCounter::CheckFields($arFields))
		{
			return false;
		}

		unset($arFields['TIMESTAMP_X']);
		$arFields['~TIMESTAMP_X'] = CDatabase::CurrentTimeFunction();

		$ID = $DB->Add('b_controller_counter', $arFields);

		if (array_key_exists('CONTROLLER_GROUP_ID', $arFields))
		{
			CControllerCounter::UpdateGroups($ID, $arFields['CONTROLLER_GROUP_ID']);
		}

		$rsCounter = $DB->Query('select * from b_controller_counter where ID = ' . $ID);
		$arCounter = $rsCounter->Fetch();
		if ($arCounter)
		{
			$counterHistory = \Bitrix\Controller\CounterHistoryTable::createObject();
			$counterHistory->setCounterId($ID);
			$counterHistory->setTimestampX(new \Bitrix\Main\Type\DateTime());
			$counterHistory->setUserId(is_object($USER) ? $USER->GetID() : 0);
			$counterHistory->setName($arCounter['NAME']);
			$counterHistory->setCommandFrom('');
			$counterHistory->setCommandTo($arCounter['COMMAND_FILE'] ?: $arCounter['COMMAND']);
			$counterHistory->save();
		}

		return $ID;
	}

	public static function Update($ID, $arFields)
	{
		global $DB, $USER;
		$ID = intval($ID);

		if (!CControllerCounter::CheckFields($arFields, $ID))
		{
			return false;
		}

		$counterHistory = null;
		if (
			(array_key_exists('COMMAND', $arFields) && $arFields['COMMAND'])
			|| (array_key_exists('COMMAND_FILE', $arFields) && $arFields['COMMAND_FILE'])
		)
		{
			$rsCounter = $DB->Query('select * from b_controller_counter where ID = ' . $ID);
			$arCounter = $rsCounter->Fetch();
			if (
				$arCounter
				&& (
					$arCounter['COMMAND'] != $arFields['COMMAND']
					|| $arCounter['COMMAND_FILE'] != $arFields['COMMAND_FILE']
				)
			)
			{
				$counterHistory = \Bitrix\Controller\CounterHistoryTable::createObject();
				$counterHistory->setCounterId($ID);
				$counterHistory->setTimestampX(new \Bitrix\Main\Type\DateTime());
				$counterHistory->setUserId(is_object($USER) ? $USER->GetID() : 0);
				$counterHistory->setName($arFields['NAME'] ?? $arCounter['NAME']);
				$counterHistory->setCommandFrom($arCounter['COMMAND_FILE'] ?: $arCounter['COMMAND']);
				$counterHistory->setCommandTo($arFields['COMMAND_FILE'] ?: $arFields['COMMAND']);
			}
		}
		unset($arFields['TIMESTAMP_X']);
		$arFields['~TIMESTAMP_X'] = CDatabase::CurrentTimeFunction();

		$strUpdate = $DB->PrepareUpdate('b_controller_counter', $arFields);
		if ($strUpdate)
		{
			$strSql = 'UPDATE b_controller_counter SET ' . $strUpdate . ' WHERE ID=' . $ID;
			if (!$DB->Query($strSql))
			{
				return false;
			}

			if ($counterHistory)
			{
				$counterHistory->save();
			}
		}

		if (array_key_exists('CONTROLLER_GROUP_ID', $arFields))
		{
			CControllerCounter::UpdateGroups($ID, $arFields['CONTROLLER_GROUP_ID']);
		}

		return true;
	}

	protected static $agentTotalTime = 0;

	public static function DeleteValuesAgent($COUNTER_ID)
	{
		$COUNTER_ID = intval($COUNTER_ID);
		$agentDeleteLimit = intval(\Bitrix\Main\Config\Option::get('controller', 'delete_agent_limit'));
		$agentTimeLimit = intval(\Bitrix\Main\Config\Option::get('controller', 'delete_agent_time'));

		if ($COUNTER_ID <= 0 || $agentDeleteLimit <= 0 || $agentTimeLimit <= 0)
		{
			return '';
		}

		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();
		$sql = $connection->getSqlHelper()->prepareDeleteLimit(
			'b_controller_counter_value',
			['CONTROLLER_MEMBER_ID', 'CONTROLLER_COUNTER_ID'],
			'CONTROLLER_COUNTER_ID = ' . $COUNTER_ID,
			[],
			$agentDeleteLimit
		);

		while (static::$agentTotalTime < $agentTimeLimit)
		{
			$stime = microtime(true);
			$connection->queryExecute($sql);
			$etime = microtime(true);
			static::$agentTotalTime += $etime - $stime;
			if ($connection->getAffectedRowsCount() <= 0)
			{
				return '';
			}
		}

		return 'CControllerCounter::DeleteValuesAgent(' . $COUNTER_ID . ');';
	}

	public static function Delete($ID)
	{
		global $DB, $USER;
		$ID = intval($ID);

		$rsCounter = $DB->Query('select * from b_controller_counter where ID = ' . $ID);
		$arCounter = $rsCounter->Fetch();
		if ($arCounter)
		{
			$counterHistory = \Bitrix\Controller\CounterHistoryTable::createObject();
			$counterHistory->setCounterId($ID);
			$counterHistory->setTimestampX(new \Bitrix\Main\Type\DateTime());
			$counterHistory->setUserId(is_object($USER) ? $USER->GetID() : 0);
			$counterHistory->setName($arCounter['NAME']);
			$counterHistory->setCommandFrom($arCounter['COMMAND_FILE'] ?: $arCounter['COMMAND']);
			$counterHistory->setCommandTo('');
			$counterHistory->save();
		}

		$DB->Query('DELETE FROM b_controller_counter_group WHERE CONTROLLER_COUNTER_ID = ' . $ID);
		$DB->Query('DELETE FROM b_controller_counter WHERE ID = ' . $ID);

		CAgent::AddAgent('CControllerCounter::DeleteValuesAgent(' . $ID . ');', 'controller', 'N', 60);

		return true;
	}

	public static function GetList($arOrder=false, $arFilter=false)
	{
		global $DB;

		if (!is_array($arOrder))
		{
			$arOrder = [];
		}

		$arQueryOrder = [];
		foreach ($arOrder as $strColumn => $strDirection)
		{
			$strColumn = mb_strtoupper($strColumn);
			$strDirection = mb_strtoupper($strDirection) === 'ASC' ? 'ASC' : 'DESC';
			switch ($strColumn)
			{
				case 'ID':
				case 'NAME':
					$arSelect[] = $strColumn;
					$arQueryOrder[$strColumn] = $strColumn . ' ' . $strDirection;
					break;
			}
		}

		$obQueryWhere = new CSQLWhere;
		$arFields = [
			'ID' => [
				'TABLE_ALIAS' => 'cc',
				'FIELD_NAME' => 'cc.ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => false,
			],
			'COUNTER_TYPE' => [
				'TABLE_ALIAS' => 'cc',
				'FIELD_NAME' => 'cc.COUNTER_TYPE',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
			'CONTROLLER_GROUP_ID' => [
				'TABLE_ALIAS' => 'ccg',
				'FIELD_NAME' => 'ccg.CONTROLLER_GROUP_ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => 'INNER JOIN b_controller_counter_group ccg ON ccg.CONTROLLER_COUNTER_ID = cc.ID',
				'LEFT_JOIN' => 'LEFT JOIN b_controller_counter_group ccg ON ccg.CONTROLLER_COUNTER_ID = cc.ID',
			],
		];
		$obQueryWhere->SetFields($arFields);

		if (!is_array($arFilter))
		{
			$arFilter = [];
		}
		$strQueryWhere = $obQueryWhere->GetQuery($arFilter);

		$bDistinct = $obQueryWhere->bDistinctReqired;

		$strSql = '
			SELECT ' . ($bDistinct ? 'DISTINCT' : '') . '
				cc.*
				,' . $DB->DateToCharFunction('cc.TIMESTAMP_X') . ' TIMESTAMP_X
			FROM
				b_controller_counter cc
			' . $obQueryWhere->GetJoins() . '
		';

		if ($strQueryWhere)
		{
			$strSql .= '
				WHERE
				' . $strQueryWhere . '
			';
		}

		if ($arQueryOrder)
		{
			$strSql .= '
				ORDER BY
				' . implode(', ', $arQueryOrder) . '
			';
		}

		return $DB->Query($strSql);
	}

	public static function GetArrayByID($ID)
	{
		global $DB;
		$ID = intval($ID);

		$rs = CControllerCounter::GetList([], ['=ID' => $ID]);
		$ar = $rs->Fetch();
		if (is_array($ar))
		{
			//GetCounterGroups
			$ar['CONTROLLER_GROUP_ID'] = [];
			$rs = $DB->Query('SELECT CONTROLLER_GROUP_ID FROM b_controller_counter_group WHERE CONTROLLER_COUNTER_ID = ' . $ID);
			while ($a = $rs->Fetch())
			{
				$ar['CONTROLLER_GROUP_ID'][$a['CONTROLLER_GROUP_ID']] = $a['CONTROLLER_GROUP_ID'];
			}
		}
		return $ar;
	}

	public static function GetMemberCounters($CONTROLLER_MEMBER_ID)
	{
		global $DB;
		$CONTROLLER_MEMBER_ID = intval($CONTROLLER_MEMBER_ID);

		$rs = $DB->Query('
			SELECT
				cc.*
			FROM
				b_controller_member cm
				INNER JOIN b_controller_counter_group ccg ON ccg.CONTROLLER_GROUP_ID = cm.CONTROLLER_GROUP_ID
				INNER JOIN b_controller_counter cc ON cc.ID = ccg.CONTROLLER_COUNTER_ID
			WHERE
				cm.ID = ' . $CONTROLLER_MEMBER_ID . '
			ORDER BY
				cc.NAME
		');

		return $rs;
	}

	public static function UpdateMemberValues($CONTROLLER_MEMBER_ID, $arValues, $preserve = false)
	{
		CTimeZone::Disable();

		$CONTROLLER_MEMBER_ID = intval($CONTROLLER_MEMBER_ID);

		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();
		$sqlHelper = $connection->getSqlHelper();

		$res = $connection->query('
			SELECT
				cc.ID as CONTROLLER_COUNTER_ID
			FROM
				b_controller_member cm
				INNER JOIN b_controller_counter_group ccg ON ccg.CONTROLLER_GROUP_ID = cm.CONTROLLER_GROUP_ID
				INNER JOIN b_controller_counter cc ON cc.ID = ccg.CONTROLLER_COUNTER_ID
			WHERE
				cm.ID = ' . $CONTROLLER_MEMBER_ID . '
				and cc.COUNTER_TYPE <> \'E\'
		');
		$memberCounters = [];
		while ($ar = $res->fetch())
		{
			$CONTROLLER_COUNTER_ID = intval($ar['CONTROLLER_COUNTER_ID']);
			$memberCounters[$CONTROLLER_COUNTER_ID] = true;
		}

		$res = $connection->query('
			SELECT *
			FROM b_controller_counter_value
			WHERE CONTROLLER_MEMBER_ID = ' . $CONTROLLER_MEMBER_ID . '
			ORDER BY CONTROLLER_COUNTER_ID
		');
		$memberCounterValues = [];
		while ($ar = $res->fetch())
		{
			$CONTROLLER_COUNTER_ID = intval($ar['CONTROLLER_COUNTER_ID']);
			// D7 fetch converts a datetime column into Type\DateTime; normalize it back to the
			// canonical string used on the new-values side so the change-detection stays correct.
			$dbValueDate = $ar['VALUE_DATE'];
			if ($dbValueDate instanceof \Bitrix\Main\Type\Date)
			{
				$dbValueDate = $dbValueDate->format('Y-m-d H:i:s');
			}
			$memberCounterValues[$CONTROLLER_COUNTER_ID] = [
				'VALUE_INT' => intval($ar['VALUE_INT']),
				'VALUE_FLOAT' => roundDB($ar['VALUE_FLOAT']),
				'VALUE_DATE' => $dbValueDate,
				'VALUE_STRING' => $ar['VALUE_STRING'],
			];
		}

		$insertRows = [];
		$counters = array_keys($arValues);
		sort($counters);
		foreach ($counters as $CONTROLLER_COUNTER_ID)
		{
			$value = $arValues[$CONTROLLER_COUNTER_ID];
			$CONTROLLER_COUNTER_ID = intval($CONTROLLER_COUNTER_ID);
			if ($CONTROLLER_COUNTER_ID > 0)
			{
				$valueDate = null;
				if (isset($arValues['DATE_FORMAT']) && CheckDateTime($value, $arValues['DATE_FORMAT']))
				{
					$valueDate = \Bitrix\Main\Type\DateTime::tryParse($value, \Bitrix\Main\Type\Date::convertFormatToPhp($arValues['DATE_FORMAT']));
				}
				elseif (CheckDateTime($value, 'YYYY-MM-DD HH:MI:SS'))
				{
					$valueDate = \Bitrix\Main\Type\DateTime::tryParse($value, \Bitrix\Main\Type\Date::convertFormatToPhp('YYYY-MM-DD HH:MI:SS'));
				}

				$newValues = [
					'VALUE_INT' => intval($value),
					'VALUE_FLOAT' => roundDB($value),
					'VALUE_DATE' => $valueDate?->format('Y-m-d H:i:s'),
					'VALUE_STRING' => mb_substr($value, 0, 255),
				];

				if (isset($memberCounters[$CONTROLLER_COUNTER_ID]))
				{
					if (!isset($memberCounterValues[$CONTROLLER_COUNTER_ID]) || $newValues !== $memberCounterValues[$CONTROLLER_COUNTER_ID])
					{
						$insertRows[$CONTROLLER_COUNTER_ID] = [
							'CONTROLLER_MEMBER_ID' => $CONTROLLER_MEMBER_ID,
							'CONTROLLER_COUNTER_ID' => $CONTROLLER_COUNTER_ID,
							'VALUE_INT' => $newValues['VALUE_INT'],
							'VALUE_FLOAT' => $newValues['VALUE_FLOAT'],
							'VALUE_DATE' => $valueDate,
							'VALUE_STRING' => $newValues['VALUE_STRING'],
						];
					}
					unset($memberCounterValues[$CONTROLLER_COUNTER_ID]);
				}
			}
		}

		if (!$preserve && $memberCounterValues)
		{
			$connection->queryExecute('
				DELETE FROM b_controller_counter_value
				WHERE CONTROLLER_MEMBER_ID = ' . $CONTROLLER_MEMBER_ID . '
				AND CONTROLLER_COUNTER_ID IN (' . implode(',', array_keys($memberCounterValues)) . ')
			');
		}

		if ($insertRows)
		{
			$mergeQueries = $sqlHelper->prepareMergeMultiple(
				'b_controller_counter_value',
				['CONTROLLER_MEMBER_ID', 'CONTROLLER_COUNTER_ID'],
				array_values($insertRows)
			);
			foreach ($mergeQueries as $mergeQuery)
			{
				$connection->queryExecute($mergeQuery);
			}
		}

		CTimeZone::Enable();

		return true;
	}

	public static function GetFormatArray()
	{
		return [
			'' => GetMessage('CTRL_COUNTER_FORMAT_NONE'),
			'F' => GetMessage('CTRL_COUNTER_TYPE_FILE_SIZE'),
		];
	}

	public static function FormatValue($value, $format)
	{
		return match ($format)
		{
			'F' => CFile::FormatSize($value),
			'E' => GetMessage('CTRL_COUNTER_EMPTY'),
			default => $value
		};
	}

	public static function GetHistory($arFilter)
	{
		global $DB;

		$obQueryWhere = new CSQLWhere;
		$arFields = [
			'ID' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => false,
			],
			'COUNTER_ID' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.COUNTER_ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => false,
			],
			'NAME' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.NAME',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
			'COMMAND_FROM' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.COMMAND_FROM',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
			'COMMAND_TO' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.COMMAND_TO',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
		];
		$obQueryWhere->SetFields($arFields);

		if (!is_array($arFilter))
		{
			$arFilter = [];
		}
		$strQueryWhere = $obQueryWhere->GetQuery($arFilter);

		$strSql = '
			SELECT h.*
				,' . $DB->DateToCharFunction('h.TIMESTAMP_X', 'FULL') . ' TIMESTAMP_X
				,' . $DB->Concat("'('", 'U.LOGIN', "') '", 'U.NAME', "' '", 'U.LAST_NAME') . ' USER_ID_USER
			FROM b_controller_counter_history h
			LEFT JOIN b_user U ON U.ID = h.USER_ID
		';

		if ($strQueryWhere)
		{
			$strSql .= '
				WHERE
				' . $strQueryWhere . '
			';
		}

		$strSql .= '
			ORDER BY h.ID DESC
		';

		return $DB->Query($strSql);
	}

	public static function GetMemberValues($CONTROLLER_MEMBER_ID)
	{
		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();

		$result = $connection->query('
			SELECT
				cc.ID
				,cc.NAME
				,cc.COUNTER_TYPE
				,cc.COUNTER_FORMAT
				,ccv.VALUE_INT
				,ccv.VALUE_FLOAT
				,ccv.VALUE_DATE
				,ccv.VALUE_STRING
			FROM
				b_controller_member cm
				INNER JOIN b_controller_counter_group ccg ON ccg.CONTROLLER_GROUP_ID = cm.CONTROLLER_GROUP_ID
				INNER JOIN b_controller_counter cc ON cc.ID = ccg.CONTROLLER_COUNTER_ID
				LEFT JOIN b_controller_counter_value ccv ON ccv.CONTROLLER_MEMBER_ID = cm.ID AND ccv.CONTROLLER_COUNTER_ID = cc.ID
			WHERE
				cm.ID = ' . intval($CONTROLLER_MEMBER_ID) . '
			ORDER BY
				cc.NAME
		');

		return new CControllerCounterResult($result);
	}

	public static function checkCommandSyntax($command)
	{
		if (!$command)
		{
			return 'empty command';
		}

		if (!function_exists('token_get_all'))
		{
			return '';
		}

		$tokens = token_get_all('<?php ' . $command);
		$line = 1;
		$curly_braces_balance = 0;
		foreach ($tokens as $i => $token)
		{
			if (is_array($token))
			{
				if (
					($token[0] === T_OPEN_TAG || $token[0] === T_OPEN_TAG_WITH_ECHO)
					&& $i > 0
				)
				{
					return 'line: ' . $line . ' error: open tag usage is not allowed.';
				}
				elseif ($token[0] === T_CLOSE_TAG)
				{
					return 'line: ' . $line . ' error: close tag usage is not allowed.';
				}
				elseif ($token[0] === T_WHITESPACE)
				{
					$p = 0;
					while (($p = strpos($token[1], "\n", $p)) !== false)
					{
						$line++;
						$p++;
					}
				}
			}
			elseif ($token === '{')
			{
				$curly_braces_balance++;
			}
			elseif ($token === '}')
			{
				$curly_braces_balance--;
				if ($curly_braces_balance < 0)
				{
					return 'line: ' . $line . ' error: unexpected token "}".';
				}
			}
		}

		$strCommand = "if (false) {\n";
		$strCommand .= '  ' . $command . "\n";
		$strCommand .= "}\n";
		$strCommand .= "return true;\n";

		$check = null;
		try
		{
			$check = @eval($strCommand);
		}
		catch (Throwable $e)
		{
			$check = 'line: ' . ($e->getLine() - 1) . ' error: ' . $e->getMessage() . '.';
		}

		if ($check !== true)
		{
			return $check;
		}

		return '';
	}
}
