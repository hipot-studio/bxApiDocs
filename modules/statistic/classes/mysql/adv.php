<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/adv.php';

class CAdv extends CAllAdv
{
	public static function GetAnalysisGraphArray_SQL($strSqlSearch, $DATA_TYPE)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		switch ($DATA_TYPE)
		{
			case 'EVENT_SUMMA':
			case 'EVENT':
			case 'EVENT_BACK':
			case 'EVENT_MONEY_SUMMA':
			case 'EVENT_MONEY':
			case 'EVENT_MONEY_BACK':
				$strSql = '
					SELECT
						' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT,
						EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
						EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
						EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
						sum(D.COUNTER) EVENTS,
						sum(D.COUNTER_BACK) EVENTS_BACK,
						sum(D.MONEY) MONEY,
						sum(D.MONEY_BACK) MONEY_BACK,
						D.ADV_ID,
						A.REFERER1,
						A.REFERER2
					FROM
						b_stat_adv_event_day D
					INNER JOIN b_stat_event E ON (E.ID = D.EVENT_ID)
					INNER JOIN b_stat_adv A ON (A.ID = D.ADV_ID)
					WHERE
						' . $strSqlSearch . '
					GROUP BY
						D.DATE_STAT, D.ADV_ID, A.REFERER1, A.REFERER2
					ORDER BY
						D.DATE_STAT
					';
				break;
			default:
				$strSql = '
					SELECT
						' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . '	DATE_STAT,
						EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
						EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
						EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
						max(D.GUESTS_DAY)					GUESTS,
						max(D.NEW_GUESTS)					NEW_GUESTS,
						max(D.FAVORITES)					FAVORITES,
						max(D.C_HOSTS_DAY)					C_HOSTS,
						max(D.SESSIONS)						SESSIONS,
						max(D.HITS)						HITS,
						max(D.GUESTS_DAY_BACK)					GUESTS_BACK,
						max(D.FAVORITES_BACK)					FAVORITES_BACK,
						max(D.HOSTS_DAY_BACK)					HOSTS_BACK,
						max(D.SESSIONS_BACK)					SESSIONS_BACK,
						max(D.HITS_BACK)					HITS_BACK,
						D.ADV_ID,
						A.REFERER1,
						A.REFERER2
					FROM
						b_stat_adv_day D
					INNER JOIN b_stat_adv A ON (A.ID = D.ADV_ID)
					WHERE
						' . $strSqlSearch . '
					GROUP BY
						D.DATE_STAT, D.ADV_ID, A.REFERER1, A.REFERER2
					ORDER BY
						D.DATE_STAT
					';
				break;
		}
		return $strSql;
	}

	public static function GetList($by = '', $order = 'desc', $arFilter = [], &$is_filtered = false, $limit = '', &$arrGROUP_DAYS = [], &$strSql_res = '')
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$dayDiffD = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'D.DATE_STAT');
		$todayD = $dayDiffD . ' = 0';
		$yesterdayD = $dayDiffD . ' = 1';
		$befD = $dayDiffD . ' = 2';
		$find_group = $arFilter['GROUP'] ?? '';
		$arSqlSearch = [];
		$arSqlSearch_h = [];
		$strSqlSearch_h = '';
		$filter_period = false;
		$strSqlPeriod = '';
		$strT = '';
		$CURRENCY = '';

		if (is_array($arFilter))
		{
			$date1 = $arFilter['DATE1_PERIOD'] ?? '';
			$date2 = $arFilter['DATE2_PERIOD'] ?? '';
			$date_from = MkDateTime(ConvertDateTime($date1, 'D.M.Y'), 'd.m.Y');
			$date_to = MkDateTime(ConvertDateTime($date2, 'D.M.Y') . ' 23:59', 'd.m.Y H:i');
			$dateFromSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_from));
			$dateToSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_to));
			if ($date1 <> '')
			{
				$filter_period = true;
				if ($date2 <> '')
				{
					$strSqlPeriod = 'sum(CASE WHEN D.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE CASE WHEN D.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
					$strT = ' END END)';
				}
				else
				{
					$strSqlPeriod = 'sum(CASE WHEN D.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE ';
					$strT = ' END)';
				}
			}
			elseif ($date2 <> '')
			{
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
						$arSqlSearch[] = GetFilterQuery('A.' . $key, $val, $match);
						break;
					case 'DATE1_FIRST':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'C_TIME_FIRST >= ' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2_FIRST':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'C_TIME_FIRST < ' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
					case 'DATE1_LAST':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'C_TIME_LAST >= ' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2_LAST':
						if (CheckDateTime($val))
						{
							$arSqlSearch_h[] = 'C_TIME_LAST < ' . $sqlHelper->addDaysToDateTime(1, $DB->CharToDateFunction($val, 'SHORT'));
						}
						break;
					case 'REFERER1':
					case 'REFERER2':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('A.' . $key, $val, $match);
						break;
					case 'PRIORITY1':
						$arSqlSearch[] = "A.PRIORITY>='" . intval($val) . "'";
						break;
					case 'PRIORITY2':
						$arSqlSearch[] = "A.PRIORITY<='" . intval($val) . "'";
						break;
					case 'NEW_GUESTS1':
						$arSqlSearch_h[] = "NEW_GUESTS>='" . intval($val) . "'";
						break;
					case 'NEW_GUESTS2':
						$arSqlSearch_h[] = "NEW_GUESTS<='" . intval($val) . "'";
						break;
					case 'GUESTS1':
						if ($arFilter['GUESTS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "GUESTS_BACK>='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "GUESTS>='" . intval($val) . "'";
						}
						break;
					case 'GUESTS2':
						if ($arFilter['GUESTS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "GUESTS_BACK<='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "GUESTS<='" . intval($val) . "'";
						}
						break;
					case 'FAVORITES1':
						if ($arFilter['FAVORITES_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "FAVORITES_BACK>='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "FAVORITES>='" . intval($val) . "'";
						}
						break;
					case 'FAVORITES2':
						if ($arFilter['FAVORITES_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "FAVORITES_BACK<='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "FAVORITES<='" . intval($val) . "'";
						}
						break;
					case 'HOSTS1':
						if ($arFilter['HOSTS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "HOSTS_BACK>='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "C_HOSTS>='" . intval($val) . "'";
						}
						break;
					case 'HOSTS2':
						if ($arFilter['HOSTS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "HOSTS_BACK<='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "C_HOSTS<='" . intval($val) . "'";
						}
						break;
					case 'SESSIONS1':
						if ($arFilter['SESSIONS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "SESSIONS_BACK>='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "SESSIONS>='" . intval($val) . "'";
						}
						break;
					case 'SESSIONS2':
						if ($arFilter['SESSIONS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "SESSIONS_BACK<='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "SESSIONS<='" . intval($val) . "'";
						}
						break;
					case 'HITS1':
						if ($arFilter['HITS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "HITS_BACK>='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "HITS>='" . intval($val) . "'";
						}
						break;
					case 'HITS2':
						if ($arFilter['HITS_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "HITS_BACK<='" . intval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "HITS<='" . intval($val) . "'";
						}
						break;
					case 'COST1':
						$arSqlSearch_h[] = "COST>='" . doubleval($val) . "'";
						break;
					case 'COST2':
						$arSqlSearch_h[] = "COST<='" . doubleval($val) . "'";
						break;
					case 'REVENUE1':
						$arSqlSearch_h[] = "REVENUE>='" . doubleval($val) . "'";
						break;
					case 'REVENUE2':
						$arSqlSearch_h[] = "REVENUE<='" . doubleval($val) . "'";
						break;
					case 'BENEFIT1':
						$arSqlSearch_h[] = "BENEFIT>='" . doubleval($val) . "'";
						break;
					case 'BENEFIT2':
						$arSqlSearch_h[] = "BENEFIT<='" . doubleval($val) . "'";
						break;
					case 'ROI1':
						$arSqlSearch_h[] = "ROI>='" . doubleval($val) . "'";
						break;
					case 'ROI2':
						$arSqlSearch_h[] = "ROI<='" . doubleval($val) . "'";
						break;
					case 'ATTENT1':
						if ($arFilter['ATTENT_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "ATTENT_BACK>='" . doubleval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "ATTENT>='" . doubleval($val) . "'";
						}
						break;
					case 'ATTENT2':
						if ($arFilter['ATTENT_BACK'] == 'Y')
						{
							$arSqlSearch_h[] = "ATTENT_BACK<='" . doubleval($val) . "'";
						}
						else
						{
							$arSqlSearch_h[] = "ATTENT<='" . doubleval($val) . "'";
						}
						break;
					case 'VISITORS_PER_DAY1':
						$arSqlSearch_h[] = "VISITORS_PER_DAY>='" . doubleval($val) . "'";
						break;
					case 'VISITORS_PER_DAY2':
						$arSqlSearch_h[] = "VISITORS_PER_DAY<='" . doubleval($val) . "'";
						break;
					case 'DURATION1':
						$arSqlSearch_h[] = 'ADV_TIME>=' . doubleval($val) . '*86400';
						break;
					case 'DURATION2':
						$arSqlSearch_h[] = 'ADV_TIME<=' . doubleval($val) . '*86400';
						break;
					case 'CURRENCY':
						$CURRENCY = $val;
						break;
					case 'DESCRIPTION':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('A.' . $key, $val, $match);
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

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);
		foreach ($arSqlSearch_h as $sqlWhere)
		{
			$strSqlSearch_h .= ' and (' . $sqlWhere . ') ';
		}

		$group = false;
		$find_group = ($find_group == '') ? 'NOT_REF' : $find_group;

		$arrFields_1 = [
			'C_TIME_FIRST', 'C_TIME_LAST', 'CURRENCY',
			'DATE_FIRST', 'DATE_LAST', 'ADV_TIME',
			'GUESTS', 'NEW_GUESTS', 'FAVORITES',
			'C_HOSTS', 'SESSIONS', 'HITS',
			'GUESTS_BACK', 'FAVORITES_BACK', 'HOSTS_BACK',
			'SESSIONS_BACK', 'HITS_BACK', 'ATTENT',
			'ATTENT_BACK', 'NEW_VISITORS', 'RETURNED_VISITORS',
			'VISITORS_PER_DAY', 'COST', 'REVENUE',
			'BENEFIT', 'SESSION_COST', 'VISITOR_COST', 'ROI',
		];
		if ($find_group == 'referer1')
		{
			array_push($arrFields_1, 'REFERER1');
		}
		if ($find_group == 'referer2')
		{
			array_push($arrFields_1, 'REFERER2');
		}

		$arrFields_2 = [
			'GUESTS_TODAY', 'NEW_GUESTS_TODAY', 'FAVORITES_TODAY',
			'C_HOSTS_TODAY', 'SESSIONS_TODAY', 'HITS_TODAY',
			'GUESTS_BACK_TODAY', 'FAVORITES_BACK_TODAY', 'HOSTS_BACK_TODAY',
			'SESSIONS_BACK_TODAY', 'HITS_BACK_TODAY', 'GUESTS_YESTERDAY',
			'NEW_GUESTS_YESTERDAY', 'FAVORITES_YESTERDAY', 'C_HOSTS_YESTERDAY',
			'SESSIONS_YESTERDAY', 'HITS_YESTERDAY', 'GUESTS_BACK_YESTERDAY',
			'FAVORITES_BACK_YESTERDAY', 'HOSTS_BACK_YESTERDAY', 'SESSIONS_BACK_YESTERDAY',
			'HITS_BACK_YESTERDAY', 'GUESTS_BEF_YESTERDAY', 'NEW_GUESTS_BEF_YESTERDAY',
			'FAVORITES_BEF_YESTERDAY', 'C_HOSTS_BEF_YESTERDAY', 'SESSIONS_BEF_YESTERDAY',
			'HITS_BEF_YESTERDAY', 'GUESTS_BACK_BEF_YESTERDAY', 'FAVORITES_BACK_BEF_YESTERDAY',
			'HOSTS_BACK_BEF_YESTERDAY', 'SESSIONS_BACK_BEF_YESTERDAY', 'HITS_BACK_BEF_YESTERDAY',
			'A.ID', 'REFERER1', 'REFERER2',
			'A.PRIORITY', 'A.EVENTS_VIEW', 'A.DESCRIPTION',
			'GUESTS_PERIOD', 'C_HOSTS_PERIOD', 'NEW_GUESTS_PERIOD',
			'FAVORITES_PERIOD', 'SESSIONS_PERIOD', 'HITS_PERIOD',
			'GUESTS_BACK_PERIOD', 'HOSTS_BACK_PERIOD', 'FAVORITES_BACK_PERIOD',
			'SESSIONS_BACK_PERIOD', 'HITS_BACK_PERIOD',
		];

		$arrFields = $arrFields_1;
		if ($find_group == 'NOT_REF')
		{
			$arrFields = array_merge($arrFields, $arrFields_2);
		}

		if ($order != 'asc')
		{
			$order = 'desc';
		}
		else
		{
			$order = 'asc';
		}

		$key = array_search(strtoupper($by), $arrFields);
		if ($key === false)
		{
			$key = array_search('A.' . strtoupper($by), $arrFields);
		}

		if ($key !== false)
		{
			$strSqlOrder = ' ORDER BY ' . $arrFields[$key];
		}
		elseif ($by == 's_dropdown')
		{
			$strSqlOrder = 'ORDER BY A.ID desc, A.REFERER1, A.REFERER2';
		}
		elseif ($by == 's_referers')
		{
			$strSqlOrder = 'ORDER BY A.REFERER1, A.REFERER2';
		}
		else
		{
			if ($find_group == 'NOT_REF')
			{
				$strSqlOrder = ' ORDER BY SESSIONS_TODAY ' . $order . ', SESSIONS_YESTERDAY ' . $order . ', SESSIONS_BEF_YESTERDAY ' . $order . ', SESSIONS_PERIOD ' . $order . ', SESSIONS ';
			}
			else
			{
				$strSqlOrder = ' ORDER BY SESSIONS ';
			}
		}
		$strSqlOrder .= ' ' . $order;

		$limit = (intval($limit) > 0) ? intval($limit) : intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT'));

		$sqlDays = '
			-- TODAY
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.GUESTS_DAY,0) ELSE 0 END)			GUESTS_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.NEW_GUESTS,0) ELSE 0 END)			NEW_GUESTS_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.FAVORITES,0) ELSE 0 END)			FAVORITES_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.C_HOSTS_DAY,0) ELSE 0 END)			C_HOSTS_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.SESSIONS,0) ELSE 0 END)				SESSIONS_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.HITS,0) ELSE 0 END)					HITS_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.GUESTS_DAY_BACK,0) ELSE 0 END)		GUESTS_BACK_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.FAVORITES_BACK,0) ELSE 0 END)		FAVORITES_BACK_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.HOSTS_DAY_BACK,0) ELSE 0 END)		HOSTS_BACK_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.SESSIONS_BACK,0) ELSE 0 END)		SESSIONS_BACK_TODAY,
			sum(CASE WHEN ' . $todayD . ' THEN coalesce(D.HITS_BACK,0) ELSE 0 END)			HITS_BACK_TODAY,

			-- YESTERDAY
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.GUESTS_DAY,0) ELSE 0 END)			GUESTS_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.NEW_GUESTS,0) ELSE 0 END)			NEW_GUESTS_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.FAVORITES,0) ELSE 0 END)			FAVORITES_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.C_HOSTS_DAY,0) ELSE 0 END)		C_HOSTS_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.SESSIONS,0) ELSE 0 END)			SESSIONS_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.HITS,0) ELSE 0 END)				HITS_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.GUESTS_DAY_BACK,0) ELSE 0 END)	GUESTS_BACK_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.FAVORITES_BACK,0) ELSE 0 END)		FAVORITES_BACK_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.HOSTS_DAY_BACK,0) ELSE 0 END)		HOSTS_BACK_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.SESSIONS_BACK,0) ELSE 0 END)		SESSIONS_BACK_YESTERDAY,
			sum(CASE WHEN ' . $yesterdayD . ' THEN coalesce(D.HITS_BACK,0) ELSE 0 END)			HITS_BACK_YESTERDAY,

			-- THE DAY BEFORE YESTERDAY
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.GUESTS_DAY,0) ELSE 0 END)			GUESTS_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.NEW_GUESTS,0) ELSE 0 END)			NEW_GUESTS_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.FAVORITES,0) ELSE 0 END)			FAVORITES_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.C_HOSTS_DAY,0) ELSE 0 END)		C_HOSTS_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.SESSIONS,0) ELSE 0 END)			SESSIONS_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.HITS,0) ELSE 0 END)				HITS_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.GUESTS_DAY_BACK,0) ELSE 0 END)	GUESTS_BACK_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.FAVORITES_BACK,0) ELSE 0 END)		FAVORITES_BACK_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.HOSTS_DAY_BACK,0) ELSE 0 END)		HOSTS_BACK_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.SESSIONS_BACK,0) ELSE 0 END)		SESSIONS_BACK_BEF_YESTERDAY,
			sum(CASE WHEN ' . $befD . ' THEN coalesce(D.HITS_BACK,0) ELSE 0 END)			HITS_BACK_BEF_YESTERDAY,
			';
		if ($find_group == 'NOT_REF') // no grouping
		{
			$strSql =	"
				SELECT
					A.ID, A.REFERER1, A.REFERER2, A.PRIORITY, A.EVENTS_VIEW, A.DESCRIPTION,
					A.DATE_FIRST C_TIME_FIRST,
					A.DATE_LAST C_TIME_LAST,
					'" . $DB->ForSql($view_currency) . "' CURRENCY,
					" . $DB->DateToCharFunction('A.DATE_FIRST', 'SHORT') . ' DATE_FIRST,
					' . $DB->DateToCharFunction('A.DATE_LAST', 'SHORT') . ' DATE_LAST,
					coalesce(UNIX_TIMESTAMP(A.DATE_LAST),0)-coalesce(UNIX_TIMESTAMP(A.DATE_FIRST),0) ADV_TIME,
					' . $sqlDays . '

					-- PERIOD
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.GUESTS,0)' . $strT : 'A.GUESTS') . ' GUESTS_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.C_HOSTS,0)' . $strT : 'A.C_HOSTS') . ' C_HOSTS_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.NEW_GUESTS,0)' . $strT : 'A.NEW_GUESTS') . ' NEW_GUESTS_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.FAVORITES,0)' . $strT : 'A.FAVORITES') . ' FAVORITES_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.SESSIONS,0)' . $strT : 'A.SESSIONS') . ' SESSIONS_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HITS,0)' . $strT : 'A.HITS') . ' HITS_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.GUESTS_DAY_BACK,0)' . $strT : 'A.GUESTS_BACK') . ' GUESTS_BACK_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HOSTS_DAY_BACK,0)' . $strT : 'A.HOSTS_BACK') . ' HOSTS_BACK_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.FAVORITES_BACK,0)' . $strT : 'A.FAVORITES') . ' FAVORITES_BACK_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.SESSIONS_BACK,0)' . $strT : 'A.SESSIONS_BACK') . ' SESSIONS_BACK_PERIOD,
					' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HITS_BACK,0)' . $strT : 'A.HITS_BACK') . ' HITS_BACK_PERIOD,

					-- TOTAL
					A.GUESTS, A.NEW_GUESTS, A.FAVORITES, A.C_HOSTS, A.SESSIONS, A.HITS, A.GUESTS_BACK, A.FAVORITES_BACK, A.HOSTS_BACK, A.SESSIONS_BACK, A.HITS_BACK,

					-- AUDIENCE
					CASE WHEN A.SESSIONS>0 THEN round(A.HITS * 1.0 / A.SESSIONS,2) ELSE -1 END ATTENT,
					CASE WHEN A.SESSIONS_BACK>0 THEN round(A.HITS_BACK * 1.0 / A.SESSIONS_BACK,2) ELSE -1 END ATTENT_BACK,
					CASE WHEN A.GUESTS>0 THEN round((A.NEW_GUESTS * 1.0 / A.GUESTS)*100,2) ELSE -1 END NEW_VISITORS,
					CASE WHEN A.GUESTS>0 THEN round((A.GUESTS_BACK * 1.0 / A.GUESTS)*100,2) ELSE -1 END RETURNED_VISITORS,
					CASE WHEN round((((coalesce(UNIX_TIMESTAMP(A.DATE_LAST),0)-coalesce(UNIX_TIMESTAMP(A.DATE_FIRST),0)) * 1.0 /86400)),0)>=1 THEN round(A.GUESTS/((coalesce(UNIX_TIMESTAMP(A.DATE_LAST),0) - coalesce(UNIX_TIMESTAMP(A.DATE_FIRST),0)) * 1.0 /86400),2) ELSE -1 END  VISITORS_PER_DAY,

					-- FINANCES
					round(round(A.COST,2)*' . $rate . ',2) AS COST,
					round(round(A.REVENUE,2)*' . $rate . ',2) REVENUE,
					round(round(A.REVENUE-A.COST,2)*' . $rate . ',2) BENEFIT,
					round(round(CASE WHEN A.SESSIONS>0 THEN A.COST/A.SESSIONS ELSE 0 END,2)*' . $rate . ',2) SESSION_COST,
					round(round(CASE WHEN A.GUESTS>0 THEN A.COST/A.GUESTS ELSE 0 END,2)*' . $rate . ',2) VISITOR_COST,
					CASE WHEN A.COST>0 THEN round(((A.REVENUE-A.COST)/A.COST)*100,2) ELSE -1 END ROI

				FROM
					b_stat_adv A
				LEFT JOIN b_stat_adv_day D ON (D.ADV_ID = A.ID)
				WHERE
					' . $strSqlSearch . '
				GROUP BY
					A.ID, A.REFERER1, A.REFERER2, A.COST, A.REVENUE, A.PRIORITY, A.EVENTS_VIEW, A.DESCRIPTION, A.DATE_FIRST, A.DATE_LAST, A.GUESTS, A.NEW_GUESTS, A.FAVORITES, A.C_HOSTS, A.SESSIONS, A.HITS, A.GUESTS_BACK, A.FAVORITES_BACK, A.HOSTS_BACK, A.SESSIONS_BACK, A.HITS_BACK
			';
		}
		else
		{
			if ($find_group == 'referer1')
			{
				$group = 'REFERER1';
			}
			else
			{
				$group = 'REFERER2';
			}

			// total data
			$strSql =	'
				SELECT
					A.' . $group . ",
					min(A.DATE_LAST)											C_TIME_FIRST,
					max(A.DATE_LAST)											C_TIME_LAST,
					'" . $DB->ForSql($view_currency) . "'											CURRENCY,
					" . $DB->DateToCharFunction('min(A.DATE_FIRST)', 'SHORT') . '	DATE_FIRST,
					' . $DB->DateToCharFunction('max(A.DATE_LAST)', 'SHORT') . '		DATE_LAST,
					coalesce(UNIX_TIMESTAMP(max(A.DATE_LAST)),0)-coalesce(UNIX_TIMESTAMP(min(A.DATE_FIRST)),0)	ADV_TIME,

					-- TOTAL
					sum(A.GUESTS)			GUESTS,
					sum(A.NEW_GUESTS)		NEW_GUESTS,
					sum(A.FAVORITES)		FAVORITES,
					sum(A.C_HOSTS)			C_HOSTS,
					sum(A.SESSIONS)			SESSIONS,
					sum(A.HITS)				HITS,
					sum(A.GUESTS_BACK)		GUESTS_BACK,
					sum(A.FAVORITES_BACK)	FAVORITES_BACK,
					sum(A.HOSTS_BACK)		HOSTS_BACK,
					sum(A.SESSIONS_BACK)	SESSIONS_BACK,
					sum(A.HITS_BACK)		HITS_BACK,

					-- AUDIENCE
					CASE WHEN sum(A.SESSIONS)>0 THEN round(sum(A.HITS) * 1.0 / sum(A.SESSIONS),2) ELSE -1 END					ATTENT,
					CASE WHEN sum(A.SESSIONS_BACK)>0 THEN round(sum(A.HITS_BACK) * 1.0 / sum(A.SESSIONS_BACK),2) ELSE -1 END	ATTENT_BACK,
					CASE WHEN sum(A.GUESTS)>0 THEN round((sum(A.NEW_GUESTS) * 1.0 / sum(A.GUESTS))*100,2) ELSE -1 END			NEW_VISITORS,
					CASE WHEN sum(A.GUESTS)>0 THEN round((sum(A.GUESTS_BACK) * 1.0 / sum(A.GUESTS))*100,2) ELSE -1 END			RETURNED_VISITORS,
					CASE WHEN round((((coalesce(UNIX_TIMESTAMP(max(A.DATE_LAST)),0)-coalesce(UNIX_TIMESTAMP(min(A.DATE_FIRST)),0)) * 1.0 /86400)),0)>=1 THEN round(sum(A.GUESTS)/((coalesce(UNIX_TIMESTAMP(max(A.DATE_LAST)),0) - coalesce(UNIX_TIMESTAMP(min(A.DATE_FIRST)),0)) * 1.0 /86400),2) ELSE -1 END  VISITORS_PER_DAY,

					-- FINANCES
					round(round(sum(A.COST),2)*' . $rate . ',2)												AS COST,
					round(round(sum(A.REVENUE),2)*' . $rate . ',2)											REVENUE,
					round(round((sum(A.REVENUE)-sum(A.COST)),2)*' . $rate . ',2)							BENEFIT,
					round(round(CASE WHEN sum(A.SESSIONS)>0 THEN sum(A.COST)/sum(A.SESSIONS) ELSE 0 END,2)*' . $rate . ',2)		SESSION_COST,
					round(round(CASE WHEN sum(A.GUESTS)>0 THEN sum(A.COST)/sum(A.GUESTS) ELSE 0 END,2)*' . $rate . ',2)			VISITOR_COST,
					CASE WHEN sum(A.COST)>0 THEN round(((sum(A.REVENUE)-sum(A.COST))/sum(A.COST))*100,2) ELSE -1 END	ROI

				FROM
					b_stat_adv A
				WHERE
					' . $strSqlSearch . '
				GROUP BY
					A.' . $group . '
			';

			// period data
			$strSql_days = '
				SELECT
				A.' . $group . ',
				' . $sqlDays . '

				-- PERIOD
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.GUESTS,0)' . $strT : 'sum(A.GUESTS)') . '				GUESTS_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.C_HOSTS,0)' . $strT : 'sum(A.C_HOSTS)') . '				C_HOSTS_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.NEW_GUESTS,0)' . $strT : 'sum(A.NEW_GUESTS)') . '		NEW_GUESTS_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.FAVORITES,0)' . $strT : 'sum(A.FAVORITES)') . '			FAVORITES_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.SESSIONS,0)' . $strT : 'sum(A.SESSIONS)') . '			SESSIONS_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HITS,0)' . $strT : 'sum(A.HITS)') . '					HITS_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.GUESTS_BACK,0)' . $strT : 'sum(A.GUESTS_BACK)') . '			GUESTS_BACK_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HOSTS_BACK,0)' . $strT : 'sum(A.HOSTS_BACK)') . '			HOSTS_BACK_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.FAVORITES_BACK,0)' . $strT : 'sum(A.FAVORITES)') . '	FAVORITES_BACK_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.SESSIONS_BACK,0)' . $strT : 'sum(A.SESSIONS_BACK)') . '		SESSIONS_BACK_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(D.HITS_BACK,0)' . $strT : 'sum(A.HITS_BACK)') . '			HITS_BACK_PERIOD
				FROM
					b_stat_adv_day D
				LEFT JOIN b_stat_adv A ON (D.ADV_ID = A.ID)
				GROUP BY
					A.' . $group . '
				';

			$z = $DB->Query($strSql_days);
			while ($zr = $z->Fetch())
			{
				$arrGROUP_DAYS[$zr[$group]] = $zr;
			}
		}
		$strSql_res = $strSql;

		// HAVING filters reference SELECT aliases (computed/aggregate) which PostgreSQL does not
		// resolve in HAVING; wrap the grouped query and apply them in an outer WHERE (valid on both DBMS).
		// The outer ORDER BY targets the derived table's output columns, so the "A." alias is stripped.
		// Safe only while each ORDER BY column is a selected output alias (holds on all reachable grouped
		// paths); a $by on a non-selectable base column hard-errors on both DBMS, so $by must map to an alias.
		$strSqlOrderOuter = str_replace('A.', '', $strSqlOrder);
		$strSql = 'SELECT * FROM (' . $strSql . '
				) X
				WHERE 1=1
				' . $strSqlSearch_h . '
				' . $strSqlOrderOuter . '
				LIMIT ' . $limit . '
			';

		$res = $DB->Query($strSql);
		$is_filtered = (IsFiltered($strSqlSearch) || $strSqlSearch_h <> '' || $group || $filter_period);
		return $res;
	}

	public static function GetByID($ID)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$ID = intval($ID);
		$strSql = '
			SELECT
				A.*,
				round(A.COST,2)									AS COST,
				round(A.REVENUE,2)								REVENUE,
				' . $DB->DateToCharFunction('A.DATE_FIRST') . '		DATE_FIRST,
				' . $DB->DateToCharFunction('A.DATE_LAST') . '		DATE_LAST
			FROM
				b_stat_adv A
			WHERE
				A.ID = ' . $ID
		;
		$res = $DB->Query($strSql);
		return $res;
	}

	public static function GetEventList($ID, $by = 's_counter', $order = 'desc', $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$dayDiffAe = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'AE.DATE_STAT');
		$todayAe = $dayDiffAe . ' = 0';
		$yesterdayAe = $dayDiffAe . ' = 1';
		$befAe = $dayDiffAe . ' = 2';
		$find_group = $arFilter['GROUP'];
		$ID = intval($ID);
		$arSqlSearch = [];
		$arSqlSearch_h = [];
		$strSqlSearch_h = '';
		$filter_period = false;
		$strSqlPeriod = '';
		$strT = '';
		if (is_array($arFilter))
		{
			$date1 = $arFilter['DATE1_PERIOD'];
			$date2 = $arFilter['DATE2_PERIOD'];
			$date_from = MkDateTime(ConvertDateTime($date1, 'D.M.Y'), 'd.m.Y');
			$date_to = MkDateTime(ConvertDateTime($date2, 'D.M.Y') . ' 23:59', 'd.m.Y H:i');
			$dateFromSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_from));
			$dateToSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_to));
			if ($date1 <> '')
			{
				$filter_period = true;
				if ($date2 <> '')
				{
					$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE CASE WHEN AE.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
					$strT = ' END END)';
				}
				else
				{
					$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE ';
					$strT = ' END)';
				}
			}
			elseif ($date2 <> '')
			{
				$filter_period = true;
				$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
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
						$arSqlSearch[] = GetFilterQuery('E.ID', $val, $match);
						break;
					case 'EVENT1':
					case 'EVENT2':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.' . $key, $val, $match);
						break;
					case 'KEYWORDS':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('E.DESCRIPTION, E.NAME', $val, $match);
						break;
					case 'COUNTER_PERIOD_1':
						$arSqlSearch_h[] = "COUNTER_PERIOD>='" . intval($val) . "'";
						break;
					case 'COUNTER_PERIOD_2':
						$arSqlSearch_h[] = "COUNTER_PERIOD<='" . intval($val) . "'";
						break;
					case 'COUNTER_BACK_PERIOD_1':
						$arSqlSearch_h[] = "COUNTER_BACK_PERIOD>='" . intval($val) . "'";
						break;
					case 'COUNTER_BACK_PERIOD_2':
						$arSqlSearch_h[] = "COUNTER_BACK_PERIOD<='" . intval($val) . "'";
						break;
					case 'COUNTER_ADV_DYNAMIC_LIST':
						$arSqlSearch_h[] = "(COUNTER_PERIOD>='" . intval($val) . "' or COUNTER_BACK_PERIOD>='" . intval($val) . "')";
						break;
					case 'MONEY1':
						$arSqlSearch_h[] = "(MONEY+MONEY_BACK)>='" . roundDB($val) . "'";
						break;
					case 'MONEY2':
						$arSqlSearch_h[] = "(MONEY+MONEY_BACK)<='" . roundDB($val) . "'";
						break;
					case 'MONEY_PERIOD_1':
						$arSqlSearch_h[] = "(MONEY_PERIOD+MONEY_BACK_PERIOD)>='" . roundDB($val) . "'";
						break;
					case 'MONEY_PERIOD_2':
						$arSqlSearch_h[] = "(MONEY_PERIOD+MONEY_BACK_PERIOD)<='" . roundDB($val) . "'";
						break;
				}
			}
		}

		if ($by == 's_id')
		{
			$strSqlOrder = 'ORDER BY E.ID';
		}
		elseif ($by == 's_event1')
		{
		$strSqlOrder = 'ORDER BY E.EVENT1';
		}
		elseif ($by == 's_event2')
		{
		$strSqlOrder = 'ORDER BY E.EVENT2';
		}
		elseif ($by == 's_sort')
		{
		$strSqlOrder = 'ORDER BY C_SORT';
		}
		elseif ($by == 's_name')
		{
		$strSqlOrder = 'ORDER BY E.NAME';
		}
		elseif ($by == 's_description')
		{
		$strSqlOrder = 'ORDER BY E.DESCRIPTION';
		}
		elseif ($by == 's_counter')
		{
		$strSqlOrder = 'ORDER BY COUNTER';
		}
		elseif ($by == 's_counter_back')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BACK';
		}
		elseif ($by == 's_counter_period')
		{
	$strSqlOrder = 'ORDER BY COUNTER_PERIOD';
		}
		elseif ($by == 's_counter_back_period')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BACK_PERIOD';
		}
		elseif ($by == 's_counter_today')
		{
	$strSqlOrder = 'ORDER BY COUNTER_TODAY';
		}
		elseif ($by == 's_counter_back_today')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BACK_TODAY';
		}
		elseif ($by == 's_counter_yestoday')
		{
	$strSqlOrder = 'ORDER BY COUNTER_YESTERDAY';
		}
		elseif ($by == 's_counter_back_yestoday')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BACK_YESTERDAY';
		}
		elseif ($by == 's_counter_bef_yestoday')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BEF_YESTERDAY';
		}
		elseif ($by == 's_counter_back_bef_yestoday')
		{
	$strSqlOrder = 'ORDER BY COUNTER_BACK_BEF_YESTERDAY';
		}
		elseif ($by == 's_def')
		{
			$strSqlOrder = '
			ORDER BY
				E.C_SORT desc,
				COUNTER_TODAY desc, COUNTER_BACK_TODAY desc,
				COUNTER_YESTERDAY desc, COUNTER_BACK_YESTERDAY desc,
				COUNTER_BEF_YESTERDAY desc, COUNTER_BACK_BEF_YESTERDAY desc,
				' . ($filter_period ? 'COUNTER_PERIOD desc, COUNTER_BACK_PERIOD desc,' : '') . '
				COUNTER desc, COUNTER_BACK
			';
		}
		else
		{
			$strSqlOrder = 'ORDER BY COUNTER';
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

		$find_group = ($find_group == '') ? 'NOT_REF' : $find_group;

		$sqlDays = '
			sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)						COUNTER_TODAY,
			sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)						COUNTER_YESTERDAY,
			sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)						COUNTER_BEF_YESTERDAY,
			sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)					COUNTER_BACK_TODAY,
			sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)					COUNTER_BACK_YESTERDAY,
			sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)					COUNTER_BACK_BEF_YESTERDAY,
			' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.COUNTER,0)' . $strT : 'sum(AE.COUNTER)') . '			COUNTER_PERIOD,
			' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.COUNTER_BACK,0)' . $strT : 'sum(AE.COUNTER_BACK)') . '	COUNTER_BACK_PERIOD,

			sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)							MONEY_TODAY,
			sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)						MONEY_YESTERDAY,
			sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)						MONEY_BEF_YESTERDAY,
			sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)						MONEY_BACK_TODAY,
			sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)					MONEY_BACK_YESTERDAY,
			sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)					MONEY_BACK_BEF_YESTERDAY,
			' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.MONEY,0)' . $strT : 'sum(AE.MONEY)') . '				MONEY_PERIOD,
			' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.MONEY_BACK,0)' . $strT : 'sum(AE.MONEY_BACK)') . '		MONEY_BACK_PERIOD,
			';

		if ($find_group == 'NOT_REF') // no grouping
		{
			$strSql = '
				SELECT
					E.ID, E.EVENT1, E.EVENT2, E.C_SORT, E.NAME, E.DESCRIPTION,
					sum(AE.COUNTER) COUNTER,
					sum(AE.COUNTER_BACK) COUNTER_BACK,
					sum(AE.MONEY) MONEY,
					sum(AE.MONEY_BACK) MONEY_BACK,
					' . $sqlDays . '
					CASE WHEN length(E.NAME)>0 THEN E.NAME ELSE ' . $sqlHelper->getConcatFunction("coalesce(E.EVENT1,'')", "' / '", "coalesce(E.EVENT2,'')") . ' END AS EVENT
				FROM
					b_stat_event E,
					b_stat_adv_event_day AE
				WHERE
				' . $strSqlSearch . "
				and	E.ADV_VISIBLE = 'Y'
				and AE.ADV_ID = '" . $ID . "'
				and AE.EVENT_ID = E.ID
				GROUP BY E.ID, E.EVENT1, E.EVENT2, E.C_SORT, E.NAME, E.DESCRIPTION
				";
		}
		else
		{
			if ($find_group == 'event1')
			{
				$group = 'E.EVENT1';
			}
			else
			{
				$group = 'E.EVENT2';
			}

			$strSql = '
				SELECT
					' . $group . ',
					sum(E.C_SORT) C_SORT,
					' . $sqlDays . '
					sum(AE.COUNTER) COUNTER,
					sum(AE.COUNTER_BACK) COUNTER_BACK,
					sum(AE.MONEY) MONEY,
					sum(AE.MONEY_BACK) MONEY_BACK
				FROM
					b_stat_event E,
					b_stat_adv_event_day AE
				WHERE
				' . $strSqlSearch . "
				and	E.ADV_VISIBLE = 'Y'
				and AE.ADV_ID = '" . $ID . "'
				and AE.EVENT_ID = E.ID
				GROUP BY " . $group;
		}

		// PostgreSQL cannot reference SELECT aliases in HAVING; wrap the grouped query and
		// apply the alias-based range filters in an outer WHERE (valid on both DBMS).
		// The outer ORDER BY targets the derived table's output columns, so the "E." alias is stripped.
		// Safe only while each ORDER BY column is a selected output alias (holds on all reachable grouped
		// paths); a $by on a non-selectable base column hard-errors on both DBMS, so $by must map to an alias.
		$strSqlOrderOuter = str_replace('E.', '', $strSqlOrder);
		$strSql = 'SELECT * FROM (' . $strSql . '
			) X
			WHERE 1=1
			' . $strSqlSearch_h . '
			' . $strSqlOrderOuter . '
			LIMIT ' . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT')) . '
		';

		$res = $DB->Query($strSql);

		return $res;
	}

	public static function GetEventListByReferer($value, $arFilter)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$dayDiffAe = \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateFunction(), 'AE.DATE_STAT');
		$todayAe = $dayDiffAe . ' = 0';
		$yesterdayAe = $dayDiffAe . ' = 1';
		$befAe = $dayDiffAe . ' = 2';
		if ($arFilter['GROUP'] == 'referer1')
		{
			$group = 'A.REFERER1';
		}
		else
		{
			$group = 'A.REFERER2';
		}

		$where = '';
		$filter_period = false;
		$strSqlPeriod = '';
		$strT = '';

		if (is_array($arFilter))
		{
			$date1 = $arFilter['DATE1_PERIOD'];
			$date2 = $arFilter['DATE2_PERIOD'];
			$date_from = MkDateTime(ConvertDateTime($date1, 'D.M.Y'), 'd.m.Y');
			$date_to = MkDateTime(ConvertDateTime($date2, 'D.M.Y') . ' 23:59', 'd.m.Y H:i');
			$dateFromSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_from));
			$dateToSql = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp((int)$date_to));
			if ($date1 <> '')
			{
				$filter_period = true;
				if ($date2 <> '')
				{
					$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE CASE WHEN AE.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
					$strT = ' END END)';
				}
				else
				{
					$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT < ' . $dateFromSql . ' THEN 0 ELSE ';
					$strT = ' END)';
				}
			}
			elseif ($date2 <> '')
			{
				$filter_period = true;
				$strSqlPeriod = 'sum(CASE WHEN AE.DATE_STAT > ' . $dateToSql . ' THEN 0 ELSE ';
				$strT = ' END)';
			}
		}

		$arFilter['GROUP'] = '';
		$a = CAdv::GetList('', '', $arFilter, $is_filtered);
		if ($is_filtered)
		{
			$str_id = '0';
			while ($ar = $a->Fetch())
			{
				$str_id .= ',' . intval($ar['ID']);
			}
			$where = 'and A.ID in (' . $str_id . ')';
		}

		$strSql = '
			SELECT
				E.ID, E.EVENT1, E.EVENT2, E.C_SORT, E.NAME, E.DESCRIPTION,
				sum(AE.COUNTER)																				COUNTER,
				sum(AE.COUNTER_BACK)																		COUNTER_BACK,
				sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)					COUNTER_TODAY,
				sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)					COUNTER_YESTERDAY,
				sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.COUNTER,0) ELSE 0 END)					COUNTER_BEF_YESTERDAY,
				sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)				COUNTER_BACK_TODAY,
				sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)				COUNTER_BACK_YESTERDAY,
				sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.COUNTER_BACK,0) ELSE 0 END)				COUNTER_BACK_BEF_YESTERDAY,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.COUNTER,0)' . $strT : 'sum(AE.COUNTER)') . '		COUNTER_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.COUNTER_BACK,0)' . $strT : 'sum(AE.COUNTER_BACK)') . '	COUNTER_BACK_PERIOD,

				sum(AE.MONEY)																				MONEY,
				sum(AE.MONEY_BACK)																			MONEY_BACK,
				sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)						MONEY_TODAY,
				sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)					MONEY_YESTERDAY,
				sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.MONEY,0) ELSE 0 END)					MONEY_BEF_YESTERDAY,
				sum(CASE WHEN ' . $todayAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)					MONEY_BACK_TODAY,
				sum(CASE WHEN ' . $yesterdayAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)				MONEY_BACK_YESTERDAY,
				sum(CASE WHEN ' . $befAe . ' THEN coalesce(AE.MONEY_BACK,0) ELSE 0 END)				MONEY_BACK_BEF_YESTERDAY,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.MONEY,0)' . $strT : 'sum(AE.MONEY)') . '			MONEY_PERIOD,
				' . ($filter_period ? $strSqlPeriod . 'coalesce(AE.MONEY_BACK,0)' . $strT : 'sum(AE.MONEY_BACK)') . '	MONEY_BACK_PERIOD,

				CASE WHEN length(E.NAME)>0 THEN E.NAME ELSE ' . $sqlHelper->getConcatFunction("coalesce(E.EVENT1,'')", "' / '", "coalesce(E.EVENT2,'')") . ' END AS EVENT
			FROM
				b_stat_adv A,
				b_stat_adv_event_day AE,
				b_stat_event E
			WHERE
				1=1
				' . $where . '
			and	' . $group . "='" . $DB->ForSql($value, 255) . "'
			and AE.ADV_ID = A.ID
			and E.ID = AE.EVENT_ID
			and E.ADV_VISIBLE = 'Y'
			GROUP BY
				E.ID, E.EVENT1, E.EVENT2, E.C_SORT, E.NAME, E.DESCRIPTION
			ORDER BY
				E.C_SORT desc,
				COUNTER_TODAY desc, COUNTER_BACK_TODAY desc,
				COUNTER_YESTERDAY desc, COUNTER_BACK_YESTERDAY desc,
				COUNTER_BEF_YESTERDAY desc, COUNTER_BACK_BEF_YESTERDAY desc,
				COUNTER_PERIOD desc, COUNTER_BACK_PERIOD desc,
				COUNTER desc, COUNTER_BACK
			LIMIT " . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT')) . '
			';

		$res = $DB->Query($strSql);
		return $res;
	}

	public static function GetDynamicList($ADV_ID, $by = 's_date', $order = 'desc', &$arMaxMin = [], $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$ADV_ID = intval($ADV_ID);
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

		$strSql =	'
			SELECT
				' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT,
				EXTRACT(DAY FROM D.DATE_STAT) AS DAY,
				EXTRACT(MONTH FROM D.DATE_STAT) AS MONTH,
				EXTRACT(YEAR FROM D.DATE_STAT) AS YEAR,
				max(D.GUESTS_DAY) GUESTS,
				max(D.NEW_GUESTS) NEW_GUESTS,
				max(D.FAVORITES) FAVORITES,
				max(D.C_HOSTS_DAY) C_HOSTS,
				max(D.SESSIONS) SESSIONS,
				max(D.HITS) HITS,
				max(D.GUESTS_DAY_BACK) GUESTS_BACK,
				max(D.FAVORITES_BACK) FAVORITES_BACK,
				max(D.HOSTS_DAY_BACK) HOSTS_BACK,
				max(D.SESSIONS_BACK) SESSIONS_BACK,
				max(D.HITS_BACK) HITS_BACK
			FROM
				b_stat_adv_day D
			WHERE
				D.ADV_ID = ' . $ADV_ID . '
			' . $strSqlSearch . '
			GROUP BY
				D.ADV_ID, D.DATE_STAT
			' . $strSqlOrder . '
		';
		$res = $DB->Query($strSql);

		$strSql = '
			SELECT
				max(D.DATE_STAT)				DATE_LAST,
				min(D.DATE_STAT)				DATE_FIRST,
				EXTRACT(DAY FROM max(D.DATE_STAT))	MAX_DAY,
				EXTRACT(MONTH FROM max(D.DATE_STAT))			MAX_MONTH,
				EXTRACT(YEAR FROM max(D.DATE_STAT))			MAX_YEAR,
				EXTRACT(DAY FROM min(D.DATE_STAT))	MIN_DAY,
				EXTRACT(MONTH FROM min(D.DATE_STAT))			MIN_MONTH,
				EXTRACT(YEAR FROM min(D.DATE_STAT))			MIN_YEAR
			FROM
				b_stat_adv_day D
			WHERE
				D.ADV_ID = ' . $ADV_ID . '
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

	public static function GetDropDownList($strSqlOrder='ORDER BY REFERER1, REFERER2')
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$strSql = '
			SELECT
				ID as REFERENCE_ID,
				' . $sqlHelper->getConcatFunction("coalesce(REFERER1,'')", "' / '", "coalesce(REFERER2,'')", "' ['", $sqlHelper->castToChar('ID'), "']'") . ' as REFERENCE
			FROM
				b_stat_adv
			' . $strSqlOrder . '
			';
		$res = $DB->Query($strSql);
		return $res;
	}

	public static function GetSimpleList($by = 's_referer1', $order = 'asc', $arFilter = [])
	{
		$DB = CDatabase::GetModuleConnection('statistic');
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
						$arSqlSearch[] = GetFilterQuery('A.' . $key, $val, $match);
						break;
					case 'REFERER1':
					case 'REFERER2':
					case 'DESCRIPTION':
						$match = ($arFilter[$key . '_EXACT_MATCH'] == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery('A.' . $key, $val, $match);
						break;
				}
			}
		}

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);

		$order = ($order != 'desc' ? 'asc' : 'desc');

		if ($by == 's_id')
		{
				$strSqlOrder = 'ORDER BY A.ID ' . $order;
		}
		elseif ($by == 's_referer1')
		{
	$strSqlOrder = 'ORDER BY A.REFERER1 ' . $order . ', A.REFERER2';
		}
		elseif ($by == 's_referer2')
		{
	$strSqlOrder = 'ORDER BY A.REFERER2 ' . $order;
		}
		elseif ($by == 's_description')
		{
	$strSqlOrder = 'ORDER BY A.DESCRIPTION ' . $order;
		}
		else
		{
			$strSqlOrder = 'ORDER BY A.REFERER1 ' . $order . ', A.REFERER2';
		}

		$strSql = '
			SELECT
				A.ID,
				A.REFERER1,
				A.REFERER2,
				A.DESCRIPTION
			FROM
				b_stat_adv A
			WHERE
			' . $strSqlSearch . '
			' . $strSqlOrder . '
			LIMIT ' . intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT')) . '
			';

		$res = $DB->Query($strSql);
		$is_filtered = (IsFiltered($strSqlSearch));
		return $res;
	}
}
