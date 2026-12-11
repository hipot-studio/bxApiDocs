<?php

function perfmonErrorHandler($errno, $errstr, $errfile, $errline)
{
	global $perfmonErrors;
	//if(count($perfmonErrors) > 100)
	//	return false;
	static $arExclude = [
		'/modules/main/classes/general/cache.php:150' => true,
	];
	$uni_file_name = str_replace('\\', '/', mb_substr($errfile, mb_strlen($_SERVER['DOCUMENT_ROOT'] . BX_ROOT)));
	$bRecord = false;
	switch ($errno)
	{
	case E_WARNING:
		$bRecord = true;
		break;
	case E_NOTICE:
		if (
			(mb_strpos($errstr, 'Undefined index:') === false)
			&& (mb_strpos($errstr, 'Undefined offset:') === false)
			&& !array_key_exists($uni_file_name . ':' . $errline, $arExclude)
		)
		{
			$bRecord = true;
		}
		break;
	default:
		break;
	}
	if ($bRecord)
	{
		$perfmonErrors[] = [
			'ERRNO' => $errno,
			'ERRSTR' => $errstr,
			'ERRFILE' => $errfile,
			'ERRLINE' => $errline,
		];
	}
	//Continue with default handling
	return false;
}

function perfmonAgentLog(array $arAgent, string $type, $result = null, $e = null): void
{
	if ($type === 'start')
	{
		CPerfomanceKeeper::logAgentStart($arAgent);
	}
	elseif ($type === 'finish')
	{
		CPerfomanceKeeper::logAgentFinish($arAgent, $e);
	}
	elseif ($type === 'error')
	{
		CPerfomanceKeeper::logAgentFinish($arAgent, false);
	}
	else
	{
		// not_callable: the core flagged the agent's result as suspicious. This phase
		// arrives after finish, so downgrade the already-recorded run to unsuccessful.
		// Any unexpected phase falls back to dropping the still-open run.
		CPerfomanceKeeper::logAgentNotCallable($arAgent);
	}
}

class CPerfomanceKeeper
{
	// Agent currently between start and finish (null when none); see perfmonAgentLog().
	public static ?array $agentPending = null;

	// Captured agent runs (timing + tracker key range) awaiting the trailing writer.
	public static array $agentRuns = [];

	// Hit row id saved by writeToDatabase() so the trailing writer can attach agents.
	public static int $agentHitId = 0;

	public static function OnPageStart()
	{
		if (!defined('PERFMON_STOP'))
		{
			$end_time = COption::GetOptionInt('perfmon', 'end_time');
			if (time() > $end_time)
			{
				CPerfomanceKeeper::SetActive(false);
				if (COption::GetOptionString('perfmon', 'total_mark_value', '') == 'measure')
				{
					COption::SetOptionString('perfmon', 'total_mark_value', 'calc');
				}
			}
			else
			{
				self::setDebugModeOn();

				if (COption::GetOptionString('perfmon', 'agent_log') === 'Y')
				{
					// Early definition for cron agents (check_agents=N run before the epilog).
					self::defineAgentLogFunction();
				}

				global $perfmonErrors;
				$perfmonErrors = [];
				if (COption::GetOptionString('perfmon', 'warning_log') === 'Y')
				{
					set_error_handler('perfmonErrorHandler');
				}
			}
		}
	}

	public static function setDebugModeOn()
	{
		global $DB, $APPLICATION;

		define('PERFMON_STARTED', $DB->ShowSqlStat . '|' . \Bitrix\Main\Data\Cache::getShowCacheStat() . '|' . $APPLICATION->ShowIncludeStat);

		$DB->ShowSqlStat = true;
		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();
		$connection->startTracker();

		\Bitrix\Main\Data\Cache::setShowCacheStat(COption::GetOptionString('perfmon', 'cache_log') === 'Y');
		$APPLICATION->ShowIncludeStat = true;
	}

