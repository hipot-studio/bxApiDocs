<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/statistic.php';

class CStatistics extends CAllStatistics
{
	public static function CleanUpTableByDate($cleanup_date, $table_name, $date_name)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		if ($cleanup_date <> '')
		{
			$stmp = MkDateTime(ConvertDateTime($cleanup_date, 'D.M.Y'), 'd.m.Y');
			if ($stmp)
			{
				$dateLiteral = $sqlHelper->convertToDbDateTime(\Bitrix\Main\Type\DateTime::createFromTimestamp($stmp));
				$strSql = 'DELETE FROM ' . $table_name . ' WHERE ' . $date_name . ' < ' . $dateLiteral;
				$DB->Query($strSql);
			}
		}
	}

	public static function GetSessionDataByMD5($GUEST_MD5)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$php_session_time = intval(ini_get('session.gc_maxlifetime'));
		$strSql = "
			SELECT
				ID,
				SESSION_DATA
			FROM
				b_stat_session_data
			WHERE
				GUEST_MD5 = '" . $DB->ForSql($GUEST_MD5) . "'
			and DATE_LAST > " . $sqlHelper->addSecondsToDateTime(-$php_session_time) . '
			LIMIT 1
			';
		$res = $DB->Query($strSql);
		return $res;
	}

	public static function CleanUpPathDynamic()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'PATH_DAYS'));
		//$STEPS = intval(COption::GetOptionString("statistic", "MAX_PATH_STEPS"));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_path
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_STAT is null
			';//STEPS removed due to insert check
			$DB->Query($strSql);
			$strSql = '
				DELETE FROM b_stat_path_adv
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_STAT is null
			';//STEPS removed due to insert check
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_path');
				self::optimizeTable($DB, 'b_stat_path_adv');
			}
		}
	}

	public static function CleanUpPathCache()
	{
		__SetNoKeepStatistics();
		if (($_SESSION['SESS_NO_AGENT_STATISTIC'] ?? '') != 'Y' && !defined('NO_AGENT_STATISTIC'))
		{
			set_time_limit(0);
			ignore_user_abort(true);
			$DB = CDatabase::GetModuleConnection('statistic');
			$sqlHelper = $DB->getConnection()->getSqlHelper();
			$php_session_time = intval(ini_get('session.gc_maxlifetime'));
			$strSql = '
				DELETE FROM b_stat_path_cache WHERE
					DATE_HIT < ' . $sqlHelper->addSecondsToDateTime(-$php_session_time) . ' or
					DATE_HIT is null
					';
			$DB->Query($strSql);
		}
		return 'CStatistics::CleanUpPathCache();';
	}

	public static function CleanUpSessionData()
	{
		__SetNoKeepStatistics();
		if (($_SESSION['SESS_NO_AGENT_STATISTIC'] ?? '') != 'Y' && !defined('NO_AGENT_STATISTIC'))
		{
			set_time_limit(0);
			ignore_user_abort(true);
			$DB = CDatabase::GetModuleConnection('statistic');
			$sqlHelper = $DB->getConnection()->getSqlHelper();
			$php_session_time = intval(ini_get('session.gc_maxlifetime'));
			$strSql = '
				DELETE FROM b_stat_session_data WHERE
					DATE_LAST < ' . $sqlHelper->addSecondsToDateTime(-$php_session_time) . ' or
					DATE_LAST is null
					';
			$DB->Query($strSql);
		}
		return 'CStatistics::CleanUpSessionData();';
	}

	public static function CleanUpSearcherDynamic()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'SEARCHER_DAYS'));
		$SID = 0;
		if ($DAYS >= 0)
		{
			$searchers = \Bitrix\Statistic\SearcherTable::getList([
				'select' => ['ID', 'DYNAMIC_KEEP_DAYS'],
			])->fetchAll();
			foreach ($searchers as $wr)
			{
				$SDAYS = ($wr['DYNAMIC_KEEP_DAYS'] === null) ? $DAYS : intval($wr['DYNAMIC_KEEP_DAYS']);
				$SID = intval($wr['ID']);
				$dayFilter = \Bitrix\Main\ORM\Query\Query::filter()
					->where('SEARCHER_ID', $SID)
					->whereExpr('%s <= ' . $sqlHelper->addDaysToDateTime(-$SDAYS), ['DATE_STAT'])
				;
				$days = \Bitrix\Statistic\SearcherDayTable::getList([
					'select' => ['ID', 'TOTAL_HITS'],
					'filter' => $dayFilter,
				]);
				while ($zr = $days->fetch())
				{
					$hits = intval($zr['TOTAL_HITS']);
					if ($hits > 0)
					{
						\Bitrix\Statistic\SearcherTable::update($SID, [
							'DATE_CLEANUP' => new \Bitrix\Main\DB\SqlExpression($DB->CurrentTimeFunction()),
							'TOTAL_HITS' => new \Bitrix\Main\DB\SqlExpression('?# + ' . $hits, 'TOTAL_HITS'),
						]);
					}
					\Bitrix\Statistic\SearcherDayTable::delete(intval($zr['ID']));
				}
			}
			if (intval($SID) > 0 && COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_searcher_day');
			}
		}
	}

	public static function CleanUpEventDynamic()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'EVENT_DYNAMIC_DAYS'));
		$EID = 0;
		if ($DAYS >= 0)
		{
			$strSql = '
				SELECT
					ID,
					' . $sqlHelper->getIsNullFunction('DYNAMIC_KEEP_DAYS', "'" . $DAYS . "'") . ' as DYNAMIC_KEEP_DAYS
				FROM
					b_stat_event
				';
			$w = $DB->Query($strSql);
			while ($wr = $w->Fetch())
			{
				$EDAYS = intval($wr['DYNAMIC_KEEP_DAYS']);
				$EID = intval($wr['ID']);
				$strSql = '
					SELECT
						ID,
						COUNTER,
						MONEY
					FROM
						b_stat_event_day
					WHERE
						EVENT_ID = ' . $EID . '
						AND DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$EDAYS, $sqlHelper->getCurrentDateFunction()) . '
				';
				$z = $DB->Query($strSql);
				while ($zr = $z->Fetch())
				{
					$ID = $zr['ID'];
					if (intval($zr['COUNTER']) > 0)
					{
						$arFields = [
							'DATE_CLEANUP' => $DB->CurrentTimeFunction(),
							'COUNTER' => 'COUNTER + ' . intval($zr['COUNTER']),
							'MONEY' => 'MONEY + ' . doubleval($zr['MONEY'])
						];
						$DB->Update('b_stat_event', $arFields, 'WHERE ID = ' . $EID);
					}
					$strSql = "DELETE FROM b_stat_event_day WHERE ID = '" . $ID . "'";
					$DB->Query($strSql);
				}
			}
			if (intval($EID) > 0 && COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_event_day');
			}
		}
	}

	public static function CleanUpAdvDynamic()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'ADV_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_adv_day
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_STAT is null
			';
			$DB->Query($strSql);
			$strSql = '
				DELETE FROM b_stat_adv_event_day
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_STAT is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_adv_day');
				self::optimizeTable($DB, 'b_stat_adv_event_day');
			}
		}
	}

	public static function CleanUpPhrases()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'PHRASES_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_phrase_list
				WHERE DATE_HIT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_HIT is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_phrase_list');
			}
		}
	}

	public static function CleanUpRefererList()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'REFERER_LIST_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_referer_list
				WHERE DATE_HIT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_HIT is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_referer_list');
			}
		}
	}

	public static function CleanUpReferer()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = COption::GetOptionString('statistic', 'REFERER_DAYS');
		$TOP = COption::GetOptionString('statistic', 'REFERER_TOP');
		$DAYS = intval($DAYS);
		if ($DAYS >= 0)
		{
			$strSql = 'SELECT ID FROM b_stat_referer ORDER BY SESSIONS desc LIMIT ' . intval($TOP);
			$z = $DB->Query($strSql);
			$str = '0';
			while ($zr = $z->Fetch())
			{
				$str .= ',' . $zr['ID'];
			}
			$strSql = '
				DELETE FROM b_stat_referer
				WHERE
					(DATE_LAST <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
					OR DATE_LAST is null)
					and ID not in (' . $str . ')
					';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_referer');
			}
		}
	}

	public static function CleanUpVisits()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$VISIT_DAYS = COption::GetOptionString('statistic', 'VISIT_DAYS');
		$VISIT_DAYS = intval($VISIT_DAYS);
		if ($VISIT_DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_page
				WHERE
					DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$VISIT_DAYS, $sqlHelper->getCurrentDateFunction()) . '
					OR DATE_STAT is null
				';
			$DB->Query($strSql);
			$strSql = '
				DELETE FROM b_stat_page_adv
				WHERE
					DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$VISIT_DAYS, $sqlHelper->getCurrentDateFunction()) . '
					OR DATE_STAT is null
				';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_page');
				self::optimizeTable($DB, 'b_stat_page_adv');
			}
		}
	}

	public static function CleanUpCities()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'CITY_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_city_day
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_city_day');
			}
		}
	}

	public static function CleanUpCountries()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'COUNTRY_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_country_day
				WHERE DATE_STAT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_STAT is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_country_day');
			}
		}
	}

	public static function CleanUpGuests()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'GUEST_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_guest
				WHERE LAST_DATE <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR LAST_DATE is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_guest');
			}
		}
	}

	public static function CleanUpSessions()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'SESSION_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_session
				WHERE DATE_LAST <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_LAST is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_session');
				self::optimizeTable($DB, 'b_stat_session_data');
			}
		}
	}

	public static function CleanUpHits()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'HIT_DAYS'));
		if ($DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_hit
				WHERE DATE_HIT <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
				OR DATE_HIT is null
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_hit');
			}
		}
	}

	public static function CleanUpSearcherHits()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'SEARCHER_HIT_DAYS'));

		$hitFilter = \Bitrix\Main\ORM\Query\Query::filter()
			->whereNull('HIT_KEEP_DAYS')
			->whereExpr('%s <= ' . $sqlHelper->addDaysToDateTime(-$DAYS), ['DATE_HIT'])
		;
		\Bitrix\Statistic\SearcherHitTable::deleteByFilter($hitFilter);

		// MySQL does not turn a correlated EXISTS into a semijoin before 8.0.16, so keep the join delete there.
		if ($DB->getConnection()->getType() === 'mysql')
		{
			$strSql = '
				DELETE sh.* FROM
				b_stat_searcher s
				STRAIGHT_JOIN b_stat_searcher_hit sh
				WHERE s.ID = sh.SEARCHER_ID
				AND s.HIT_KEEP_DAYS is not null
				AND sh.DATE_HIT <= ' . $sqlHelper->addDaysToDateTime('-s.HIT_KEEP_DAYS')
			;
		}
		else
		{
			$strSql = '
				DELETE FROM b_stat_searcher_hit x
				WHERE EXISTS (
					SELECT 1 FROM b_stat_searcher s
					WHERE s.ID = x.SEARCHER_ID
					AND s.HIT_KEEP_DAYS is not null
					AND x.DATE_HIT <= ' . $sqlHelper->addDaysToDateTime('-s.HIT_KEEP_DAYS') . '
				)
			';
		}
		$DB->Query($strSql);

		if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
		{
			self::optimizeTable($DB, 'b_stat_searcher_hit');
		}
	}

	public static function CleanUpAdvGuests()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$ADV_GUEST_DAYS = COption::GetOptionString('statistic', 'ADV_GUEST_DAYS');
		$ADV_GUEST_DAYS = intval($ADV_GUEST_DAYS);
		if ($ADV_GUEST_DAYS >= 0)
		{
			$strSql = '
				DELETE FROM b_stat_adv_guest WHERE
				(
					' . \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateTimeFunction(), 'DATE_GUEST_HIT') . '>=' . $ADV_GUEST_DAYS . ' or
					DATE_GUEST_HIT is null or
					length(' . $DB->DateToCharFunction('DATE_GUEST_HIT', 'FULL') . ')<=0
				)
				and
				(
					' . \Bitrix\Statistic\Helper\DateHelper::dayDiff($sqlHelper->getCurrentDateTimeFunction(), 'DATE_HOST_HIT') . '>=' . $ADV_GUEST_DAYS . ' or
					DATE_HOST_HIT is null or
					length(' . $DB->DateToCharFunction('DATE_HOST_HIT', 'FULL') . ')<=0
				)
			';
			$DB->Query($strSql);
			if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
			{
				self::optimizeTable($DB, 'b_stat_adv_guest');
			}
		}
	}

	public static function CleanUpEvents()
	{
		set_time_limit(0);
		ignore_user_abort(true);
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();
		$DAYS = intval(COption::GetOptionString('statistic', 'EVENTS_DAYS'));

		$strSql = '
			DELETE FROM b_stat_event_list
			WHERE KEEP_DAYS IS NULL
			AND DATE_ENTER <= ' . $sqlHelper->addDaysToDateTime(-$DAYS, $sqlHelper->getCurrentDateFunction()) . '
		';
		$DB->Query($strSql);

		// MySQL does not turn a correlated EXISTS into a semijoin before 8.0.16, so keep the join delete there.
		if ($DB->getConnection()->getType() === 'mysql')
		{
			$strSql = '
				DELETE el.* FROM
				b_stat_event e
				STRAIGHT_JOIN b_stat_event_list el
				WHERE e.ID = el.EVENT_ID
				AND e.KEEP_DAYS is not null
				AND el.DATE_ENTER <= '
					. $sqlHelper->addDaysToDateTime('-e.KEEP_DAYS', $sqlHelper->getCurrentDateFunction())
			;
		}
		else
		{
			$strSql = '
				DELETE FROM b_stat_event_list x
				WHERE EXISTS (
					SELECT 1 FROM b_stat_event e
					WHERE e.ID = x.EVENT_ID
					AND e.KEEP_DAYS is not null
					AND x.DATE_ENTER <= '
						. $sqlHelper->addDaysToDateTime('-e.KEEP_DAYS', $sqlHelper->getCurrentDateFunction()) . '
				)
			';
		}
		$DB->Query($strSql);

		if (COption::GetOptionString('statistic', 'USE_AUTO_OPTIMIZE') == 'Y')
		{
			self::optimizeTable($DB, 'b_stat_event_list');
		}
	}

	public static function SetNewDayForSite($SITE_ID=false, $HOSTS=0, $TOTAL_HOSTS=0, $SESSIONS=0, $HITS=0)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$sqlHelper = $DB->getConnection()->getSqlHelper();

		if ($SITE_ID === false)
		{
			$SITE_ID = '';
			if (!(defined('ADMIN_SECTION') && ADMIN_SECTION === true) && defined('SITE_ID'))
			{
				$SITE_ID = SITE_ID;
			}
		}
		if ($SITE_ID <> '')
		{
			$strSql = 'SELECT D.ID FROM b_stat_day_site D WHERE D.DATE_STAT=' . $sqlHelper->getCurrentDateFunction() . " AND SITE_ID = '" . $DB->ForSql($SITE_ID, 2) . "'";
			$rs = $DB->Query($strSql);
			if (!$rs->Fetch())
			{
				$arFields = [
					'DATE_STAT' => $sqlHelper->getCurrentDateFunction(),
					'SITE_ID' => "'" . $DB->ForSql($SITE_ID, 2) . "'",
					'C_HOSTS' => intval($HOSTS),
					'SESSIONS' => intval($SESSIONS),
					'HITS' => intval($HITS),
				];
				$ID = $DB->Insert('b_stat_day_site', $arFields, '', false, '', true);
			}
			//Calculate attentiveness for yesturday
			$strSql = '
				SELECT D.ID, ' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT
				FROM b_stat_day_site D
				WHERE D.DATE_STAT=' . $sqlHelper->addDaysToDateTime(-1, $sqlHelper->getCurrentDateFunction()) . "
				AND SITE_ID = '" . $DB->ForSql($SITE_ID, 2) . "'
			";
			$rs = $DB->Query($strSql);
			if ($ar = $rs->Fetch())
			{
				$arF = CSession::GetAttentiveness($ar['DATE_STAT'], $SITE_ID);
				if (is_array($arF))
				{
					$DB->Update('b_stat_day_site', $arF, "WHERE ID='" . $ar['ID'] . "'");
				}
			}
		}
	}

	public static function SetNewDay($HOSTS=0, $TOTAL_HOSTS=0, $SESSIONS=0, $HITS=0, $NEW_GUESTS=0, $GUESTS=0, $FAVORITES=0)
	{
		__SetNoKeepStatistics();
		if ((!isset($_SESSION['SESS_NO_AGENT_STATISTIC']) || $_SESSION['SESS_NO_AGENT_STATISTIC'] != 'Y') && !defined('NO_AGENT_STATISTIC'))
		{
			$DB = CDatabase::GetModuleConnection('statistic');
			$sqlHelper = $DB->getConnection()->getSqlHelper();

			$strSql = 'SELECT D.ID FROM b_stat_day D WHERE D.DATE_STAT=' . $sqlHelper->getCurrentDateFunction();
			$rs = $DB->Query($strSql);
			if (!$rs->Fetch())
			{
				$arFields = [
					'DATE_STAT' => $sqlHelper->getCurrentDateFunction(),
					'C_HOSTS' => intval($HOSTS),
					'SESSIONS' => intval($SESSIONS),
					'GUESTS' => intval($GUESTS),
					'HITS' => intval($HITS),
					'FAVORITES' => intval($FAVORITES),
					'NEW_GUESTS' => intval($NEW_GUESTS),
				];
				$ID = $DB->Insert('b_stat_day', $arFields, '', false, '', true);
			}
			//Calculate attentiveness for yesturday
			$strSql = '
				SELECT D.ID, ' . $DB->DateToCharFunction('D.DATE_STAT', 'SHORT') . ' DATE_STAT
				FROM b_stat_day D
				WHERE D.DATE_STAT=' . $sqlHelper->addDaysToDateTime(-1, $sqlHelper->getCurrentDateFunction()) . '
			';
			$rs = $DB->Query($strSql);
			if ($ar = $rs->Fetch())
			{
				$arF = CSession::GetAttentiveness($ar['DATE_STAT']);
				if (is_array($arF))
				{
					$DB->Update('b_stat_day', $arF, "WHERE ID='" . $ar['ID'] . "'");
				}
			}
		}
		return 'CStatistics::SetNewDay();';
	}

	public static function DBDateAdd($date, $days=1)
	{
		$sqlHelper = CDatabase::GetModuleConnection('statistic')->getConnection()->getSqlHelper();
		return $sqlHelper->addDaysToDateTime((int)$days, $date);
	}

	public static function DBTopSql($strSql, $nTopCount=false)
	{
		if ($nTopCount === false)
		{
			$nTopCount = intval(COption::GetOptionString('statistic', 'RECORDS_LIMIT'));
		}
		else
		{
			$nTopCount = intval($nTopCount);
		}
		if ($nTopCount > 0)
		{
			return str_replace('/*TOP*/', '', $strSql) . "\nLIMIT " . $nTopCount;
		}
		else
		{
			return str_replace('/*TOP*/', '', $strSql);
		}
	}

	public static function DBFirstDate($strSql)
	{
		return 'coalesce(' . $strSql . ",'1980-01-01')";
	}

	public static function DBDateDiff($date1, $date2)
	{
		return 'UNIX_TIMESTAMP(' . $date1 . ')-UNIX_TIMESTAMP(' . $date2 . ')';
	}

	private static function optimizeTable($DB, $tableName)
	{
		if ($DB->getConnection()->getType() === 'pgsql')
		{
			$DB->Query('VACUUM (ANALYZE) ' . $tableName);
		}
		else
		{
			$DB->Query('OPTIMIZE TABLE ' . $tableName);
		}
	}
}
