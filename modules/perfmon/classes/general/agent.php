<?php

class CPerfomanceAgent
{
	public static function GetList($arOrder, $arFilter, $bGroup, $arNavStartParams, $arSelect)
	{
		global $DB;

		if (!is_array($arSelect))
		{
			$arSelect = [];
		}
		if (count($arSelect) < 1)
		{
			$arSelect = [
				'ID',
			];
		}

		if (!is_array($arOrder))
		{
			$arOrder = [];
		}
		if (count($arOrder) < 1)
		{
			$arOrder = [
				'HIT_ID' => 'DESC',
				'ID' => 'ASC',
			];
		}

		$arQueryOrder = [];
		foreach ($arOrder as $strColumn => $strDirection)
		{
			$strColumn = mb_strtoupper($strColumn);
			if (preg_match('/^(MIN|MAX|AVG|SUM)_(.*)$/', $strColumn, $arMatch))
			{
				$strGroupFunc = $arMatch[1];
				$strColumn = $arMatch[2];
			}
			else
			{
				$strGroupFunc = '';
			}

			$strDirection = mb_strtoupper($strDirection) === 'ASC' ? 'ASC' : 'DESC';
			switch ($strColumn)
			{
			case 'ID':
			case 'HIT_ID':
			case 'MAIN_AGENT_ID':
			case 'AGENT_NAME':
			case 'MODULE_ID':
			case 'SUCCESS':
			case 'DATE_LOG':
				if ($strGroupFunc === '')
				{
					$arSelect[] = $strColumn;
					$arQueryOrder[$strColumn] = $strColumn . ' ' . $strDirection;
				}
				break;
			case 'DURATION':
			case 'QUERIES':
			case 'QUERIES_TIME':
				if ($strGroupFunc === '')
				{
					if (!$bGroup)
					{
						$arSelect[] = $strColumn;
						$arQueryOrder[$strColumn] = $strColumn . ' ' . $strDirection;
					}
				}
				else
				{
					if ($bGroup)
					{
						$arSelect[] = $strColumn;
						$arQueryOrder[$strGroupFunc . '_' . $strColumn] = $strGroupFunc . '_' . $strColumn . ' ' . $strDirection;
					}
				}
				break;
			case 'COUNT':
				if ($bGroup)
				{
					$arSelect[] = $strColumn;
					$arQueryOrder[$strColumn] = $strColumn . ' ' . $strDirection;
				}
				break;
			}
		}

		$arQueryGroup = [];
		$arQuerySelect = [];
		foreach ($arSelect as $strColumn)
		{
			$strColumn = mb_strtoupper($strColumn);
			if (preg_match('/^(MIN|MAX|AVG|SUM)_(.*)$/', $strColumn, $arMatch))
			{
				$strGroupFunc = $arMatch[1];
				$strColumn = $arMatch[2];
			}
			else
			{
				$strGroupFunc = '';
			}

			switch ($strColumn)
			{
			case 'ID':
			case 'HIT_ID':
			case 'MAIN_AGENT_ID':
			case 'AGENT_NAME':
			case 'MODULE_ID':
			case 'SUCCESS':
			case 'DATE_LOG':
				if ($strGroupFunc === '')
				{
					if ($bGroup)
					{
						$arQueryGroup[$strColumn] = 'a.' . $strColumn;
					}
					$arQuerySelect[$strColumn] = 'a.' . $strColumn;
				}
				break;
			case 'DURATION':
			case 'QUERIES':
			case 'QUERIES_TIME':
				if ($strGroupFunc === '')
				{
					if (!$bGroup)
					{
						$arQuerySelect[$strColumn] = 'a.' . $strColumn;
					}
				}
				else
				{
					if ($bGroup)
					{
						$arQuerySelect[$strGroupFunc . '_' . $strColumn] = $strGroupFunc . '(a.' . $strColumn . ') ' . $strGroupFunc . '_' . $strColumn;
					}
				}
				break;
			case 'COUNT':
				if ($strGroupFunc === '' && $bGroup)
				{
					$arQuerySelect[$strColumn] = 'COUNT(a.ID) ' . $strColumn;
				}
				break;
			}
		}

		$obQueryWhere = new CSQLWhere;
		static $arWhereFields = [
			'HIT_ID' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.HIT_ID',
				'FIELD_TYPE' => 'int', //int, double, file, enum, int, string, date, datetime
				'JOIN' => false,
			],
			'MAIN_AGENT_ID' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.MAIN_AGENT_ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => false,
			],
			'ID' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.ID',
				'FIELD_TYPE' => 'int',
				'JOIN' => false,
			],
			'AGENT_NAME' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.AGENT_NAME',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
			'MODULE_ID' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.MODULE_ID',
				'FIELD_TYPE' => 'string',
				'JOIN' => false,
			],
			'DURATION' => [
				'TABLE_ALIAS' => 'a',
				'FIELD_NAME' => 'a.DURATION',
				'FIELD_TYPE' => 'double',
				'JOIN' => false,
			],
			'HIT_SCRIPT_NAME' => [
				'TABLE_ALIAS' => 'h',
				'FIELD_NAME' => 'h.SCRIPT_NAME',
				'FIELD_TYPE' => 'string',
				'JOIN' => 'INNER JOIN b_perf_hit h on h.ID = a.HIT_ID',
			],
		];
		$obQueryWhere->SetFields($arWhereFields);

		if (count($arQuerySelect) < 1)
		{
			$arQuerySelect = ['ID' => 'a.ID'];
		}

		$strQueryWhere = $obQueryWhere->GetQuery($arFilter);
		$strHaving = '';
		if (
			$bGroup
			&& count($arQueryGroup) > 0
			&& array_key_exists('>COUNT', $arFilter)
		)
		{
			$strHaving = 'HAVING COUNT(*) > ' . intval($arFilter['COUNT']);
		}

		if (is_array($arNavStartParams) && isset($arNavStartParams['nTopCount']) && $arNavStartParams['nTopCount'] > 0)
		{
			$strSql = $DB->TopSQL('
				SELECT ' . implode(', ', $arQuerySelect) . '
				FROM b_perf_agent a
				' . $obQueryWhere->GetJoins() . '
				' . ($strQueryWhere ? 'WHERE ' . $strQueryWhere : '') . '
				' . ($bGroup ? 'GROUP BY ' . implode(', ', $arQueryGroup) : '') . '
				' . $strHaving . '
				' . (count($arQueryOrder) ? 'ORDER BY ' . implode(', ', $arQueryOrder) : '') . '
			', $arNavStartParams['nTopCount']);
			$res = $DB->Query($strSql);
		}
		elseif (is_array($arNavStartParams))
		{
			$strSql = "
				SELECT count('x') CNT
				FROM (
					SELECT 1 FROM b_perf_agent a
					" . $obQueryWhere->GetJoins() . '
					' . ($strQueryWhere ? 'WHERE ' . $strQueryWhere : '') . '
					' . ($bGroup ? 'GROUP BY ' . implode(', ', $arQueryGroup) : '') . '
					' . $strHaving . '
				) t
			';
			$res_cnt = $DB->Query($strSql);
			$ar_cnt = $res_cnt->Fetch();

			$strSql = '
				SELECT ' . implode(', ', $arQuerySelect) . '
				FROM b_perf_agent a
				' . $obQueryWhere->GetJoins() . '
				' . ($strQueryWhere ? 'WHERE ' . $strQueryWhere : '') . '
				' . ($bGroup ? 'GROUP BY ' . implode(', ', $arQueryGroup) : '') . '
				' . $strHaving . '
				' . (count($arQueryOrder) ? 'ORDER BY ' . implode(', ', $arQueryOrder) : '') . '
			';
			$res = new CDBResult();
			$res->NavQuery($strSql, $ar_cnt['CNT'], $arNavStartParams);
		}
		else
		{
			$strSql = '
				SELECT ' . implode(', ', $arQuerySelect) . '
				FROM b_perf_agent a
				' . $obQueryWhere->GetJoins() . '
				' . ($strQueryWhere ? 'WHERE ' . $strQueryWhere : '') . '
				' . ($bGroup ? 'GROUP BY ' . implode(', ', $arQueryGroup) : '') . '
				' . $strHaving . '
				' . (count($arQueryOrder) ? 'ORDER BY ' . implode(', ', $arQueryOrder) : '') . '
			';
			$res = $DB->Query($strSql);
		}

		return $res;
	}

	public static function Clear()
	{
		global $DB;
		return $DB->Query('TRUNCATE TABLE b_perf_agent');
	}
}