	public static function restoreDebugMode()
	{
		global $DB, $APPLICATION;

		$toRestore = explode('|', constant('PERFMON_STARTED'));

		$DB->ShowSqlStat = $toRestore[0];

		\Bitrix\Main\Data\Cache::setShowCacheStat($toRestore[1]);
		$APPLICATION->ShowIncludeStat = $toRestore[2];
	}

	public static function OnEpilog()
	{
		if (defined('PERFMON_STARTED'))
		{
			self::restoreDebugMode();
		}
	}

	public static function OnBeforeAfterEpilog()
	{
		if (defined('PERFMON_STARTED'))
		{
			global $DB;
			$DB->ShowSqlStat = true;
		}
	}

	public static function OnAfterAfterEpilog()
	{
		if (defined('PERFMON_STARTED'))
		{
			self::restoreDebugMode();
			CPerfomanceKeeper::writeToDatabase();
			self::setupAgentLogging();
		}
	}

	public static function writeToDatabase()
	{
		$START_EXEC_CURRENT_TIME = microtime();

		global $DB, $APPLICATION;
		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();

		$connection->stopTracker();
		$DB->ShowSqlStat = false;
		if ($connection->getTracker())
		{
			$arQueryDebug = $connection->getTracker()->getQueries();
		}
		else
		{
			$arQueryDebug = [];
		}
		$arIncludeDebug = $APPLICATION->arIncludeDebug;

		$cache_log = COption::GetOptionString('perfmon', 'cache_log') === 'Y';
		$large_cache_log = COption::GetOptionString('perfmon', 'large_cache_log') === 'Y';
		$large_cache_size = floatval(COption::GetOptionString('perfmon', 'large_cache_size')) * 1024;
		$sql_log = COption::GetOptionString('perfmon', 'sql_log') === 'Y';
		$slow_sql_log = COption::GetOptionString('perfmon', 'slow_sql_log') === 'Y';
		$slow_sql_time = floatval(COption::GetOptionString('perfmon', 'slow_sql_time'));

		if ($slow_sql_log)
		{
			self::removeQueries($arQueryDebug, $arIncludeDebug, $slow_sql_time, $cache_log);
		}

		$query_count = 0;
		$query_time = 0.0;
		if ($sql_log)
		{
			self::countQueries($query_count, $query_time, $arQueryDebug, $arIncludeDebug);
		}

		$comps_count = 0;
		$comps_time = 0.0;
		if ($sql_log || $cache_log)
		{
			self::countComponents($comps_count, $comps_time, $arIncludeDebug);
		}

		$cache_count = [];
		if ($cache_log)
		{
			/** @var \Bitrix\Main\Diag\CacheTracker $arCacheDebug */
			$arCacheDebug = \Bitrix\Main\Diag\CacheTracker::getCacheTracking();

			if ($large_cache_log)
			{
				self::removeCaches($large_cache_size, $arCacheDebug, $arIncludeDebug);
			}

			self::countCache($arCacheDebug, $cache_count);
			foreach ($arIncludeDebug as $ar)
			{
				if (array_key_exists('REL_PATH', $ar))
				{
					self::countCache($ar['CACHE'], $cache_count);
				}
			}
		}

		if ($_SERVER['SCRIPT_NAME'] == '/bitrix/urlrewrite.php' && isset($_SERVER['REAL_FILE_PATH']))
		{
			$SCRIPT_NAME = $_SERVER['REAL_FILE_PATH'];
		}
		elseif ($_SERVER['SCRIPT_NAME'] == '/404.php' && isset($_SERVER['REAL_FILE_PATH']))
		{
			$SCRIPT_NAME = $_SERVER['REAL_FILE_PATH'];
		}
		else
		{
			$SCRIPT_NAME = $_SERVER['SCRIPT_NAME'];
		}

		$arFields = [
			'~DATE_HIT' => $DB->GetNowFunction(),
			'IS_ADMIN' => defined('ADMIN_SECTION') ? 'Y' : 'N',
			'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? '',
			'SERVER_NAME' => $_SERVER['SERVER_NAME'] ?? '',
			'SERVER_PORT' => $_SERVER['SERVER_PORT'] ?? '',
			'SCRIPT_NAME' => $SCRIPT_NAME,
			'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? '',
			'INCLUDED_FILES' => function_exists('get_included_files') ? count(get_included_files()) : false,
			'MEMORY_PEAK_USAGE' => function_exists('memory_get_peak_usage') ? memory_get_peak_usage() : false,
			'CACHE_TYPE' => COption::GetOptionString('main', 'component_cache_on', 'Y') == 'Y' ? 'Y' : 'N',
			'~CACHE_SIZE' => intval($GLOBALS['CACHE_STAT_BYTES']),
			'~CACHE_COUNT_R' => intval($cache_count['R'] ?? 0),
			'~CACHE_COUNT_W' => intval($cache_count['W'] ?? 0),
			'~CACHE_COUNT_C' => intval($cache_count['C'] ?? 0),
			'QUERIES' => $query_count,
			'~QUERIES_TIME' => $query_time,
			'SQL_LOG' => $sql_log ? 'Y' : 'N',
			'COMPONENTS' => $comps_count,
			'~COMPONENTS_TIME' => $comps_time,
			'~MENU_RECALC' => $APPLICATION->_menu_recalc_counter,
		];
		CPerfomanceKeeper::SetPageTimes($START_EXEC_CURRENT_TIME, $arFields);

		if ($query_count || $comps_count || $cache_count)
		{
			$HIT_ID = $DB->Add('b_perf_hit', $arFields);
		}
		else
		{
			$HIT_ID = false;
		}

		self::$agentHitId = (int)$HIT_ID;

		$NN = 0;
		if ($HIT_ID && $cache_log)
		{
			self::saveCaches($HIT_ID, false, $arCacheDebug, $NN);
		}

		if ($HIT_ID && $sql_log)
		{
			if (is_array($arQueryDebug))
			{
				self::saveQueries($HIT_ID, false, $arQueryDebug);
			}
		}

		if ($HIT_ID && ($sql_log || $cache_log))
		{
			foreach ($arIncludeDebug as $ii => $ar)
			{
				if (!array_key_exists('REL_PATH', $ar))
				{
					continue;
				}

				$cache_count = [];
				if ($cache_log)
				{
					self::countCache($ar['CACHE'], $cache_count);
				}

				$arFields = [
					'HIT_ID' => $HIT_ID,
					'NN' => $ii,
					'CACHE_TYPE' => $ar['CACHE_TYPE'],
					'~CACHE_SIZE' => intval($ar['CACHE_SIZE']),
					'~CACHE_COUNT_R' => intval($cache_count['R'] ?? 0),
					'~CACHE_COUNT_W' => intval($cache_count['W'] ?? 0),
					'~CACHE_COUNT_C' => intval($cache_count['C'] ?? 0),
					'COMPONENT_TIME' => $ar['TIME'],
					'QUERIES' => $ar['QUERY_COUNT'],
					'QUERIES_TIME' => $ar['QUERY_TIME'],
					'COMPONENT_NAME' => $ar['REL_PATH'],
				];
				$COMP_ID = $DB->Add('b_perf_component', $arFields);

				if ($sql_log && is_array($ar['QUERIES']))
				{
					self::saveQueries($HIT_ID, $COMP_ID, $ar['QUERIES']);
				}

				if ($cache_log && is_array($ar['CACHE']))
				{
					self::saveCaches($HIT_ID, $COMP_ID, $ar['CACHE'], $NN);
				}
			}
		}

		global $perfmonErrors;
		if ($HIT_ID && (count($perfmonErrors) > 0))
		{
			foreach ($perfmonErrors as $arError)
			{
				$arError['HIT_ID'] = $HIT_ID;
				$DB->Add('b_perf_error', $arError);
			}
		}
	}

