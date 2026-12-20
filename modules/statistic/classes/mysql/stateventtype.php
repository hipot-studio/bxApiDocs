<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/stateventtype.php';

class CStatEventType extends CAllStatEventType
{
	public static function GetByID($ID)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$ID = intval($ID);
		$strSql =	'
			SELECT
				E.*,
				' . $DB->DateToCharFunction('E.DATE_ENTER') . '		DATE_ENTER,
				CASE WHEN length(E.NAME)>0 THEN E.NAME
					ELSE ' . $sqlHelper->getConcatFunction("coalesce(E.EVENT1,'')", "' / '", "coalesce(E.EVENT2,'')") . ' END AS EVENT
			FROM
				b_stat_event E
			WHERE
				E.ID = ' . $ID
		;
		$res = $DB->Query($strSql);
		return $res;
	}

	public static function GetList($by = 's_today_counter', $order = 'desc', $arFilter = [], &$is_filtered = false, $LIMIT = false)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$isToday = \Bitrix\Statistic\Helper\DateHelper::sameDay($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT');
		$dayDiff = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT');

		$find_group = $arFilter['GROUP'] ?? '';
		if ($find_group != 'event1' && $find_group != 'event2' && $find_group != 'total')
		{
			$find_group = '';
		}

		$arSqlSearch = [];
		$arSqlSearch_h = [];
		$arSqlSearchTotals = [];
		$strSqlSearch_h = '';
		$filter_period = false;
		$strSqlPeriod = '';
		$strT = '';
		$CURRENCY = '';

		if (is_array($arFilter))
		{
			ResetFilterLogic();
			$date1 = $arFilter['DATE1_PERIOD'] ?? '';
			$date2 = $arFilter['DATE2_PERIOD'] ?? '';
			$date_from = MkDateTime(ConvertDateTime($date1, 'D.M.Y'), 'd.m.Y');
			$date_to = MkDateTime(ConvertDateTime($date2, 'D.M.Y') . ' 23:59', 'd.m.Y H:i');
			$sqlDateFrom = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_from));
			$sqlDateTo = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_to));
			if ($date1 <> '')
			{
				$filter_period = true;
				if ($date2 <> '')
				{
					$strSqlPeriod = 'CASE WHEN D.DATE_STAT<' . $sqlDateFrom . ' THEN 0 WHEN D.DATE_STAT>' . $sqlDateTo . ' THEN 0 ELSE ';
					$strT = ' END';
				}
				else
				{
					$strSqlPeriod = 'CASE WHEN D.DATE_STAT<' . $sqlDateFrom . ' THEN 0 ELSE ';
					$strT = ' END';
				}
			}
			elseif ($date2 <> '')
			{
				$filter_period = true;
				$strSqlPeriod = 'CASE WHEN D.DATE_STAT>' . $sqlDateTo . ' THEN 0 ELSE ';
				$strT = ' END';
			}

			foreach ($arFilter as $key => $val)
			{
				if (is_array($val))
				{
					if (count($val) <= 0)
					{
						continue;
					}
				}
				else
				{
					if ( ((string)$val == '') || ($val === 'NOT_REF') )
					{
						continue;
					}
				}
				$match_value_set = array_key_exists($key . '_EXACT_MATCH', $arFilter);
				$key = strtoupper($key);
				switch ($key)
				{
					case 'ID':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'N' && $match_value_set) ? 'Y' : 'N';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'DATE_ENTER_1':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'E.DATE_ENTER>=' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE_ENTER_2':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'E.DATE_ENTER<' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
					case 'DATE_LAST_1':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'max(D.DATE_LAST)>=' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE_LAST_2':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'max(D.DATE_LAST)<' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
					case 'EVENT1':
					case 'EVENT2':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'COUNTER1':
						$arSqlSearchTotals[] = ['COUNTER', ">='" . intval($val) . "'"];
						break;
					case 'COUNTER2':
						$arSqlSearchTotals[] = ['COUNTER', "<='" . intval($val) . "'"];
						break;
					case 'MONEY1':
						$arSqlSearchTotals[] = ['MONEY', ">='" . roundDB($val) . "'"];
						break;
					case 'MONEY2':
						$arSqlSearchTotals[] = ['MONEY', "<='" . roundDB($val) . "'"];
						break;
					case 'ADV_VISIBLE':
					case 'DIAGRAM_DEFAULT':
						$arSqlSearch[] = ($val == 'Y') ? 'E.' . $key . "='Y'" : 'E.' . $key . "='N'";
						break;
					case 'DESCRIPTION':
					case 'NAME':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'KEEP_DAYS1':
						$arSqlSearch[] = "E.KEEP_DAYS>='" . intval($val) . "'";
						break;
					case 'KEEP_DAYS2':
						$arSqlSearch[] = "E.KEEP_DAYS<='" . intval($val) . "'";
						break;
					case 'DYNAMIC_KEEP_DAYS1':
						$arSqlSearch[] = "E.DYNAMIC_KEEP_DAYS>='" . intval($val) . "'";
						break;
					case 'DYNAMIC_KEEP_DAYS2':
						$arSqlSearch[] = "E.DYNAMIC_KEEP_DAYS<='" . intval($val) . "'";
						break;
					case 'CURRENCY':
						$CURRENCY = $val;
						break;
				}
			}
		}

		$rate = 1;
		$base_currency = GetStatisticBaseCurrency();
		$view_currency = $base_currency;
		if ($base_currency <> '')
		{
			if (CModule::IncludeModule('currency'))
			{
				if ($CURRENCY != $base_currency && $CURRENCY <> '')
				{
					$rate = CCurrencyRates::GetConvertFactor($base_currency, $CURRENCY);
					$view_currency = $CURRENCY;
				}
			}
		}

		if ($by == 's_id' && $find_group == '')
		{
			$strSqlOrder = 'ORDER BY E.ID';
		}
		elseif ($by == 's_date_last')
		{
				$strSqlOrder = 'ORDER BY E_DATE_LAST';
		}
		elseif ($by == 's_date_enter')
		{
				$strSqlOrder = 'ORDER BY DATE_ENTER';
		}
		elseif ($by == 's_today_counter')
		{
			$strSqlOrder = 'ORDER BY TODAY_COUNTER';
		}
		elseif ($by == 's_yesterday_counter')
		{
			$strSqlOrder = 'ORDER BY YESTERDAY_COUNTER';
		}
		elseif ($by == 's_b_yesterday_counter')
		{
			$strSqlOrder = 'ORDER BY B_YESTERDAY_COUNTER';
		}
		elseif ($by == 's_total_counter')
		{
			$strSqlOrder = 'ORDER BY TOTAL_COUNTER';
		}
		elseif ($by == 's_period_counter')
		{
			$strSqlOrder = 'ORDER BY PERIOD_COUNTER';
		}
		elseif ($by == 's_name' && $find_group == '')
		{
		$strSqlOrder = 'ORDER BY E.NAME';
		}
		elseif ($by == 's_event1' && $find_group == '')
		{
		$strSqlOrder = 'ORDER BY E.EVENT1';
		}
		elseif ($by == 's_event1' && $find_group == 'event1')
		{
	$strSqlOrder = 'ORDER BY E.EVENT1';
		}
		elseif ($by == 's_event2' && $find_group == '')
		{
		$strSqlOrder = 'ORDER BY E.EVENT2';
		}
		elseif ($by == 's_event2' && $find_group == 'event2')
		{
	$strSqlOrder = 'ORDER BY E.EVENT2';
		}
		elseif ($by == 's_event12' && $find_group == '')
		{
		$strSqlOrder = 'ORDER BY E.EVENT1, E.EVENT2';
		}
		elseif ($by == 's_chart' && $find_group == '')
		{
		$strSqlOrder = 'ORDER BY E.DIAGRAM_DEFAULT desc, TOTAL_COUNTER ';
		}
		elseif ($by == 's_stat')
		{
				$strSqlOrder = 'ORDER BY TODAY_COUNTER desc, YESTERDAY_COUNTER desc, B_YESTERDAY_COUNTER desc, TOTAL_COUNTER desc, PERIOD_COUNTER';
		}
		else
		{
			$strSqlOrder = 'ORDER BY TODAY_COUNTER desc, YESTERDAY_COUNTER desc, B_YESTERDAY_COUNTER desc, TOTAL_COUNTER desc, PERIOD_COUNTER';
		}

		if ($order != 'asc')
		{
			$strSqlOrder .= ' desc ';
		}

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);
		foreach ($arSqlSearch_h as $sqlWhere)
		{
			$strSqlSearch_h .= ' and (' . $sqlWhere . ') ';
		}

		$limit_sql = 'LIMIT ' . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT'));
		if (intval($LIMIT) > 0)
		{
			$limit_sql = 'LIMIT ' . intval($LIMIT);
		}
		if ($find_group == '') // no grouping selected
		{
			$dayCounterSql = 'sum(coalesce(D.COUNTER,0))';
			$dayMoneySql = 'sum(round(coalesce(D.MONEY,0)*' . $rate . ',2))';
			$baseMoneySql = 'round(coalesce(E.MONEY,0)*' . $rate . ',2)';
			$counterSql = $dayCounterSql . '+coalesce(E.COUNTER,0)';
			$moneySql = $dayMoneySql . '+' . $baseMoneySql;
			// In HAVING PostgreSQL resolves no SELECT alias and MySQL no non-grouped column, so the base
			// counters are wrapped in max(): GROUP BY is the primary key, so they are constant per group.
			$counterSqlHaving = $dayCounterSql . '+max(coalesce(E.COUNTER,0))';
			$moneySqlHaving = $dayMoneySql . '+max(' . $baseMoneySql . ')';
			$totalsFilterSql = self::getTotalsFilterSql($arSqlSearchTotals, $counterSqlHaving, $moneySqlHaving);
			$strSql = "
			SELECT
				E.ID,
				E.EVENT1,
				E.EVENT2,
				E.COUNTER,
				E.DIAGRAM_DEFAULT,
				'" . $DB->ForSql($view_currency) . "'									CURRENCY,
				" . $DB->DateToCharFunction('E.DATE_ENTER') . '						DATE_ENTER,
				' . $DB->DateToCharFunction('max(D.DATE_LAST)') . "						DATE_LAST,
				max(coalesce(D.DATE_LAST,'1980-01-01'))							E_DATE_LAST,
				" . $counterSql . '						TOTAL_COUNTER,
				' . $moneySql . '			TOTAL_MONEY,
				sum(CASE WHEN ' . $isToday . ' THEN coalesce(D.COUNTER,0) ELSE 0 END)			TODAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.COUNTER,0) ELSE 0 END)		YESTERDAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.COUNTER,0) ELSE 0 END)		B_YESTERDAY_COUNTER,
				sum(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.COUNTER,0)' . $strT : 0) . ')		PERIOD_COUNTER,
				sum(round((CASE WHEN ' . $dayDiff . '=0 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	TODAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	YESTERDAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	B_YESTERDAY_MONEY,
				sum(round(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.MONEY,0)' . $strT : 0) . '*' . $rate . ',2))	PERIOD_MONEY,
				E.NAME,
				E.DESCRIPTION,
				CASE WHEN length(E.NAME)>0 THEN E.NAME ELSE ' . $sqlHelper->getConcatFunction('E.EVENT1', "' / '", "coalesce(E.EVENT2,'')") . ' END		AS EVENT
			FROM
				b_stat_event E
			LEFT JOIN b_stat_event_day D ON (D.EVENT_ID = E.ID)
			WHERE
			' . $strSqlSearch . "
			GROUP BY E.ID
			HAVING
				'1'='1'
				" . $strSqlSearch_h . $totalsFilterSql . '
			' . $strSqlOrder . '
			' . $limit_sql . '
			';
			$res = $DB->Query($strSql);
		}
		elseif ($find_group == 'total')
		{
			$arResult = [
				'TOTAL_COUNTER' => 0,
				'TOTAL_MONEY' => 0,
				'TODAY_COUNTER' => 0,
				'YESTERDAY_COUNTER' => 0,
				'B_YESTERDAY_COUNTER' => 0,
				'PERIOD_COUNTER' => 0,
				'TODAY_MONEY' => 0,
				'YESTERDAY_MONEY' => 0,
				'B_YESTERDAY_MONEY' => 0,
				'PERIOD_MONEY' => 0,
			];
			$counterSql = 'sum(coalesce(D.COUNTER,0))';
			$moneySql = 'sum(round(coalesce(D.MONEY,0)*' . $rate . ',2))';
			$totalsFilterSql = self::getTotalsFilterSql($arSqlSearchTotals, $counterSql, $moneySql);
			$strSql = '
			SELECT
				' . $counterSql . '								TOTAL_COUNTER,
				' . $moneySql . '							TOTAL_MONEY,
				sum(CASE WHEN ' . $isToday . ' THEN coalesce(D.COUNTER,0) ELSE 0 END)			TODAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.COUNTER,0) ELSE 0 END)		YESTERDAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.COUNTER,0) ELSE 0 END)		B_YESTERDAY_COUNTER,
				sum(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.COUNTER,0)' . $strT : 0) . ')		PERIOD_COUNTER,
				sum(round((CASE WHEN ' . $dayDiff . '=0 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	TODAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	YESTERDAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	B_YESTERDAY_MONEY,
				sum(round(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.MONEY,0)' . $strT : 0) . '*' . $rate . ',2))	PERIOD_MONEY
			FROM
				b_stat_event E
				LEFT JOIN b_stat_event_day D ON (D.EVENT_ID = E.ID)
			WHERE
				' . $strSqlSearch . "
			HAVING
				'1'='1'
				" . $strSqlSearch_h . $totalsFilterSql . '
			';
			$res = $DB->Query($strSql);
			if ($ar = $res->Fetch())
			{
				foreach ($ar as $k => $v)
				{
					$arResult[$k] += $v;
				}
			}
			$strSql = '
			SELECT
				sum(coalesce(E.COUNTER,0))		TOTAL_COUNTER,
				sum(round(coalesce(E.MONEY,0)*' . $rate . ',2))	TOTAL_MONEY
			FROM
				b_stat_event E
			WHERE
				' . $strSqlSearch . '
			';
			$res = $DB->Query($strSql);
			if ($ar = $res->Fetch())
			{
				foreach ($ar as $k => $v)
				{
					$arResult[$k] += $v;
				}
			}
			$arResult['CURRENCY'] = $view_currency;
			$res = new CDBResult;
			$res->InitFromArray([$arResult]);
		}
		else
		{
			$arResult = [];
			if ($find_group == 'event1')
			{
				$group = 'E.EVENT1';
			}
			else
			{
				$group = 'E.EVENT2';
			}
			$counterSql = 'sum(coalesce(D.COUNTER,0))';
			$moneySql = 'sum(round(coalesce(D.MONEY,0)*' . $rate . ',2))';
			$totalsFilterSql = self::getTotalsFilterSql($arSqlSearchTotals, $counterSql, $moneySql);
			$strSql = '
			SELECT
				' . $group . '											GROUPING_KEY,
				' . $group . ",
				'" . $DB->ForSql($view_currency) . "'									CURRENCY,
				" . $DB->DateToCharFunction('min(E.DATE_ENTER)') . '					DATE_ENTER,
				' . $DB->DateToCharFunction('max(D.DATE_LAST)') . "						DATE_LAST,
				max(coalesce(D.DATE_LAST,'1980-01-01'))							E_DATE_LAST,
				" . $counterSql . '								TOTAL_COUNTER,
				' . $moneySql . '							TOTAL_MONEY,
				sum(CASE WHEN ' . $isToday . ' THEN coalesce(D.COUNTER,0) ELSE 0 END)			TODAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.COUNTER,0) ELSE 0 END)		YESTERDAY_COUNTER,
				sum(CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.COUNTER,0) ELSE 0 END)		B_YESTERDAY_COUNTER,
				sum(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.COUNTER,0)' . $strT : 0) . ')		PERIOD_COUNTER,
				sum(round((CASE WHEN ' . $dayDiff . '=0 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	TODAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=1 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	YESTERDAY_MONEY,
				sum(round((CASE WHEN ' . $dayDiff . '=2 THEN coalesce(D.MONEY,0) ELSE 0 END)*' . $rate . ',2))	B_YESTERDAY_MONEY,
				sum(round(' . ($filter_period ? $strSqlPeriod . 'coalesce(D.MONEY,0)' . $strT : 0) . '*' . $rate . ',2))	PERIOD_MONEY
			FROM
				b_stat_event E
			LEFT JOIN b_stat_event_day D ON (D.EVENT_ID = E.ID)
			WHERE
			' . $strSqlSearch . '
			GROUP BY ' . $group . "
			HAVING
				'1'='1'
				" . $strSqlSearch_h . $totalsFilterSql . '
			' . $strSqlOrder . '
			';
			$res = $DB->Query($strSql);
			while ($ar = $res->Fetch())
			{
				$arResult[$ar['GROUPING_KEY']] = $ar;
			}
			$strSql = '
			SELECT
				' . $group . "							GROUPING_KEY,
				'" . $DB->ForSql($view_currency) . "'					CURRENCY,
				sum(coalesce(E.COUNTER,0))				COUNTER,
				sum(round(coalesce(E.MONEY,0)*" . $rate . ',2))			TOTAL_MONEY,
				' . $DB->DateToCharFunction('min(E.DATE_ENTER)') . '	DATE_ENTER
			FROM
				b_stat_event E
			WHERE
			' . $strSqlSearch . '
			GROUP BY ' . $group . '
			';
			$res = $DB->Query($strSql);
			while ($ar = $res->Fetch())
			{
				if (array_key_exists($ar['GROUPING_KEY'], $arResult))
				{
					$arResult[$ar['GROUPING_KEY']]['TOTAL_COUNTER'] += $ar['COUNTER'];
					$arResult[$ar['GROUPING_KEY']]['TOTAL_MONEY'] += $ar['MONEY'];
				}
				else
				{
					$arResult[$ar['GROUPING_KEY']] = [
						'GROUPING_KEY' => $ar['GROUPING_KEY'],
						($find_group == 'event1' ? 'EVENT1' : 'EVENT2') => $ar['GROUPING_KEY'],
						'CURRENCY' => $ar['CURRENCY'],
						'DATE_ENTER' => $ar['DATE_ENTER'],
						'TOTAL_COUNTER' => $ar['COUNTER'],
						'TOTAL_MONEY' => $ar['MONEY'],
						'TODAY_COUNTER' => 0,
						'YESTERDAY_COUNTER' => 0,
						'B_YESTERDAY_COUNTER' => 0,
						'PERIOD_COUNTER' => 0,
						'TODAY_MONEY' => 0,
						'YESTERDAY_MONEY' => 0,
						'B_YESTERDAY_MONEY' => 0,
						'PERIOD_MONEY' => 0,
					];/*DATE_LAST,E_DATE_LAST,*/
				}
			}
			$res = new CDBResult;
			$res->InitFromArray($arResult);
		}
		$is_filtered = (
			IsFiltered($strSqlSearch) || $filter_period || $strSqlSearch_h <> ''
			|| !empty($arSqlSearchTotals) || $find_group != ''
		);
		return $res;
	}

	/**
	 * Renders the TOTAL_COUNTER / TOTAL_MONEY range filters of GetList().
	 * PostgreSQL does not resolve SELECT aliases in HAVING, and each GetList() branch builds the
	 * totals from its own expressions, so the filters are rendered with the expressions of the branch.
	 */
	private static function getTotalsFilterSql(array $arTotals, string $counterSql, string $moneySql): string
	{
		$sql = '';
		foreach ($arTotals as [$total, $condition])
		{
			$sql .= ' and (' . ($total === 'MONEY' ? $moneySql : $counterSql) . $condition . ') ';
		}

		return $sql;
	}

	public static function GetSimpleList($by = 's_event1', $order = 'asc', $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$arSqlSearch = [];

		if (is_array($arFilter))
		{
			foreach ($arFilter as $key => $val)
			{
				if (is_array($val))
				{
					if (count($val) <= 0)
					{
						continue;
					}
				}
				else
				{
					if ( ((string)$val == '') || ($val === 'NOT_REF') )
					{
						continue;
					}
				}
				$match_value_set = array_key_exists($key . '_EXACT_MATCH', $arFilter);
				$key = strtoupper($key);
				switch ($key)
				{
					case 'ID':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'N' && $match_value_set) ? 'Y' : 'N';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'EVENT1':
					case 'EVENT2':
					case 'NAME':
					case 'DESCRIPTION':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'KEYWORDS':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.EVENT1, E.EVENT2, E.DESCRIPTION, E.NAME', $val, $match);
						break;
				}
			}
		}

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);

		$order = ($order != 'desc' ? 'asc' : 'desc');

		if ($by == 's_id')
		{
			$strSqlOrder = 'ORDER BY E.ID ' . $order;
		}
		elseif ($by == 's_event1')
		{
			$strSqlOrder = 'ORDER BY E.EVENT1 ' . $order . ', E.EVENT2';
		}
		elseif ($by == 's_event2')
		{
			$strSqlOrder = 'ORDER BY E.EVENT2 ' . $order;
		}
		elseif ($by == 's_name')
		{
			$strSqlOrder = 'ORDER BY E.NAME ' . $order;
		}
		elseif ($by == 's_description')
		{
			$strSqlOrder = 'ORDER BY E.DESCRIPTION ' . $order;
		}
		else
		{
			$strSqlOrder = 'ORDER BY E.EVENT1 ' . $order . ', E.EVENT2';
		}

		$strSql =	'
			SELECT
				E.ID, E.EVENT1, E.EVENT2, E.NAME, E.DESCRIPTION,
				CASE WHEN length(E.NAME)>0 THEN E.NAME
					ELSE ' . $sqlHelper->getConcatFunction("coalesce(E.EVENT1,'')", "' / '", "coalesce(E.EVENT2,'')") . ' END		AS EVENT
			FROM
				b_stat_event E
			WHERE
			' . $strSqlSearch . '
			' . $strSqlOrder . '
			LIMIT ' . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT')) . '
		';

		$res = $DB->Query($strSql);

		return $res;
	}

	public static function GetDropDownList($strSqlOrder='ORDER BY EVENT1, EVENT2')
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$strSql = '
			SELECT
				ID as REFERENCE_ID,
				' . $sqlHelper->getConcatFunction("'('", "coalesce(EVENT1,'')", "' / '", "coalesce(EVENT2,'')", "')'", "coalesce(NAME,'')", "' ['", $sqlHelper->castToChar('ID'), "']'") . ' as REFERENCE
			FROM
				b_stat_event
			' . $strSqlOrder . '
			';
		$res = $DB->Query($strSql);
		return $res;
	}

	public static function GetDynamicList($EVENT_ID, $by = 's_date', $order = 'desc', &$arMaxMin = [], $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$EVENT_ID = intval($EVENT_ID);
		$arSqlSearch = [];
		$strSqlSearch = '';
		if (is_array($arFilter))
		{
			foreach ($arFilter as $key => $val)
			{
				if (is_array($val))
				{
					if (count($val) <= 0)
					{
						continue;
					}
				}
				else
				{
					if ( ((string)$val == '') || ($val === 'NOT_REF') )
					{
						continue;
					}
				}

				$key = strtoupper($key);
				switch ($key)
				{
					case 'DATE1':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'D.DATE_STAT>=' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'D.DATE_STAT<' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
				}
			}
		}

		foreach ($arSqlSearch as $sqlWhere)
		{
			$strSqlSearch .= ' and (' . $sqlWhere . ') ';
		}

		if ($by == 's_date')
		{
			$strSqlOrder = 'ORDER BY D.DATE_STAT';
		}
		else
		{
			$strSqlOrder = 'ORDER BY D.DATE_STAT';
		}

		if ($order != 'asc')
		{
			$strSqlOrder .= ' desc ';
		}

		$strSql = '
			SELECT
				' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT,
				EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
				EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
				EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
				D.COUNTER
			FROM
				b_stat_event_day D
			WHERE
				D.EVENT_ID = ' . $EVENT_ID . '
			' . $strSqlSearch . '
			' . $strSqlOrder . '
		';

		$res = $DB->Query($strSql);

		$strSql = '
			SELECT
				max(D.DATE_STAT) DATE_LAST,
				min(D.DATE_STAT) DATE_FIRST,
				EXTRACT(DAY FROM max(D.DATE_STAT)) MAX_DAY,
				EXTRACT(MONTH FROM max(D.DATE_STAT)) MAX_MONTH,
				EXTRACT(YEAR FROM max(D.DATE_STAT)) MAX_YEAR,
				EXTRACT(DAY FROM min(D.DATE_STAT)) MIN_DAY,
				EXTRACT(MONTH FROM min(D.DATE_STAT)) MIN_MONTH,
				EXTRACT(YEAR FROM min(D.DATE_STAT)) MIN_YEAR
			FROM
				b_stat_event_day D
			WHERE
				D.EVENT_ID = ' . $EVENT_ID . '
			' . $strSqlSearch . '
			';
		$a = $DB->Query($strSql);
		$ar = $a->Fetch();
		$arMaxMin['MAX_DAY']	= $ar['MAX_DAY'];
		$arMaxMin['MAX_MONTH']	= $ar['MAX_MONTH'];
		$arMaxMin['MAX_YEAR']	= $ar['MAX_YEAR'];
		$arMaxMin['MIN_DAY']	= $ar['MIN_DAY'];
		$arMaxMin['MIN_MONTH']	= $ar['MIN_MONTH'];
		$arMaxMin['MIN_YEAR']	= $ar['MIN_YEAR'];
		return $res;
	}

	public static function GetGraphArray_SQL($strSqlSearch)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$strSql = '
			SELECT
				' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT,
				EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
				EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
				EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
				D.COUNTER,
				D.MONEY,
				D.EVENT_ID,
				E.NAME,
				E.EVENT1,
				E.EVENT2
			FROM
				b_stat_event_day D
			INNER JOIN b_stat_event E ON (E.ID = D.EVENT_ID)
			WHERE
				' . $strSqlSearch . '
			ORDER BY
				D.DATE_STAT, D.EVENT_ID
			';
		return $strSql;
	}
}
