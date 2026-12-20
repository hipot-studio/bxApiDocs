<?php

use Bitrix\Statistic\SearcherParamsTable;
use Bitrix\Statistic\SearcherTable;

class CAllSearcher
{
	public static function DynamicDays($SEARCHER_ID, $date1='', $date2='')
	{
		$arMaxMin = [];
		$arFilter = ['DATE1' => $date1, 'DATE2' => $date2];
		$z = CSearcher::GetDynamicList($SEARCHER_ID, '', '', $arMaxMin, $arFilter);
		$d = 0;
		while ($zr = $z->Fetch())
		{
			if (intval($zr['TOTAL_HITS']) > 0)
			{
				$d++;
			}
		}
		return $d;
	}

	// returns arrays needed to plot site indexing graph
	public static function GetGraphArray($arFilter, &$arrLegend)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$arSqlSearch = ['D.SEARCHER_ID <> 1'];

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
					case 'SEARCHER_ID':
						$arSqlSearch[] = GetFilterQuery('D.SEARCHER_ID', $val, 'N');
						break;
					case 'DATE1':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'D.DATE_STAT>=' . $DB->CharToDateFunction($val, 'SHORT');
						}
						break;
					case 'DATE2':
						if (CheckDateTime($val))
						{
							$arSqlSearch[] = 'D.DATE_STAT<=' . $DB->CharToDateFunction($val . ' 23:59:59', 'FULL');
						}
						break;
				}
			}
		}
		$arrDays = [];
		$arrLegend = [];
		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);
		$summa = $arFilter['SUMMA'] == 'Y' ? 'Y' : 'N';
		$strSql = CSearcher::GetGraphArray_SQL($strSqlSearch);

		$rsD = $DB->Query($strSql);
		while ($arD = $rsD->Fetch())
		{
			$arrDays[$arD['DATE_STAT']]['D'] = $arD['DAY'];
			$arrDays[$arD['DATE_STAT']]['M'] = $arD['MONTH'];
			$arrDays[$arD['DATE_STAT']]['Y'] = $arD['YEAR'];
			if ($summa == 'N')
			{
				$arrDays[$arD['DATE_STAT']][$arD['SEARCHER_ID']]['TOTAL_HITS'] = $arD['TOTAL_HITS'];
				$arrLegend[$arD['SEARCHER_ID']]['COUNTER_TYPE'] = 'DETAIL';
				$arrLegend[$arD['SEARCHER_ID']]['NAME'] = $arD['NAME'];
			}
			elseif ($summa == 'Y')
			{
				$arrDays[$arD['DATE_STAT']]['TOTAL_HITS'] += $arD['TOTAL_HITS'];
				$arrLegend[0]['COUNTER_TYPE'] = 'TOTAL';
			}
		}

		$color = '';
		$total = sizeof($arrLegend);
		foreach ($arrLegend as $key => $arr)
		{
			$color = GetNextRGB($color, $total);
			$arrLegend[$key]['COLOR'] = $color;
		}

		return $arrDays;
	}

	public static function GetDomainList($by = 's_id', $order = 'desc', $arFilter = [])
	{
		// Filter masks keep legacy GetFilterQuery semantics; columns are unqualified
		// because the single-table ORM query resolves them against its base table.
		$arSqlSearch = ['SEARCHER_ID <> 1'];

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
					case 'SEARCHER_ID':
						$match = (($arFilter[$key . '_EXACT_MATCH'] ?? '') == 'N' && $match_value_set) ? 'Y' : 'N';
						$arSqlSearch[] = GetFilterQuery($key, $val, $match);
						break;
					case 'DOMAIN':
					case 'VARIABLE':
						$match = (($arFilter[$key . '_EXACT_MATCH'] ?? '') == 'Y' && $match_value_set) ? 'N' : 'Y';
						$arSqlSearch[] = GetFilterQuery($key, $val, $match);
						break;
				}
			}
		}

		if ($by == 's_domain')
		{
			$orderField = 'DOMAIN';
		}
		elseif ($by == 's_variable')
		{
			$orderField = 'VARIABLE';
		}
		else
		{
			$orderField = 'ID';
		}
		$orderDir = ($order == 'asc') ? 'ASC' : 'DESC';

		$strSqlSearch = GetFilterSqlSearch($arSqlSearch);

		return new \CDBResult(
			SearcherParamsTable::query()
				->setSelect(['ID', 'DOMAIN', 'VARIABLE', 'CHAR_SET'])
				->whereExpr(str_replace('%', '%%', $strSqlSearch), [])
				->setOrder([$orderField => $orderDir])
				->exec()
		);
	}

	public static function GetByID($ID)
	{
		// fetchRaw() keeps DB values as-is (e.g. DATE_CLEANUP as a string),
		// matching the legacy "SELECT S.*" contract instead of ORM-typed values.
		$result = SearcherTable::getById(intval($ID));
		$row = $result->fetchRaw();
		$legacyResult = new \CDBResult();
		$legacyResult->InitFromArray($row === false ? [] : [$row]);

		return $legacyResult;
	}
}