	public static function SetPageTimes($START_EXEC_CURRENT_TIME, &$arFields)
	{
		list($usec, $sec) = explode(' ', $START_EXEC_CURRENT_TIME);
		$CURRENT_TIME = (float)$sec + (float)$usec;

		if (defined('START_EXEC_PROLOG_BEFORE_1'))
		{
			$PROLOG_BEFORE_1 = START_EXEC_PROLOG_BEFORE_1;

			if (defined('START_EXEC_AGENTS_1') && defined('START_EXEC_AGENTS_2'))
			{
				$arFields['~AGENTS_TIME'] = START_EXEC_AGENTS_2 - START_EXEC_AGENTS_1;
			}
			else
			{
				$arFields['~AGENTS_TIME'] = 0;
			}

			if (defined('START_EXEC_EVENTS_1') && defined('START_EXEC_EVENTS_2'))
			{
				$arFields['~EVENTS_TIME'] = START_EXEC_EVENTS_2 - START_EXEC_EVENTS_1;
			}
			else
			{
				$arFields['~EVENTS_TIME'] = 0;
			}

			if (defined('START_EXEC_PROLOG_AFTER_1') && defined('START_EXEC_PROLOG_AFTER_2'))
			{
				$PROLOG_AFTER_1 = START_EXEC_PROLOG_AFTER_1;
				$PROLOG_AFTER_2 = START_EXEC_PROLOG_AFTER_2;
				$arFields['~PROLOG_AFTER_TIME'] = $PROLOG_AFTER_2 - $PROLOG_AFTER_1;

				$arFields['~PROLOG_BEFORE_TIME'] = $PROLOG_AFTER_1 - $PROLOG_BEFORE_1;

				$arFields['~PROLOG_TIME'] = round($PROLOG_AFTER_2 - $PROLOG_BEFORE_1 - $arFields['~AGENTS_TIME'], 4);

				if (defined('START_EXEC_EPILOG_BEFORE_1'))
				{
					$EPILOG_BEFORE_1 = START_EXEC_EPILOG_BEFORE_1;

					$arFields['~WORK_AREA_TIME'] = $EPILOG_BEFORE_1 - $PROLOG_AFTER_2;

					if (defined('START_EXEC_EPILOG_AFTER_1'))
					{
						$EPILOG_AFTER_1 = START_EXEC_EPILOG_AFTER_1;
						$arFields['~EPILOG_BEFORE_TIME'] = $EPILOG_AFTER_1 - $EPILOG_BEFORE_1;
						$arFields['~EPILOG_AFTER_TIME'] = $CURRENT_TIME - $EPILOG_AFTER_1 - $arFields['~EVENTS_TIME'];
					}
					else
					{
						$arFields['~EPILOG_BEFORE_TIME'] = 0;
						$arFields['~EPILOG_AFTER_TIME'] = 0;
					}

					$arFields['~EPILOG_TIME'] = $CURRENT_TIME - $EPILOG_BEFORE_1;
				}
				else
				{
					$arFields['~WORK_AREA_TIME'] = $CURRENT_TIME - $PROLOG_AFTER_2;
					$arFields['~EPILOG_BEFORE_TIME'] = 0;
					$arFields['~EPILOG_AFTER_TIME'] = 0;
					$arFields['~EPILOG_TIME'] = 0;
				}
			}

			$arFields['~PAGE_TIME'] = $CURRENT_TIME - $PROLOG_BEFORE_1;
		}
		else
		{
			$arFields['~PAGE_TIME'] = $CURRENT_TIME - START_EXEC_TIME;
		}
	}

