<?php

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Statistic\SearcherDayTable;
use Bitrix\Statistic\SearcherTable;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/searcher.php';

class CSearcher extends CAllSearcher
{
	public static function GetGraphArray_SQL($strSqlSearch)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$strSql = '
			SELECT
				' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT,
				EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
				EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
				EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
				D.SEARCHER_ID,
				D.TOTAL_HITS,
				C.NAME
			FROM
				b_stat_searcher_day D
				INNER JOIN b_stat_searcher C ON (C.ID = D.SEARCHER_ID)
			WHERE
				' . $strSqlSearch . '
			ORDER BY
				D.DATE_STAT, D.SEARCHER_ID
			';
		return $strSql;
	}

	public static function GetList($by = 's_today_hits', $order = 'desc', $arFilter = [], &$is_filtered = false, $LIMIT = false)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$arSqlSearch = ['S.ID <> 1'];
		$arSqlSearch_h = [];
		$strSqlSearch_h = '';
		$filter_period = false;
		$strSqlPeriod = '';
		$strT = '';
		if (is_array($arFilter))
		{
			ResetFilterLogic();
			$date1 = $arFilter['DATE1_PERIOD'] ?? '';
			$date2 = $arFilter['DATE2_PERIOD'] ?? '';
			$date_from = MkDateTime(ConvertDateTime($date1, 'D.M.Y'), 'd.m.Y');
			$date_to = MkDateTime(ConvertDateTime($date2, 'D.M.Y') . ' 23:59', 'd.m.Y H:i');
			$dateFromSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_from));
			$dateToSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_to));
			if (CheckDateTime($date1) && $date1 <> '')
			{
				$filter_period = true;
				if ($date2 <> '')
				{
					$strSqlPeriod = 'sum(CASE WHEN D.DATE_STAT < ' . $dateFromSql . ' THEN 0 WHEN D.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
					$strT = ' END)';
				}
				else
				{
					$strSqlPeriod = 'sum(CASE WHEN D.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE ';
					$strT = ' END)';
				}
			}
			elseif (CheckDateTime($date2) && $date2 <> '')
			{
				ResetFilterLogic();
				$filter_period = true;
				$strSqlPeriod = 'sum(CASE WHEN D.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
				$strT = ' END)';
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
						$arSqlSearch[] = GetFilterQuery('S.ID', $val, $match);
						break;
					case 'ACTIVE':
					case 'SAVE_STATISTIC':
					case 'DIAGRAM_DEFAULT':
						$arSqlSearch[] = ($val == 'Y') ? 'S.' . $key . "='Y'" : 'S.' . $key . "='N'";
						break;
					case 'HITS1':
						$arSqlSearch_h[] = "(sum(coalesce(D.TOTAL_HITS,0))+coalesce(S.TOTAL_HITS,0))>='" . intval($val) . "'";
						break;
					case 'HITS2':
						$arSqlSearch_h[] = "(sum(coalesce(D.TOTAL_HITS,0))+coalesce(S.TOTAL_HITS,0))<='" . intval($val) . "'";
						break;
					case 'DATE1':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'max(D.DATE_LAST)>=' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'max(D.DATE_LAST)<' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
					case 'NAME':
					case 'USER_AGENT':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('S.' . $key, $val, $match);
						break;
				}
			}
		}

		if ($by == 's_id')
		{
			$strSqlOrder = 'ORDER BY S.ID';
		}
		elseif ($by == 's_date_last')
		{
			$strSqlOrder = 'ORDER BY S_DATE_LAST';
		}
		elseif ($by == 's_today_hits')
		{
			$strSqlOrder = 'ORDER BY TODAY_HITS';
		}
		elseif ($by == 's_yesterday_hits')
		{
			$strSqlOrder = 'ORDER BY YESTERDAY_HITS';
		}
		elseif ($by == 's_b_yesterday_hits')
		{
			$strSqlOrder = 'ORDER BY B_YESTERDAY_HITS';
		}
		elseif ($by == 's_total_hits')
		{
			$strSqlOrder = 'ORDER BY TOTAL_HITS';
		}
		elseif ($by == 's_period_hits')
		{
			$strSqlOrder = 'ORDER BY PERIOD_HITS';
		}
		elseif ($by == 's_name')
		{
			$strSqlOrder = 'ORDER BY S.NAME';
		}
		elseif ($by == 's_user_agent')
		{
			$strSqlOrder = 'ORDER BY S.USER_AGENT';
		}
		elseif ($by == 's_chart')
		{
			$strSqlOrder = 'ORDER BY S.DIAGRAM_DEFAULT desc, TOTAL_HITS ';
		}
		elseif ($by == 's_stat')
		{
			$strSqlOrder = 'ORDER BY TODAY_HITS desc, YESTERDAY_HITS desc, B_YESTERDAY_HITS desc, TOTAL_HITS desc, PERIOD_HITS';
		}
		else
		{
			$strSqlOrder = 'ORDER BY TODAY_HITS desc, YESTERDAY_HITS desc, B_YESTERDAY_HITS desc, TOTAL_HITS desc, PERIOD_HITS';
		}

		if ($order != 'asc')
		{
			$strSqlOrder .= ' desc ';
		}

		$limit_sql = 'LIMIT ' . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT'));
		if (intval($LIMIT) > 0)
		{
			$limit_sql = 'LIMIT ' . intval($LIMIT);
		}

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);
		foreach ($arSqlSearch_h as $sqlWhere)
		{
			$strSqlSearch_h .= ' and (' . $sqlWhere . ') ';
		}

		$sqlToday = \Bitrix\Statistic\Helper\DateHelper::sameDay($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT');
		$sqlYesterday = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT') . ' = 1';
		$sqlBeforeYesterday = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT') . ' = 2';

		$strSql =	'
		SELECT
			S.ID,
			S.USER_AGENT,
			S.DIAGRAM_DEFAULT,
			' . $DB->DateToCharFunction('max(D.DATE_LAST)') . " DATE_LAST,
			max(coalesce(D.DATE_LAST,'1980-01-01')) S_DATE_LAST,
			sum(coalesce(D.TOTAL_HITS,0))+coalesce(S.TOTAL_HITS,0) TOTAL_HITS,
			sum(CASE WHEN " . $sqlToday . ' THEN coalesce(D.TOTAL_HITS,0) ELSE 0 END) TODAY_HITS,
			sum(CASE WHEN ' . $sqlYesterday . ' THEN coalesce(D.TOTAL_HITS,0) ELSE 0 END) YESTERDAY_HITS,
			sum(CASE WHEN ' . $sqlBeforeYesterday . ' THEN coalesce(D.TOTAL_HITS,0) ELSE 0 END) B_YESTERDAY_HITS,
			' . ($filter_period ? $strSqlPeriod . 'coalesce(D.TOTAL_HITS,0)' . $strT . ' PERIOD_HITS, '	: '0 PERIOD_HITS,') . '
			S.NAME
		FROM
			b_stat_searcher S
			LEFT JOIN b_stat_searcher_day D ON (D.SEARCHER_ID = S.ID)
		WHERE
		' . $strSqlSearch . "
		and S.ID<>1
		GROUP BY S.ID, S.TOTAL_HITS
		HAVING
			'1'='1'
			" . $strSqlSearch_h . '
			' . $strSqlOrder . '
			' . $limit_sql . '
		';

		$res = $DB->Query($strSql);
		$is_filtered = (IsFiltered($strSqlSearch) || $filter_period || $strSqlSearch_h <> '');
		return $res;
	}

	public static function GetDropDownList($order = [])
	{
		if (!is_array($order) || !$order)
		{
			$order = ['NAME' => 'ASC', 'ID' => 'ASC'];
		}

		$sqlHelper = CDatabase::GetModuleConnection('statistic')->getConnection()->getSqlHelper();
		$referenceExpression = $sqlHelper->getConcatFunction("COALESCE(%s, '')", "' ['", '%s', "']'");

		return new \CDBResult(
			SearcherTable::query()
				->setSelect(['REFERENCE_ID' => 'ID', 'REFERENCE'])
				->registerRuntimeField(new ExpressionField('REFERENCE', $referenceExpression, ['NAME', 'ID']))
				->where('ID', '!=', 1)
				->setOrder($order)
				->exec()
		);
	}

	public static function GetDynamicList($SEARCHER_ID, $by = 's_date', $order = 'desc', &$arMaxMin = [], $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$SEARCHER_ID = intval($SEARCHER_ID);
		$dateConditions = [];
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
							$dateConditions[] = 'DATE_STAT >= ' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2':
						if (CheckDateTime($val))
						{
							$dateConditions[] = 'DATE_STAT < ' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
				}
			}
		}

		$orderDir = ($order == 'asc') ? 'ASC' : 'DESC';

		// DB-side short-date formatting reproduces the legacy DateToCharFunction output.
		// The runtime field is named apart from DATE_STAT to avoid a self-referencing chain.
		$dateExpression = str_replace('#FIELD#', '%s', str_replace('%', '%%', $DB->DateToCharFunction('#FIELD#', 'SHORT')));

		$rowsQuery = SearcherDayTable::query()
			->registerRuntimeField(new ExpressionField('DATE_STAT_FMT', $dateExpression, ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('DAY_NUM', 'EXTRACT(DAY FROM %s)', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MONTH_NUM', 'EXTRACT(MONTH FROM %s)', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('YEAR_NUM', 'EXTRACT(YEAR FROM %s)', ['DATE_STAT']))
			->setSelect(['DATE_STAT_FMT', 'DAY_NUM', 'MONTH_NUM', 'YEAR_NUM', 'TOTAL_HITS'])
			->where('SEARCHER_ID', $SEARCHER_ID)
			->setOrder(['DATE_STAT' => $orderDir])
		;
		foreach ($dateConditions as $condition)
		{
			$rowsQuery->whereExpr(str_replace('%', '%%', $condition), []);
		}

		$rows = [];
		foreach ($rowsQuery->fetchAll() as $row)
		{
			$rows[] = [
				'DATE_STAT' => $row['DATE_STAT_FMT'],
				'DAY' => $row['DAY_NUM'],
				'MONTH' => $row['MONTH_NUM'],
				'YEAR' => $row['YEAR_NUM'],
				'TOTAL_HITS' => $row['TOTAL_HITS'],
			];
		}

		$aggregateQuery = SearcherDayTable::query()
			->registerRuntimeField(new ExpressionField('MAX_DAY', 'EXTRACT(DAY FROM MAX(%s))', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MAX_MONTH', 'EXTRACT(MONTH FROM MAX(%s))', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MAX_YEAR', 'EXTRACT(YEAR FROM MAX(%s))', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MIN_DAY', 'EXTRACT(DAY FROM MIN(%s))', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MIN_MONTH', 'EXTRACT(MONTH FROM MIN(%s))', ['DATE_STAT']))
			->registerRuntimeField(new ExpressionField('MIN_YEAR', 'EXTRACT(YEAR FROM MIN(%s))', ['DATE_STAT']))
			->setSelect(['MAX_DAY', 'MAX_MONTH', 'MAX_YEAR', 'MIN_DAY', 'MIN_MONTH', 'MIN_YEAR'])
			->where('SEARCHER_ID', $SEARCHER_ID)
		;
		foreach ($dateConditions as $condition)
		{
			$aggregateQuery->whereExpr(str_replace('%', '%%', $condition), []);
		}
		$aggregate = $aggregateQuery->exec()->fetch();

		$arMaxMin['MAX_DAY'] = $aggregate['MAX_DAY'] ?? null;
		$arMaxMin['MAX_MONTH'] = $aggregate['MAX_MONTH'] ?? null;
		$arMaxMin['MAX_YEAR'] = $aggregate['MAX_YEAR'] ?? null;
		$arMaxMin['MIN_DAY'] = $aggregate['MIN_DAY'] ?? null;
		$arMaxMin['MIN_MONTH'] = $aggregate['MIN_MONTH'] ?? null;
		$arMaxMin['MIN_YEAR'] = $aggregate['MIN_YEAR'] ?? null;

		$result = new \CDBResult();
		$result->InitFromArray($rows);

		return $result;
	}
}