	public static function removeQueries(&$arQueryDebug, &$arIncludeDebug, $slow_sql_time, $preserveComponents = false)
	{
		if (is_array($arQueryDebug))
		{
			foreach ($arQueryDebug as $i => $arQueryInfo)
			{
				if ($arQueryInfo['TIME'] < $slow_sql_time)
				{
					unset($arQueryDebug[$i]);
				}
			}
		}

		if (is_array($arIncludeDebug))
		{
			foreach ($arIncludeDebug as $i => $ar)
			{
				if (array_key_exists('REL_PATH', $ar) && is_array($ar['QUERIES']))
				{
					foreach ($ar['QUERIES'] as $N => $arQueryInfo)
					{
						if ($arQueryInfo['TIME'] < $slow_sql_time)
						{
							unset($arIncludeDebug[$i]['QUERIES'][$N]);
						}
					}

					if (!$preserveComponents)
					{
						if (empty($arIncludeDebug[$i]['QUERIES']))
						{
							unset($arIncludeDebug[$i]);
						}
					}
				}
				else
				{
					if (!$preserveComponents)
					{
						unset($arIncludeDebug[$i]);
					}
				}
			}
		}
	}

	public static function countQueries(&$query_count, &$query_time, $arQueryDebug, $arIncludeDebug)
	{
		$query_count = 0;
		$query_time = 0.0;

		if (is_array($arQueryDebug))
		{
			foreach ($arQueryDebug as $arQueryInfo)
			{
				$query_count++;
				$query_time += $arQueryInfo['TIME'];
			}
		}

		foreach ($arIncludeDebug as $ar)
		{
			if (array_key_exists('REL_PATH', $ar) && is_array($ar['QUERIES']))
			{
				foreach ($ar['QUERIES'] as $arQueryInfo)
				{
					$query_count++;
					$query_time += $arQueryInfo['TIME'];
				}
			}
		}
	}

	public static function countComponents(&$comps_count, &$comps_time, $arIncludeDebug)
	{
		$comps_count = 0;
		$comps_time = 0.0;

		foreach ($arIncludeDebug as $ar)
		{
			if (array_key_exists('REL_PATH', $ar))
			{
				$comps_count++;
				$comps_time += $ar['TIME'];
			}
		}
	}

	public static function removeCaches($large_cache_size, &$arCacheDebug, &$arIncludeDebug)
	{
		if (is_array($arCacheDebug))
		{
			foreach ($arCacheDebug as $i => $arCacheInfo)
			{
				if (
					(
						$arCacheInfo['cache_size'] > 0
						&& $arCacheInfo['cache_size'] < $large_cache_size
					) || (
						$arCacheInfo['operation'] != 'W'
						&& $arCacheInfo['operation'] != 'R'
					)
				)
				{
					unset($arCacheDebug[$i]);
				}
			}
		}

		if (is_array($arIncludeDebug))
		{
			foreach ($arIncludeDebug as $i => $ar)
			{
				if (array_key_exists('REL_PATH', $ar) && isset($ar['CACHE']) && is_array($ar['CACHE']))
				{
					foreach ($ar['CACHE'] as $N => $arCacheInfo)
					{
						if (
							(
								$arCacheInfo['cache_size'] > 0
								&& $arCacheInfo['cache_size'] < $large_cache_size
							) || (
								$arCacheInfo['operation'] != 'W'
								&& $arCacheInfo['operation'] != 'R'
							)
						)
						{
							unset($arIncludeDebug[$i]['CACHE'][$N]);
						}
					}
				}
			}
		}
	}

	public static function countCache($arCacheDebug, &$cache_count)
	{
		if (is_array($arCacheDebug))
		{
			foreach ($arCacheDebug as $arCacheInfo)
			{
				if (isset($cache_count[$arCacheInfo['operation']]))
				{
					$cache_count[$arCacheInfo['operation']]++;
				}
				else
				{
					$cache_count[$arCacheInfo['operation']] = 1;
				}
			}
		}
	}

	public static function findCaller($trace, &$module_id, &$comp_id)
	{
		$module_id = false;
		$comp_id = false;
		foreach ($trace as $arCallInfo)
		{
			if (array_key_exists('file', $arCallInfo))
			{
				$file = mb_strtolower(str_replace('\\', '/', $arCallInfo['file']));

				if (
					!$module_id
					&& !preg_match('/\\/(database|cache|managedcache)\\.php$/', $file)
				)
				{
					$match = [];
					if (preg_match('#.*/bitrix/modules/(.+?)/#', $file, $match))
					{
						$module_id = $match[1];
					}
				}

				$match = [];
				if (
					!$comp_id
					&& preg_match('#.*/(?:bitrix|install)/components/(.+?)/(.+?)/#', $file, $match)
				)
				{
					$comp_id = $match[1] . ':' . $match[2];
				}

				if ($module_id && $comp_id)
				{
					break;
				}
			}
		}
	}

	private static function formatStartTime($value): ?string
	{
		if ($value === null || !is_numeric($value))
		{
			return null;
		}

		$value = (float)$value;
		if ($value <= 0 || !is_finite($value))
		{
			return null;
		}

		// A string keeps microseconds: a plain float field is cut by $DB->Add (precision 14).
		return sprintf('%.6F', $value);
	}

	public static function saveQueries($HIT_ID, $COMP_ID, $arQueryDebug, $AGENT_ID = false)
	{
		global $DB;

		static $hitCounters = [];
		$hitCounters[$HIT_ID] ??= 0;

		foreach ($arQueryDebug as $arQueryInfo)
		{
			self::findCaller($arQueryInfo['TRACE'], $module_id, $comp_id);

			$arFields = [
				'HIT_ID' => $HIT_ID,
				'COMPONENT_ID' => $COMP_ID,
				'NN' => ++$hitCounters[$HIT_ID],
				'QUERY_TIME' => $arQueryInfo['TIME'],
				'NODE_ID' => intval($arQueryInfo['NODE_ID']),
				'MODULE_NAME' => $module_id,
				'COMPONENT_NAME' => $comp_id,
				'SQL_TEXT' => $arQueryInfo['QUERY'],
				'SELECTED_ROWS' => $arQueryInfo->getSelectedRowsCount(),
				'SELECTED_FIELDS' => $arQueryInfo->getSelectedFieldsCount(),
				'FETCHED_ROWS' => $arQueryInfo->getFetchedRowsCount(),
				'FETCHED_LENGTH' => $arQueryInfo->getLength(),
				'HAS_BIG_FIELDS' => $arQueryInfo->hasBigFields() ? 'Y' : 'N',
			];

			if ($AGENT_ID)
			{
				$arFields['AGENT_ID'] = (int)$AGENT_ID;
			}

			$startTime = self::formatStartTime(
				method_exists($arQueryInfo, 'getQueryStartTime') ? $arQueryInfo->getQueryStartTime() : null
			);
			if ($startTime !== null)
			{
				$arFields['~START_TIME'] = $startTime;
			}

			$SQL_ID = $DB->Add('b_perf_sql', $arFields, ['SQL_TEXT']);

			if ($SQL_ID && COption::GetOptionString('perfmon', 'sql_backtrace') === 'Y')
			{
				$pl = mb_strlen(rtrim($_SERVER['DOCUMENT_ROOT'], '/'));
				foreach ($arQueryInfo['TRACE'] as $i => $arCallInfo)
				{
					$DB->Add('b_perf_sql_backtrace', [
						'ID' => 1,
						'SQL_ID' => $SQL_ID,
						'NN' => $i,
						'FILE_NAME' => mb_substr($arCallInfo['file'], $pl),
						'LINE_NO' => $arCallInfo['line'],
						'CLASS_NAME' => $arCallInfo['class'],
						'FUNCTION_NAME' => $arCallInfo['function'],
					]);
				}
			}
		}
	}

	public static function saveCaches($HIT_ID, $COMP_ID, $arCacheDebug, &$NN)
	{
		global $DB;

		foreach ($arCacheDebug as $arCacheInfo)
		{
			self::findCaller($arCacheInfo['TRACE'], $module_id, $comp_id);

			$arFields = [
				'HIT_ID' => $HIT_ID,
				'COMPONENT_ID' => $COMP_ID,
				'NN' => ++$NN,
				'CACHE_SIZE' => $arCacheInfo['cache_size'],
				'OP_MODE' => $arCacheInfo['operation'],
				'MODULE_NAME' => $module_id,
				'COMPONENT_NAME' => $comp_id,
				'BASE_DIR' => $arCacheInfo['basedir'],
				'INIT_DIR' => $arCacheInfo['initdir'],
				'FILE_NAME' => $arCacheInfo['filename'],
				'FILE_PATH' => $arCacheInfo['path'],
			];

			$startTime = self::formatStartTime($arCacheInfo['time'] ?? null);
			if ($startTime !== null)
			{
				$arFields['~START_TIME'] = $startTime;
			}

			$DB->Add('b_perf_cache', $arFields);
		}
	}

	public static function IsActive()
	{
		$bActive = false;
		foreach (GetModuleEvents('main', 'OnPageStart', true) as $arEvent)
		{
			if (isset($arEvent['TO_MODULE_ID']) && $arEvent['TO_MODULE_ID'] == 'perfmon')
			{
				$bActive = true;
				break;
			}
		}
		return $bActive;
	}

	public static function SetActive($bActive = false, $end_time = 0)
	{
		if ($bActive)
		{
			if (!CPerfomanceKeeper::IsActive())
			{
				RegisterModuleDependences('main', 'OnPageStart', 'perfmon', 'CPerfomanceKeeper', 'OnPageStart', '1');
				RegisterModuleDependences('main', 'OnEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnEpilog', '1000');
				RegisterModuleDependences('main', 'OnAfterEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnBeforeAfterEpilog', '1');
				RegisterModuleDependences('main', 'OnAfterEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnAfterAfterEpilog', '1000');
				RegisterModuleDependences('main', 'OnLocalRedirect', 'perfmon', 'CPerfomanceKeeper', 'OnAfterAfterEpilog', '1000');
			}
			COption::SetOptionInt('perfmon', 'end_time', $end_time);
		}
		else
		{
			if (CPerfomanceKeeper::IsActive())
			{
				UnRegisterModuleDependences('main', 'OnPageStart', 'perfmon', 'CPerfomanceKeeper', 'OnPageStart');
				UnRegisterModuleDependences('main', 'OnEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnEpilog');
				UnRegisterModuleDependences('main', 'OnAfterEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnBeforeAfterEpilog');
				UnRegisterModuleDependences('main', 'OnAfterEpilog', 'perfmon', 'CPerfomanceKeeper', 'OnAfterAfterEpilog');
				UnRegisterModuleDependences('main', 'OnLocalRedirect', 'perfmon', 'CPerfomanceKeeper', 'OnAfterAfterEpilog');
			}
		}
	}

	public static function logAgentStart(array $arAgent): void
	{
		// A previous run without finish is discarded: only closed runs are logged.
		self::$agentPending = null;

		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();
		$tracker = $connection->getTracker();

		self::$agentPending = [
			'MAIN_AGENT_ID' => (int)$arAgent['ID'],
			'AGENT_NAME' => $arAgent['NAME'],
			'MODULE_ID' => $arAgent['MODULE_ID'],
			'startMicro' => microtime(true),
			'startKey' => $tracker ? $tracker->getCounter() : null,
		];
	}

	public static function logAgentFinish(array $arAgent, $e = null): void
	{
		$pending = self::$agentPending;
		if ($pending === null || $pending['MAIN_AGENT_ID'] !== (int)$arAgent['ID'])
		{
			return;
		}

		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();
		$tracker = $connection->getTracker();

		$pending['duration'] = microtime(true) - $pending['startMicro'];
		$pending['endKey'] = $tracker ? $tracker->getCounter() : $pending['startKey'];
		$pending['success'] = ($e === false) ? 'N' : 'Y';

		self::$agentRuns[] = $pending;
		self::$agentPending = null;
	}

	public static function logAgentNotCallable(array $arAgent): void
	{
		// finish already recorded this run just before not_callable; mark it unsuccessful.
		$lastKey = array_key_last(self::$agentRuns);
		if ($lastKey !== null && self::$agentRuns[$lastKey]['AGENT_ID'] === (int)$arAgent['ID'])
		{
			self::$agentRuns[$lastKey]['success'] = 'N';
		}
		else
		{
			// finish did not arrive (or an unexpected phase): drop the still-open run.
			self::$agentPending = null;
		}
	}

	public static function setupAgentLogging(): void
	{
		if (COption::GetOptionString('perfmon', 'agent_log') !== 'Y' || self::$agentHitId <= 0)
		{
			return;
		}

		self::defineAgentLogFunction();

		$checkAgents = COption::GetOptionString('main', 'check_agents', 'Y') === 'Y';
		$sqlLog = COption::GetOptionString('perfmon', 'sql_log') === 'Y';
		if ($checkAgents && $sqlLog)
		{
			// Fresh key window: agent SQL runs later (background job), after the hit snapshot.
			/** @var \Bitrix\Main\DB\Connection $connection */
			$connection = \Bitrix\Main\Application::getConnection();
			$connection->startTracker(true);
		}

		\Bitrix\Main\Application::getInstance()->addBackgroundJob(
			['CPerfomanceKeeper', 'writeAgentsToDatabase'],
			[],
			\Bitrix\Main\Application::JOB_PRIORITY_LOW - 2
		);
	}

	public static function writeAgentsToDatabase(): void
	{
		global $DB;

		/** @var \Bitrix\Main\DB\Connection $connection */
		$connection = \Bitrix\Main\Application::getConnection();

		// No hit row to attach agents to: just close the tracker window.
		if (self::$agentHitId <= 0)
		{
			$connection->stopTracker();

			return;
		}

		$threshold = (float)COption::GetOptionString('perfmon', 'slow_agent_time');
		$sqlLog = COption::GetOptionString('perfmon', 'sql_log') === 'Y';
		// Cron mode (check_agents=N): agents ran before the epilog, so their SQL is already
		// stored as hit rows; per-row AGENT_ID is not set and rows are not duplicated.
		$cron = COption::GetOptionString('main', 'check_agents', 'Y') !== 'Y';

		$tracker = $connection->getTracker();
		$all = $tracker ? $tracker->getQueries() : [];

		foreach (self::$agentRuns as $run)
		{
			// Only slow agents (over the threshold) are materialized.
			if ($run['duration'] < $threshold)
			{
				continue;
			}

			$hasRange = $run['startKey'] !== null && $run['endKey'] > $run['startKey'];
			$slice = $hasRange ? array_slice($all, $run['startKey'], $run['endKey'] - $run['startKey']) : [];

			$sqlCount = count($slice);
			$sqlTime = 0.0;
			foreach ($slice as $query)
			{
				$sqlTime += $query['TIME'];
			}

			$agentRecordId = $DB->Add('b_perf_agent', [
				'HIT_ID' => self::$agentHitId,
				'MAIN_AGENT_ID' => $run['MAIN_AGENT_ID'],
				'AGENT_NAME' => $run['AGENT_NAME'],
				'MODULE_ID' => $run['MODULE_ID'],
				'DURATION' => $run['duration'],
				'QUERIES' => $sqlCount,
				'~QUERIES_TIME' => $sqlTime,
				'SUCCESS' => $run['success'],
				'~DATE_LOG' => $DB->GetNowFunction(),
			]);

			if ($sqlLog && !$cron && $slice)
			{
				self::saveQueries(self::$agentHitId, false, $slice, $agentRecordId);
			}
		}

		$connection->stopTracker();
	}

	private static function defineAgentLogFunction(): void
	{
		if (!defined('BX_AGENTS_LOG_FUNCTION'))
		{
			define('BX_AGENTS_LOG_FUNCTION', 'perfmonAgentLog');
		}
	}
}
