<?php

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/keepstatistic.php';

IncludeModuleLangFile(__FILE__);

class CAllStatistics extends CKeepStatistics
{
	public static function GetAdvGuestHost($ADV_ID, $GUEST_ID, $IP_NUMBER, $BACK='')
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$ADV_ID = intval($ADV_ID);
		$GID = intval($GUEST_ID);

		$strSql = '
			SELECT
				count(1) ADV_HOSTS,
				' . $DB->DateToCharFunction('max(DATE_HOST_HIT)', 'SHORT') . ' MAX_DATE_HOST_HIT
			FROM	b_stat_adv_guest
			WHERE	ADV_ID = ' . $ADV_ID . " and IP_NUMBER='" . $DB->ForSQL($IP_NUMBER) . "'
			" . $BACK . '
		';
		$rsResult = $DB->Query($strSql);
		if (!($arHost = $rsResult->Fetch()))
		{
			$arHost = ['ADV_HOSTS' => 0,'MAX_DATE_HOST_HIT' => false];
		}

		$strSql = '
			SELECT
				count(1) ADV_GUESTS,
				' . $DB->DateToCharFunction('max(DATE_GUEST_HIT)', 'SHORT') . ' MAX_DATE_GUEST_HIT
			FROM	b_stat_adv_guest
			WHERE	ADV_ID = ' . $ADV_ID . ' and GUEST_ID = ' . $GID . '
			' . $BACK . '
		';
		$rsResult = $DB->Query($strSql);
		if (!($arGuest = $rsResult->Fetch()))
		{
			$arGuest = ['ADV_GUESTS' => 0,'MAX_DATE_GUEST_HIT' => false];
		}

		$rsResult = new CDBResult;
		$rsResult->InitFromArray([array_merge($arGuest, $arHost)]);
		return $rsResult;
	}

	public static function StartBuffer()
	{
		/** @var CMain $APPLICATION */
		/** @var CUser $USER */
		global $APPLICATION, $USER;

		if (defined('ADMIN_SECTION') && (ADMIN_SECTION === true))
		{
			return;
		}

		if (!(($USER->IsAuthorized() || $APPLICATION->ShowPanel === true) && $APPLICATION->ShowPanel !== false))
		{
			return;
		}

		if (isset($_GET['show_link_stat']))
		{
			if ($_GET['show_link_stat'] == 'Y')
			{
				$_SESSION['SHOW_LINK_STAT'] = 'Y';
			}
			elseif ($_GET['show_link_stat'] == 'N')
			{
				$_SESSION['SHOW_LINK_STAT'] = 'N';
			}
		}

		$STAT_RIGHT = $APPLICATION->GetGroupRight('statistic');
		if ($STAT_RIGHT < 'R')
		{
			return;
		}

		$width = 650;
		$height = 650;
		$CURRENT_PAGE = __GetFullRequestUri(__GetFullCurPage());
		$arButtons = [];

		$arButtons[] = [
			'TEXT' => GetMessage('STAT_PAGE_GRAPH_PANEL_BUTTON'),
			'TITLE' => GetMessage('STAT_PAGE_GRAPH_PANEL_BUTTON'),
			'IMAGE' => '/bitrix/images/statistic/page_traffic.gif',
			'ACTION' => "javascript:window.open('/bitrix/admin/section_graph_list.php?lang=" . LANGUAGE_ID . '&public=Y&width=' . $width . '&height=' . $height . '&section=' . urlencode($CURRENT_PAGE) . "&set_default=Y','','target=_blank,scrollbars=yes,resizable=yes,width=" . $width . ',height=' . $height . ",left='+Math.floor((screen.width - " . $width . ")/2)+',top='+Math.floor((screen.height- " . $height . ')/2))',
		];

		$APPLICATION->AddPanelButton([
			'ICON' => 'bx-panel-statistics-icon',
			'ALT' => GetMessage('STAT_PANEL_BUTTON'),
			'TEXT' => GetMessage('STAT_PANEL_BUTTON'),
			'MAIN_SORT' => 1000,
			'MENU' => $arButtons,
			'MODE' => 'view',
			'HINT' => [
				'TITLE' => GetMessage('STAT_PANEL_BUTTON'),
				'TEXT' => GetMessage('STAT_PANEL_BUTTON_HINT'),
			]
		]);
	}

	public static function EndBuffer(&$content)
	{
		global $APPLICATION, $arHashLink;

		$DB = CDatabase::GetModuleConnection('statistic');
		if (defined('ADMIN_SECTION') && ADMIN_SECTION === true)
		{
			return;
		}
		if (defined('BX_STATISTIC_BUFFER_USED') && BX_STATISTIC_BUFFER_USED === true)
		{
			// this JS will open new windows with statistics data
			ob_start();
			?>
			<script>
			function ShowStatLinkPage()
			{
				try
				{
					ShowStatLinkPageEx();
				}
				catch (e)
				{
					alert('<?php echo GetMessage('STAT_LINK_STAT_PANEL_BUTTON_ALERT')?>');
				}
			}
			</script>
			<?php
			$content .= ob_get_contents();
			ob_end_clean();

			$arUniqLink = [];
			$arHashLink = [];

			// parse the content in order to get links
			if (preg_match_all("#<a[^>]+?href\\s*=\\s*([\"'])(.*?)\\1#is", $content, $arr))
			{
				foreach ($arr[2] as $link)
				{
					if (!__IsHiddenLink($link))
					{
						// relative URL found
						$link = __GetFullRequestUri(__GetFullCurPage($link));
						if (mb_strpos($link, $_SERVER['HTTP_HOST']) !== false)
						{
							$arUniqLink[crc32ex($link)] = $link;
						}
					}
				}
			}

			$js = '';
			// we found some links
			if (count($arUniqLink) > 0)
			{
				// read database to get their data
				$SUM = 0;
				$MAX = false;
				$CURRENT_PAGE = __GetFullRequestUri(__GetFullCurPage());
				$CURRENT_PAGE_CRC32 = crc32ex($CURRENT_PAGE);
				foreach ($arUniqLink as $link_crc => $link)
				{
					if ($CURRENT_PAGE != $link)
					{
						$strSql = "
							SELECT
								LAST_PAGE_HASH,
								sum(COUNTER) CNT
							FROM
								b_stat_path
							WHERE
								PREV_PAGE_HASH = '" . $CURRENT_PAGE_CRC32 . "'
								and LAST_PAGE_HASH = '" . $link_crc . "'
							GROUP BY
								LAST_PAGE_HASH
						";
						$rs = $DB->Query($strSql);
						$ar = $rs->Fetch();
						$CNT = intval($ar['CNT']);
						if ($CNT > 0)
						{
							$arHashLink[$link_crc] = [
								'LINK' => $link,
								'CNT' => $CNT,
							];
							$SUM += $CNT;
							if ($MAX === false || ($CNT > $MAX))
							{
								$MAX = $CNT;
							}
						}
					}
				}

				// there is an array of click counts per link
				if ((count($arHashLink) > 0) && ($SUM > 0))
				{
					// sort the links by click count descending and
					// 1) assign an ordinal number to each link
					// 2) calculate the click percentage of each link
					uasort($arHashLink, '__SortLinkStat');
					$i = 0;
					foreach ($arHashLink as $link_crc => $arLink)
					{
						$i++;
						$arHashLink[$link_crc]['ID'] = $i;
						$arHashLink[$link_crc]['PERCENT'] = round((100 * $arLink['CNT']) / $SUM, 1);
					}

					// parse the content and add a yellow badge with the click percentage to <a> tags
					$pcre_backtrack_limit = intval(ini_get('pcre.backtrack_limit'));
					$content_len = strlen($content);
					$content_len++;
					if ($pcre_backtrack_limit < $content_len)
					{
						@ini_set('pcre.backtrack_limit', $content_len);
					}

					$content = preg_replace_callback("#(<a[^>]+?href\\s*=\\s*)([\"'])(.*?)(\\2.*?>)(.*?)(</.+?>)#is", '__ModifyATags', $content);

					// build the click chart of this page
					ob_start();
					?>
					<style>
					div.stat_pages h2 { background-color:#EEEEEE; font-family:Verdana,Arial,sans-serif; font-size:82%; padding:4px 10px; }
					div.stat_pages p { font-family:Verdana,Arial,sans-serif; font-size:82%; }
					div.stat_pages td { font-family:Verdana,Arial,sans-serif; font-size:70%;  border: 1px solid #BDC6E0; padding:3px; background-color: white; }
					div.stat_pages table { border-collapse:collapse; }
					div.stat_pages td.head { background-color:#E6E9F4; }
					div.stat_pages td.tail { background-color:#EAEDF7; }
					</style>
					<div class="stat_pages">
					<h2><?=GetMessage('STAT_LINK_STAT')?></h2>
					<p><?=htmlspecialcharsEx($CURRENT_PAGE)?></p>
					<table border="0" cellspacing="0" cellpadding="0" width="100%">
						<tr>
							<td class="head" align="center">#</td>
							<td class="head"><?=GetMessage('STAT_LINK')?></td>
							<td colspan="2" class="head"><?=GetMessage('STAT_CLICKS')?></td>
							<td class="head">&nbsp;</td>
						</tr>
						<?php
						$max_relation = ($MAX * 100) / 90;
						foreach ($arHashLink as $ar):
							$w = round(($ar['CNT'] * 100) / $max_relation);
						?>
						<tr>
							<td valign="top" align="right" width="0%" nowrap><?=$ar['ID']?>.</td>
							<td valign="top" width="50%"><?=InsertSpaces($ar['LINK'], 60, '<wbr>')?></td>
							<td valign="top" align="right" width="5%" nowrap><?=$ar['PERCENT'] . '%'?></td>
							<td valign="top" align="right" width="5%" nowrap><?=$ar['CNT']?></td>
							<td valign="top" nowrap width="40%"><img src="/bitrix/images/statistic/votebar.gif" width="<?php echo ($w == 0) ? '0' : $w . '%'?>" height="10" border=0 alt=""></td>
						</tr>
						<?php endforeach?>
						<tr>
							<td width="0%" colspan="3" nowrap align="right" class="tail"><?php echo GetMessage('STAT_TOTAL')?></td>
							<td width="0%" nowrap align="right" class="tail"><?=$SUM?></td>
							<td width="100%" class="tail">&nbsp;</td>
						</tr>
					</table>
					<p><form><input type="button" onClick="window.close()" value="<?php echo GetMessage('STAT_CLOSE')?>"></form></p>
					</div>
					<?php
					$stat_table = trim(ob_get_contents());
					$js_table = "wnd.document.write('" . CUtil::JSEscape($stat_table) . "');";
					ob_end_clean();

					// build the JS opening a separate window with the click statistics
					ob_start();
					?>
					<script>
					function ShowStatLinkPageEx()
					{
						var top=0, left=0;
						var width=800, height=600;
						if(height < screen.height-28)
							top = Math.floor((screen.height - height)/2-14);
						if(width < screen.width-10)
							left = Math.floor((screen.width - width)/2-5);
						width = Math.min(width, screen.width-10);
						height = Math.min(height, screen.height-28);
						var wnd = window.open("","","scrollbars=yes,resizable=yes,width="+width+",height="+height+",left="+left+",top="+top);
						wnd.document.write("<!DOCTYPE HTML PUBLIC \"-//W3C//DTD HTML 4.0 Transitional//EN\">\n");
						wnd.document.write("<html><head>\n");
						wnd.document.write("<meta http-equiv=\"Content-Type\" content=\"text/html; charset=<?php echo LANG_CHARSET?>\">\n");
						wnd.document.write("<"+"script>\n");
						wnd.document.write("<!--\n");
						wnd.document.write("function KeyPress()\n");
						wnd.document.write("{\n");
						wnd.document.write("	if(window.event.keyCode == 27)\n");
						wnd.document.write("		window.close();\n");
						wnd.document.write("}\n");
						wnd.document.write("//-->\n");
						wnd.document.write("</"+"script>\n");
						wnd.document.write("<title><?=GetMessage('STAT_LINK_STAT_TITLE')?></title></head>\n");
						wnd.document.write("<body style=\"padding:10px;\" topmargin=\"0\" leftmargin=\"0\" marginwidth=\"0\" marginheight=\"0\" onKeyPress=\"KeyPress()\">\n");
						<?=$js_table?>
						wnd.document.write("</body>");
						wnd.document.write("</html>");
						wnd.document.close();
					}
					</script>
					<?php
					$js = ob_get_contents();
					ob_end_clean();
				}
			}
			$content .= $js;
		}

	}

	public static function DBDateCompare($FIELD_NAME, $DATE=false, $DATE_FORMAT='SHORT')
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		if ($DATE === false)
		{
			$date = $DB->CurrentDateFunction();
		}
		elseif (($DATE_FORMAT == 'SHORT') && ($DB->type == 'MYSQL'))
		{
			$date = 'cast(' . $DB->CharToDateFunction($DATE, $DATE_FORMAT) . ' as date)';
		}
		else
		{
			$date = $DB->CharToDateFunction($DATE, $DATE_FORMAT);
		}
		return ' ' . $FIELD_NAME . ' = ' . $date . ' ';
	}

	public static function CleanUpStatistics_1()
	{
		__SetNoKeepStatistics();
		if ((!isset($_SESSION['SESS_NO_AGENT_STATISTIC']) || $_SESSION['SESS_NO_AGENT_STATISTIC'] != 'Y') && !defined('NO_AGENT_STATISTIC'))
		{
			CStatistics::CleanUpVisits();
			CStatistics::CleanUpEvents();
			CStatistics::CleanUpEventDynamic();
			CStatistics::CleanUpSearcherHits();
			CStatistics::CleanUpSearcherDynamic();
			CStatistics::CleanUpAdvGuests();
			CStatistics::CleanUpAdvDynamic();
			CStatistics::CleanUpPhrases();
			CStatistics::CleanUpRefererList();
			CStatistics::CleanUpReferer();
			CStatistics::CleanUpCountries();
			CStatistics::CleanUpCities();
			CStatistics::CleanUpPathDynamic();
			CStatistics::CleanUpPathCache();
			CStatistics::CleanUpGuests();
		}
		return 'CStatistics::CleanUpStatistics_1();';
	}

	public static function CleanUpStatistics_2()
	{
		__SetNoKeepStatistics();
		if ((!isset($_SESSION['SESS_NO_AGENT_STATISTIC']) || $_SESSION['SESS_NO_AGENT_STATISTIC'] != 'Y') && !defined('NO_AGENT_STATISTIC'))
		{
			CStatistics::CleanUpSessions();
			CStatistics::CleanUpHits();
		}
		return 'CStatistics::CleanUpStatistics_2();';
	}

	///////////////////////////////////////////////////////////////////
	// This is deprecated and unused method to handle internal search
	///////////////////////////////////////////////////////////////////
	public static function OnSearch($search_phrase)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		if (intval($_SESSION['SESS_SEARCHER_ID']) > 0)
		{
			return '';
		}

		if (COption::GetOptionString('statistic', 'SAVE_REFERERS') != 'N')
		{
			if (!array_key_exists('SESS_PHRASE_ID', $_SESSION))
			{
				$_SESSION['SESS_PHRASE_ID'] = [];
			}
			$search_phrase = mb_substr(trim($search_phrase), 0, 255);
			if ($search_phrase <> '')
			{
				// check if search of this phrase already occured in this session
				if (array_key_exists($search_phrase, $_SESSION['SESS_PHRASE_ID']))
				{
					// return it's ID
					return 'phrase_id=' . $_SESSION['SESS_PHRASE_ID'][$search_phrase];
				}
				else
				{
					if (defined('ADMIN_SECTION') && ADMIN_SECTION === true)
					{
						$sql_site = "'ad'";
					}
					elseif (defined('SITE_ID'))
					{
						$sql_site = "'" . $DB->ForSql(SITE_ID, 2) . "'";
					}
					else
					{
						$sql_site = 'null';
					}

					// otherwise add it
					$arFields = [
						'DATE_HIT' => $DB->CurrentTimeFunction(),
						'SEARCHER_ID' => '1',
						'PHRASE' => "'" . $DB->ForSql($search_phrase) . "'",
						'SESSION_ID' => intval($_SESSION['SESS_SESSION_ID']),
						'SITE_ID' => $sql_site,
					];
					$_SESSION['SESS_PHRASE_ID'][$search_phrase] = $phrase_id = $DB->Insert('b_stat_phrase_list', $arFields, 'File: ' . __FILE__ . '<br>Line: ' . __LINE__);
					// let's use lru to control session data volume
					while (count($_SESSION['SESS_PHRASE_ID']) > 10)
					{
						array_shift($_SESSION['SESS_PHRASE_ID']);
					}

					stat_session_register('SESS_FROM_SEARCHERS');

					// update search engine statistic
					$arFields = [
						'PHRASES' => 'PHRASES + 1',
					];
					$DB->Update('b_stat_searcher', $arFields, 'WHERE ID=1', 'File: ' . __FILE__ . '<br>Line: ' . __LINE__);
					$_SESSION['SESS_FROM_SEARCHERS'][] = 1;

					return 'phrase_id=' . $phrase_id;
				}
			}
		}
		return '';
	}

	///////////////////////////////////////////////////////////////////
	// Update the ad campaign counter
	///////////////////////////////////////////////////////////////////
	public static function Update_Adv()
	{
		$DB = CDatabase::GetModuleConnection('statistic');

		$REMOTE_ADDR_NUMBER = ip2number($_SERVER['REMOTE_ADDR']);

		// this is a direct entry by an ad campaign
		if (intval($_SESSION['SESS_ADV_ID']) > 0)
		{
			// check whether this visitor and this host already had a direct entry or a return
			$t = CStatistics::GetAdvGuestHost(
				$_SESSION['SESS_ADV_ID'],
				$_SESSION['SESS_GUEST_ID'],
				$REMOTE_ADDR_NUMBER);
			$MAX_DATE_GUEST_HIT = '';
			$MAX_DATE_HOST_HIT = '';
			$guest_counter = 0;
			$host_counter = 0;
			while ($tr = $t->Fetch())
			{
				if ($guest_counter != 1)
				{
					$guest_counter = (intval($tr['ADV_GUESTS']) > 0) ? 0 : 1;
				}
				if ($host_counter != 1)
				{
					$host_counter = (intval($tr['ADV_HOSTS']) > 0) ? 0 : 1;
				}

				// direct entry date of the visitor
				$MAX_DATE_GUEST_HIT = $tr['MAX_DATE_GUEST_HIT'];

				// direct entry date from the host
				$MAX_DATE_HOST_HIT = $tr['MAX_DATE_HOST_HIT'];
			}

			// a new visitor increases the new visitor counter
			$new_guest_counter = ($_SESSION['SESS_GUEST_NEW'] == 'Y') ? 1 : 0;

			$arFields = [
				'GUESTS' => 'GUESTS + ' . $guest_counter,
				'NEW_GUESTS' => 'NEW_GUESTS + ' . $new_guest_counter,
				'C_HOSTS' => 'C_HOSTS + ' . $host_counter,
				'SESSIONS' => 'SESSIONS + 1'
			];
			$arFields_temp = $arFields;

			// update the main ad campaign totals
			$arFields['DATE_LAST'] = $DB->CurrentTimeFunction();

			$DB->Update('b_stat_adv', $arFields, 'WHERE ID=' . intval($_SESSION['SESS_ADV_ID']), '', false, false, false);

			$DB->Update('b_stat_adv', ['DATE_FIRST' => $DB->CurrentTimeFunction()], 'WHERE ID=' . intval($_SESSION['SESS_ADV_ID']) . ' and DATE_FIRST is null', '', false, false, false);

			$arFields = $arFields_temp;

			// check whether this visitor and this host already returned today
			$now_date = GetTime(time());
			$guest_day_counter = ($MAX_DATE_GUEST_HIT != $now_date) ? 1 : 0;
			$host_day_counter = ($MAX_DATE_HOST_HIT != $now_date) ? 1 : 0;

			$arFields['GUESTS_DAY'] = 'GUESTS_DAY + ' . $guest_day_counter;
			$arFields['C_HOSTS_DAY'] = 'C_HOSTS_DAY + ' . $host_day_counter;

			// update the daily ad campaign totals
			$rows = $DB->Update('b_stat_adv_day', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_ADV_ID']) . ' and  ' . CStatistics::DBDateCompare('DATE_STAT'), '', false, false, false);
			// no daily row yet
			if (intval($rows) <= 0)
			{
				// add it
				$arFields_i = [
					'ADV_ID' => intval($_SESSION['SESS_ADV_ID']),
					'DATE_STAT' => $DB->CurrentDateFunction(),
					'GUESTS' => $guest_counter,
					'GUESTS_DAY' => 1,
					'NEW_GUESTS' => $new_guest_counter,
					'C_HOSTS' => $host_counter,
					'C_HOSTS_DAY' => 1,
					'SESSIONS' => 1
				];
				$DB->Insert('b_stat_adv_day', $arFields_i);
			}
			elseif ($rows > 1) // more than one day was updated
			{
				// delete the extra rows
				$i = 0;
				$strSql = 'SELECT ID FROM b_stat_adv_day WHERE ADV_ID=' . intval($_SESSION['SESS_ADV_ID']) . ' and  ' . CStatistics::DBDateCompare('DATE_STAT') . ' ORDER BY ID';
				$rs = $DB->Query($strSql);
				while ($ar = $rs->Fetch())
				{
					$i++;
					if ($i > 1)
					{
						$strSql = 'DELETE FROM b_stat_adv_day WHERE ID = ' . $ar['ID'];
						$DB->Query($strSql);
					}
				}
			}

			// this guest or this host has not entered by this ad campaign yet
			if (intval($guest_counter) == 1 || intval($host_counter) == 1)
			{
				// add them to the database
				$arFields = [
					'ADV_ID' => intval($_SESSION['SESS_ADV_ID']),
					'GUEST_ID' => intval($_SESSION['SESS_GUEST_ID']),
					'DATE_GUEST_HIT' => $DB->CurrentTimeFunction(),
					'DATE_HOST_HIT' => $DB->CurrentTimeFunction(),
					'SESSION_ID' => intval($_SESSION['SESS_SESSION_ID']),
					'IP_NUMBER' => "'" . $DB->ForSql($REMOTE_ADDR_NUMBER) . "'",
					'IP' => "'" . $DB->ForSql($_SERVER['REMOTE_ADDR'], 15) . "'",
					'BACK' => "'N'"
				];
				$DB->Insert('b_stat_adv_guest', $arFields);
			}
			else
			{
				// update the direct entry date of the visitor
				$arFields = ['DATE_GUEST_HIT' => $DB->CurrentTimeFunction()];
				$DB->Update('b_stat_adv_guest', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_ADV_ID']) . ' and GUEST_ID=' . intval($_SESSION['SESS_GUEST_ID']) . " and BACK='N'");

				// update the direct entry date from the host
				$arFields = ['DATE_HOST_HIT' => $DB->CurrentTimeFunction()];
				$DB->Update('b_stat_adv_guest', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_ADV_ID']) . " and IP_NUMBER='" . $DB->ForSql($REMOTE_ADDR_NUMBER) . "' and BACK='N'");
			}
			// store the direct ad campaign in a cookie
			$GLOBALS['APPLICATION']->set_cookie('LAST_ADV', $_SESSION['SESS_ADV_ID'] . '_Y');
		}
		// this is a return by an ad campaign
		elseif (intval($_SESSION['SESS_LAST_ADV_ID']) > 0)
		{
			// check whether this visitor or this host already had a return
			$t = CStatistics::GetAdvGuestHost(
				$_SESSION['SESS_LAST_ADV_ID'],
				$_SESSION['SESS_GUEST_ID'],
				$REMOTE_ADDR_NUMBER,
				"and BACK='Y'");
			$MAX_DATE_GUEST_HIT = '';
			$MAX_DATE_HOST_HIT = '';
			$guest_back_counter = 0;
			$host_back_counter = 0;
			while ($tr = $t->Fetch())
			{
				// counter of unique returning visitors
				if ($guest_back_counter != 1)
				{
					$guest_back_counter = (intval($tr['ADV_GUESTS']) > 0) ? 0 : 1;
				}

				// counter of unique returning hosts
				if ($host_back_counter != 1)
				{
					$host_back_counter = (intval($tr['ADV_HOSTS']) > 0) ? 0 : 1;
				}

				// last return date of the visitor
				$MAX_DATE_GUEST_HIT = $tr['MAX_DATE_GUEST_HIT'];

				// last return date from the host
				$MAX_DATE_HOST_HIT = $tr['MAX_DATE_HOST_HIT'];
			}

			// update the ad campaign totals
			$arFields = [
				'GUESTS_BACK' => 'GUESTS_BACK + ' . $guest_back_counter,
				'HOSTS_BACK' => 'HOSTS_BACK + ' . $host_back_counter,
				'SESSIONS_BACK' => 'SESSIONS_BACK + 1'
			];
			// the visitor profile is being restored
			if ($_SESSION['SESS_LAST_ADV_ID'] > 0)
			{
				// keep the visitor and host counters unchanged
				$arFields['GUESTS_BACK'] = 'GUESTS_BACK';
				$arFields['HOSTS_BACK'] = 'HOSTS_BACK';
				$guest_back_counter = 0;
				$host_back_counter = 0;
			}
			$DB->Update('b_stat_adv', $arFields, 'WHERE ID=' . intval($_SESSION['SESS_LAST_ADV_ID']), '', false, false, false);

			// check whether this visitor and this host already returned today
			$now_date = GetTime(time());
			$guest_day_back_counter = ($MAX_DATE_GUEST_HIT != $now_date) ? 1 : 0;
			$host_day_back_counter = ($MAX_DATE_HOST_HIT != $now_date) ? 1 : 0;

			$arFields['GUESTS_DAY_BACK'] = 'GUESTS_DAY_BACK + ' . $guest_day_back_counter;
			$arFields['HOSTS_DAY_BACK'] = 'HOSTS_DAY_BACK + ' . $host_day_back_counter;

			// update the daily ad campaign totals
			$rows = $DB->Update('b_stat_adv_day', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_LAST_ADV_ID']) . ' and  ' . CStatistics::DBDateCompare('DATE_STAT'), '', false, false, false);
			// no daily row yet
			if (intval($rows) <= 0)
			{
				// add it
				$arFields = [
					'ADV_ID' => intval($_SESSION['SESS_LAST_ADV_ID']),
					'DATE_STAT' => $DB->CurrentDateFunction(),
					'GUESTS_BACK' => $guest_back_counter,
					'GUESTS_DAY_BACK' => 1,
					'HOSTS_BACK' => $host_back_counter,
					'HOSTS_DAY_BACK' => 1,
					'SESSIONS_BACK' => 1
				];
				$DB->Insert('b_stat_adv_day', $arFields);
			}
			elseif ($rows > 1) // more than one day was updated
			{
				// delete the extra rows
				$i = 0;
				$strSql = 'SELECT ID FROM b_stat_adv_day WHERE ADV_ID=' . intval($_SESSION['SESS_LAST_ADV_ID']) . ' and  ' . CStatistics::DBDateCompare('DATE_STAT') . ' ORDER BY ID';
				$rs = $DB->Query($strSql);
				while ($ar = $rs->Fetch())
				{
					$i++;
					if ($i > 1)
					{
						$strSql = 'DELETE FROM b_stat_adv_day WHERE ID = ' . $ar['ID'];
						$DB->Query($strSql);
					}
				}
			}

			// this guest or this host
			// has not returned by this ad campaign yet
			if (intval($guest_back_counter) == 1 || intval($host_back_counter) == 1)
			{
				// add them to the database
				$arFields = [
					'ADV_ID' => intval($_SESSION['SESS_LAST_ADV_ID']),
					'GUEST_ID' => intval($_SESSION['SESS_GUEST_ID']),
					'DATE_GUEST_HIT' => $DB->CurrentTimeFunction(),
					'DATE_HOST_HIT' => $DB->CurrentTimeFunction(),
					'SESSION_ID' => intval($_SESSION['SESS_SESSION_ID']),
					'IP_NUMBER' => "'" . $DB->ForSql($REMOTE_ADDR_NUMBER) . "'",
					'IP' => "'" . $DB->ForSql($_SERVER['REMOTE_ADDR'], 15) . "'",
					'BACK' => "'Y'"
				];
				$DB->Insert('b_stat_adv_guest', $arFields);
			}
			else
			{
				// update the last return date of the visitor
				$arFields = ['DATE_GUEST_HIT' => $DB->CurrentTimeFunction()];
				$DB->Update('b_stat_adv_guest', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_LAST_ADV_ID']) . ' and GUEST_ID=' . intval($_SESSION['SESS_GUEST_ID']) . " and BACK='Y'");

				// update the last return date from the host
				$arFields = ['DATE_HOST_HIT' => $DB->CurrentTimeFunction()];
				$DB->Update('b_stat_adv_guest', $arFields, 'WHERE ADV_ID=' . intval($_SESSION['SESS_LAST_ADV_ID']) . " and IP_NUMBER='" . $DB->ForSql($REMOTE_ADDR_NUMBER) . "' and BACK='Y'");
			}
			// store the ad campaign return in a cookie
			$GLOBALS['APPLICATION']->set_cookie('LAST_ADV', $_SESSION['SESS_LAST_ADV_ID']);
		}
	}

	///////////////////////////////////////////////////////////////////
	// Set the ad campaign
	///////////////////////////////////////////////////////////////////
	public static function Set_Adv()
	{
		stat_session_register('SESS_ADV_ID'); // ad campaign ID
		$DB = CDatabase::GetModuleConnection('statistic');

		// the session has just started
		if (
			(!isset($_SESSION['SESS_SESSION_ID']) || intval($_SESSION['SESS_SESSION_ID']) <= 0)
			&& (!isset($_SESSION['SESS_ADV_ID']) || intval($_SESSION['SESS_ADV_ID']) <= 0)
		)
		{
			$arrADV = []; // ad campaign list

			// check the page the visitor landed on
			$page_to = __GetFullRequestUri();
			CAdv::SetByPage($page_to, $arrADV, $ref1, $ref2, 'TO');

			// the visitor came from a referring site
			if (__GetReferringSite($PROT, $SN, $SN_WithoutPort, $PAGE_FROM))
			{
				$site_name = $PROT . $SN;
				// check the search engines
				$strSql = "
					SELECT
						A.REFERER1,
						A.REFERER2,
						S.ADV_ID
					FROM
						b_stat_adv A,
						b_stat_adv_searcher S,
						b_stat_searcher_params P
					WHERE
						S.ADV_ID = A.ID
					and P.SEARCHER_ID = S.SEARCHER_ID
					and upper('" . $DB->ForSql(trim($site_name), 2000) . "')
					like " . $DB->Concat("'%'", 'upper(P.DOMAIN)', "'%'") . '
					';
				$w = $DB->Query($strSql);
				while ($wr = $w->Fetch())
				{
					$ref1 = $wr['REFERER1'];
					$ref2 = $wr['REFERER2'];
					$arrADV[] = intval($wr['ADV_ID']);
				}

				// check the referring pages
				$site_name = $PROT . $SN . $PAGE_FROM;
				CAdv::SetByPage($site_name, $arrADV, $ref1, $ref2, 'FROM');
			}

			// the guest came with referer1 or referer2
			if ($_SESSION['referer1'] <> '' || $_SESSION['referer2'] <> '')
			{
				CAdv::SetByReferer(trim($_SESSION['referer1']), trim($_SESSION['referer2']), $arrADV, $ref1, $ref2);
			}
			//Handle Openstat if enabled
			if (COption::GetOptionString('statistic', 'OPENSTAT_ACTIVE') === 'Y' && $_REQUEST['_openstat'] <> '')
			{
				$openstat = $_REQUEST['_openstat'];
				if (mb_strpos($openstat, ';') === false)
				{
					$openstat = base64_decode($openstat);
				}
				$openstat = explode(';', $openstat);
				CAdv::SetByReferer(
					trim(str_replace(
						['#service-name#', '#campaign-id#', '#ad-id#', '#source-id#'],
						$openstat,
						COption::GetOptionString('statistic', 'OPENSTAT_R1_TEMPLATE')
					)),
					trim(str_replace(
						['#service-name#', '#campaign-id#', '#ad-id#', '#source-id#'],
						$openstat,
						COption::GetOptionString('statistic', 'OPENSTAT_R2_TEMPLATE')
					)),
					$arrADV, $ref1, $ref2
				);
			}
			$arrADV = array_unique($arrADV);

			// more than one ad campaign matched the conditions
			if (count($arrADV) > 1)
			{
				// pick the ad campaign with the highest priority (or the highest ID)
				$str = implode(',', $arrADV);
				$strSql = 'SELECT ID, REFERER1, REFERER2 FROM b_stat_adv WHERE ID in (' . $str . ') ORDER BY PRIORITY desc, ID desc';
				$z = $DB->Query($strSql);
				$zr = $z->Fetch();
				$_SESSION['SESS_ADV_ID'] = intval($zr['ID']);
				$_SESSION['referer1'] = $zr['REFERER1'];
				$_SESSION['referer2'] = $zr['REFERER2'];
			}
			else
			{
				$value = reset($arrADV);
				$_SESSION['SESS_ADV_ID'] = intval($value);
				$_SESSION['referer1'] = $ref1;
				$_SESSION['referer2'] = $ref2;
			}
		}
		if (intval($_SESSION['SESS_ADV_ID']) > 0)
		{
			$_SESSION['SESS_LAST_ADV_ID'] = $_SESSION['SESS_ADV_ID'];
		}
		$_SESSION['SESS_LAST_ADV_ID'] = intval($_SESSION['SESS_LAST_ADV_ID'] ?? 0);
	}

	///////////////////////////////////////////////////////////////////
	// Set the guest ID
	///////////////////////////////////////////////////////////////////
	public static function Set_Guest()
	{
		stat_session_register('SESS_GUEST_ID');			// guest ID
		stat_session_register('SESS_GUEST_NEW');		// new guest flag
		stat_session_register('SESS_LAST_USER_ID');		// the user the guest was last authorized as
		stat_session_register('SESS_LAST_ADV_ID');		// the ad campaign of the last entry
		stat_session_register('SESS_GUEST_FAVORITES');	// flag telling whether the guest bookmarked the site
		stat_session_register('SESS_LAST');				// Y - the guest already came today; N - not yet

		/** @var CMain $APPLICATION */
		/** @var CUser|null $USER */
		global $USER, $APPLICATION;
		$DB = CDatabase::GetModuleConnection('statistic');
		$last_referer1 = '';
		$last_referer2 = '';

		if (defined('ADMIN_SECTION') && ADMIN_SECTION === true)
		{
			$sql_site = 'null';
		}
		elseif (defined('SITE_ID'))
		{
			$sql_site = "'" . $DB->ForSql(SITE_ID, 2) . "'";
		}
		else
		{
			$sql_site = 'null';
		}

		$ERROR_404 = (defined('ERROR_404') && ERROR_404 == 'Y') ? 'Y' : 'N';
		$REPAIR_COOKIE_GUEST = 'N';
		if (!isset($_SESSION['SESS_GUEST_NEW']))
		{
			$_SESSION['SESS_GUEST_NEW'] = 'N';
		}
		$_SESSION['SESS_GUEST_ID'] = intval($_SESSION['SESS_GUEST_ID'] ?? 0);

		$COOKIE_ADV = '';
		$COOKIE_GUEST_ID = intval($APPLICATION->get_cookie('GUEST_ID'));
		if ($COOKIE_GUEST_ID == 0)
		{
			$COOKIE_GUEST_ID = intval($_SESSION['SESS_GUEST_ID']);
		}

		// the session has just been opened
		if (!isset($_SESSION['SESS_SESSION_ID']) || intval($_SESSION['SESS_SESSION_ID']) <= 0)
		{
			// select the guest parameters from the database
			$q = CGuest::GetLastByID($COOKIE_GUEST_ID);
			// nothing was selected
			if (!($qr = $q->Fetch()))
			{
				// treat the guest as new
				$_SESSION['SESS_GUEST_ID'] = 0;
				$_SESSION['SESS_GUEST_NEW'] = 'Y';
				$_SESSION['SESS_GUEST_FAVORITES'] = 'N';
				// the cookie holds a GUEST_ID
				if ($COOKIE_GUEST_ID > 0)
				{
					$_SESSION['SESS_GUEST_NEW'] = 'N';
					// get the date of the last visit of this guest
					// the format is valid
					if ($LAST_VISIT = MkDateTime($GLOBALS['APPLICATION']->get_cookie('LAST_VISIT'), 'd.m.Y H:i:s'))
					{
						// get the date of the last module table installation
						$DATE_INSTALL = COption::GetOptionString('main', 'INSTALL_STATISTIC_TABLES', 'NOT_FOUND');
						if ($DATE_INSTALL == 'NOT_FOUND')
						{
							$DATE_INSTALL = date('d.m.Y H:i:s', time());
							COption::SetOptionString('main', 'INSTALL_STATISTIC_TABLES', $DATE_INSTALL, 'Installation date of Statistics module tables');
						}
						if ($DATE_INSTALL = MkDateTime($DATE_INSTALL, 'd.m.Y H:i:s'))
						{
							// the tables were installed after the last visit
							if ($DATE_INSTALL > $LAST_VISIT)
							{
								// the visitor counts as new because no records are left for them
								$_SESSION['SESS_GUEST_NEW'] = 'Y';
							}
						}
					}
					// raise the flag telling that the guest is being restored
					$REPAIR_COOKIE_GUEST = 'Y';
					// get the ID of the last ad campaign
					$COOKIE_ADV = $GLOBALS['APPLICATION']->get_cookie('LAST_ADV');
				}
			}
			else // otherwise the guest parameters were selected
			{
				// keep them in the session
				$_SESSION['SESS_GUEST_FAVORITES'] = $qr['FAVORITES'];
				$_SESSION['SESS_GUEST_FAVORITES'] = ($_SESSION['SESS_GUEST_FAVORITES'] == 'Y') ? 'Y' : 'N';
				$_SESSION['SESS_GUEST_ID'] = intval($qr['ID']);
				$_SESSION['SESS_LAST_ADV_ID'] = intval($qr['LAST_ADV_ID']);
				$_SESSION['SESS_LAST_USER_ID'] = intval($qr['LAST_USER_ID']);
				$_SESSION['SESS_LAST'] = $qr['LAST'];
				if ($_SESSION['SESS_LAST_ADV_ID'] > 0)
				{
					$strSql = 'SELECT REFERER1, REFERER2 FROM b_stat_adv WHERE ID=' . $_SESSION['SESS_LAST_ADV_ID'];
					$w = $DB->Query($strSql);
					if ($wr = $w->Fetch())
					{
						$last_referer1 = $wr['REFERER1'];
						$last_referer2 = $wr['REFERER2'];
					}
				}
			}
		}
		// when needed
		if ($_SESSION['SESS_GUEST_ID'] <= 0)
		{
			// insert the guest into the database
			$arFields = [
				'FIRST_DATE' => $DB->CurrentTimeFunction(),
				'FIRST_URL_FROM' => "'" . $DB->ForSql($_SERVER['HTTP_REFERER'] ?? '', 2000) . "'",
				'FIRST_URL_TO' => "'" . $DB->ForSql(__GetFullRequestUri(), 2000) . "'",
				'FIRST_URL_TO_404' => "'" . $DB->ForSql($ERROR_404) . "'",
				'FIRST_SITE_ID' => $sql_site,
				'FIRST_ADV_ID' => intval($_SESSION['SESS_ADV_ID'])	,
				'FIRST_REFERER1' => "'" . $DB->ForSql($_SESSION['referer1'], 255) . "'",
				'FIRST_REFERER2' => "'" . $DB->ForSql($_SESSION['referer2'], 255) . "'",
				'FIRST_REFERER3' => "'" . $DB->ForSql($_SESSION['referer3'], 255) . "'"
			];
			// the guest is being restored from the data stored in the cookie
			if ($REPAIR_COOKIE_GUEST == 'Y')
			{
				// add one session when the guest is not treated as new
				if ($_SESSION['SESS_GUEST_NEW'] == 'N')
				{
					$arFields['SESSIONS'] = 1;
				}
				// the cookie held an ad campaign
				$COOKIE_ADV = intval($COOKIE_ADV);
				if ($COOKIE_ADV > 0)
				{
					// check whether such a campaign exists in the database
					$strSql = "SELECT REFERER1, REFERER2 FROM b_stat_adv WHERE ID='" . $COOKIE_ADV . "'";
					$w = $DB->Query($strSql);
					// such an ad campaign exists in the database
					if ($wr = $w->Fetch())
					{
						// treat the guest as returned by this ad campaign
						$_SESSION['SESS_LAST_ADV_ID'] = $COOKIE_ADV;
						// the last entry stored in the cookie
						// was not a direct entry by an ad campaign
						$arFields['FIRST_ADV_ID'] = $COOKIE_ADV;
						$arFields['FIRST_REFERER1']	= "'" . $DB->ForSql($wr['REFERER1'], 255) . "'";
						$arFields['FIRST_REFERER2']	= "'" . $DB->ForSql($wr['REFERER2'], 255) . "'";
						$arFields['LAST_ADV_ID'] = $COOKIE_ADV;
						$arFields['LAST_ADV_BACK'] = "'Y'";
						$arFields['LAST_REFERER1'] = "'" . $DB->ForSql($wr['REFERER1'], 255) . "'";
						$arFields['LAST_REFERER2'] = "'" . $DB->ForSql($wr['REFERER2'], 255) . "'";
						$last_referer1 = $wr['REFERER1'];
						$last_referer2 = $wr['REFERER2'];
					}
				}
			}
			$_SESSION['SESS_GUEST_ID'] = $DB->Insert('b_stat_guest', $arFields);
			if ($ERROR_404 == 'N')
			{
				CStatistics::Set404('b_stat_guest', 'ID = ' . intval($_SESSION['SESS_GUEST_ID']), ['FIRST_URL_TO_404' => 'Y']);
			}
		}

		// the guest has authorized
		if (is_object($USER) && intval($USER->GetID()) > 0)
		{
			// remember who they are
			$_SESSION['SESS_LAST_USER_ID'] = intval($USER->GetID());
		}
		if (intval($_SESSION['SESS_LAST_USER_ID'] ?? 0) <= 0)
		{
			$_SESSION['SESS_LAST_USER_ID'] = '';
		}

		if ($_SESSION['SESS_GUEST_ID'] > 0)
		{
			// store the visitor ID in cookies
			$GLOBALS['APPLICATION']->set_cookie('GUEST_ID', $_SESSION['SESS_GUEST_ID']);
		}
		// store the date of the last visit of this guest in a cookie
		$GLOBALS['APPLICATION']->set_cookie('LAST_VISIT', date('d.m.Y H:i:s', time()));

		return [
			'last_referer1' => $last_referer1,
			'last_referer2' => $last_referer2,
		];
	}

	///////////////////////////////////////////////////////////////////
	// blocks a visitor who exceeds the activity limit,
	// returns true when the visitor must be blocked
	///////////////////////////////////////////////////////////////////
	public static function BlockVisitorActivity()
	{
		/** @var CUser|null $USER */
		global $USER;
		if (is_object($USER) && $USER->IsAdmin())
		{
			return false;
		}
		if (defined('STATISTIC_SKIP_ACTIVITY_CHECK'))
		{
			return false;
		}
		if (COption::GetOptionString('statistic', 'DEFENCE_ON') == 'Y')
		{
			$_SESSION['SESS_SEARCHER_CHECK_ACTIVITY'] = (isset($_SESSION['SESS_SEARCHER_CHECK_ACTIVITY']) && $_SESSION['SESS_SEARCHER_CHECK_ACTIVITY'] == 'N') ? 'N' : 'Y';
			// not a search engine, or a search engine with the activity limit check enabled
			if (
				!isset($_SESSION['SESS_SEARCHER_ID'])
				|| intval($_SESSION['SESS_SEARCHER_ID']) <= 0
				|| $_SESSION['SESS_SEARCHER_CHECK_ACTIVITY'] == 'Y'
			)
			{
				// a maximum time interval of the defence stack is set
				$STACK_TIME = COption::GetOptionInt('statistic', 'DEFENCE_STACK_TIME');
				if ($STACK_TIME > 0)
				{
					$stmp = time();
					$DEFENCE_DELAY = COption::GetOptionInt('statistic', 'DEFENCE_DELAY');

					// the activity limit has already been exceeded
					if (!empty($_SESSION['SESS_GRABBER_STOP_TIME']))
					{
						// the delay has not expired yet
						if (($stmp - $_SESSION['SESS_GRABBER_STOP_TIME']) <= $DEFENCE_DELAY)
						{
							// keep blocking
							$_SESSION['SESS_GRABBER_DEFENCE_STACK'] = [];
							return true;
						}
						else
						{
							// reset the blocking time
							$_SESSION['SESS_GRABBER_STOP_TIME'] = '';
						}
					}

					// store the current hit time in the stack
					if (
						!isset($_SESSION['SESS_GRABBER_DEFENCE_STACK'])
						|| !is_array($_SESSION['SESS_GRABBER_DEFENCE_STACK'])
					)
					{
						$_SESSION['SESS_GRABBER_DEFENCE_STACK'] = [];
					}
					$_SESSION['SESS_GRABBER_DEFENCE_STACK'][] = $stmp;

					// trim the stack to the configured maximum time interval
					$first_element = reset($_SESSION['SESS_GRABBER_DEFENCE_STACK']);
					$current_stack_length = $stmp - $first_element;
					while ($current_stack_length > $STACK_TIME && count($_SESSION['SESS_GRABBER_DEFENCE_STACK']) > 0)
					{
						$first_element = array_shift($_SESSION['SESS_GRABBER_DEFENCE_STACK']);
						$current_stack_length = $stmp - $first_element;
					}

					// check the stack against the maximum hit count
					$STACK_HITS = count($_SESSION['SESS_GRABBER_DEFENCE_STACK']);
					$MAX_STACK_HITS = COption::GetOptionInt('statistic', 'DEFENCE_MAX_STACK_HITS');
					if ($STACK_HITS > $MAX_STACK_HITS)
					{
						// start the activity excess
						$_SESSION['SESS_GRABBER_STOP_TIME'] = $stmp;

						if (COption::GetOptionString('statistic', 'DEFENCE_LOG') === 'Y')
						{
							CEventLog::Log('WARNING', 'STAT_ACTIVITY_LIMIT', 'statistic', '', GetMessage('STAT_DEFENCE_LOG_MESSAGE', [
								'#ACTIVITY_TIME_LIMIT#' => $STACK_TIME,
								'#ACTIVITY_HITS#' => $STACK_HITS,
								'#ACTIVITY_EXCEEDING#' => $STACK_HITS - $MAX_STACK_HITS,
							]));
						}

						// no message has been sent in this session yet
						if ($_SESSION['ACTIVITY_EXCEEDING_NOTIFIED'] != 'Y')
						{
							if (defined('SITE_ID') && SITE_ID <> '')
							{
								$rsSite = CSite::GetByID(SITE_ID);
								$arSite = $rsSite->Fetch();
								$site_id = SITE_ID;
							}
							else
							{
								$rsSite = CSite::GetDefList();
								$arSite = $rsSite->Fetch();
								$site_id = $arSite['ID'];
							}

							$SESSION_LINK = intval($_SESSION['SESS_SESSION_ID']) > 0 ? '/bitrix/admin/session_list.php?lang=' . $arSite['LANGUAGE_ID'] . '&find_id=' . $_SESSION['SESS_SESSION_ID'] . '&find_id_exact_match=Y&set_filter=Y' : '';
							$VISITOR_LINK = intval($_SESSION['SESS_GUEST_ID']) > 0 ? '/bitrix/admin/guest_list.php?lang=' . $arSite['LANGUAGE_ID'] . '&find_id=' . $_SESSION['SESS_GUEST_ID'] . '&find_id_exact_match=Y&set_filter=Y' : '';

							$arr = explode('.', $_SERVER['REMOTE_ADDR']);
							$STOPLIST_LINK = '/bitrix/admin/stoplist_edit.php?lang=' . $arSite['LANGUAGE_ID'] . '&net1=' . intval($arr[0]) . '&net2=' . intval($arr[1]) . '&net3=' . intval($arr[2]) . '&net4=' . intval($arr[3]) . '&user_agent=' . urlencode($_SERVER['HTTP_USER_AGENT']);

							$SEARCHER_LINK = intval($_SESSION['SESS_SEARCHER_ID']) > 0 ? '/bitrix/admin/hit_searcher_list.php?lang=' . $arSite['LANGUAGE_ID'] . '&find_searcher_id=' . $_SESSION['SESS_SEARCHER_ID'] . '&set_filter=Y' : '';

							$arEventFields = [
								'ACTIVITY_TIME_LIMIT' => $STACK_TIME,
								'ACTIVITY_HITS' => $STACK_HITS,
								'ACTIVITY_HITS_LIMIT' => $MAX_STACK_HITS,
								'ACTIVITY_EXCEEDING' => $STACK_HITS - $MAX_STACK_HITS,
								'CURRENT_TIME' => GetTime($stmp, 'FULL', $arSite['ID']),
								'DELAY_TIME' => $DEFENCE_DELAY,
								'USER_AGENT' => $_SERVER['HTTP_USER_AGENT'],
								'SESSION_ID' => $_SESSION['SESS_SESSION_ID'],
								'SESSION_LINK' => $SESSION_LINK,
								'SERACHER_ID' => $_SESSION['SESS_SEARCHER_ID'],
								'SEARCHER_NAME' => $_SESSION['SESS_SEARCHER_NAME'],
								'SEARCHER_LINK' => $SEARCHER_LINK,
								'VISITOR_ID' => $_SESSION['SESS_GUEST_ID'],
								'VISITOR_LINK' => $VISITOR_LINK,
								'STOPLIST_LINK' => $STOPLIST_LINK,
								'EMAIL_TO' => COption::GetOptionString('main', 'email_from', ''),
							];

							CEvent::Send('STATISTIC_ACTIVITY_EXCEEDING', $site_id, $arEventFields);

							$_SESSION['ACTIVITY_EXCEEDING_NOTIFIED'] = 'Y';
						}
					}
				}
			}
		}
		return false;
	}

	public static function GetAuditTypes()
	{
		return [
			'STAT_ACTIVITY_LIMIT' => '[STAT_ACTIVITY_LIMIT] ' . GetMessage('STAT_DEFENCE_LOG_EVENT'),
		];
	}

	public static function Set404($table = false, $where = false, $arrUpdate = false)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		static $STAT_DB_404 = [];

		if ($table !== false)
		{
			if ($table <> '' && $where <> '' && is_array($arrUpdate))
			{
				foreach ($arrUpdate as $field => $value)
				{
					$STAT_DB_404[$table][$where][$field] = "'" . $DB->ForSql($value) . "'";
				}
			}
		}
		else
		{
			if (defined('ERROR_404') && ERROR_404 == 'Y')
			{
				foreach ($STAT_DB_404 as $table => $arrWhere)
				{
					foreach ($arrWhere as $where => $arFields)
					{
						$DB->Update($table, $arFields, 'WHERE ' . $where, 'File: ' . __FILE__ . '<br>Line: ' . __LINE__);
						unset($STAT_DB_404[$table][$where]);
					}
					unset($STAT_DB_404[$table]);
				}
				$STAT_DB_404 = [];
			}
		}
	}

	///////////////////////////////////////////////////////////////////
	// statistics cleanup up to a given date
	///////////////////////////////////////////////////////////////////
	public static function CleanUp($cleanup_date, &$arErrors)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		if ($cleanup_date == '')
		{
			$fname = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/install/db/' . mb_strtolower($DB->type) . '/clean_up.sql';
			if (file_exists($fname))
			{
				$arErrors = $DB->RunSQLBatch($fname);
				if (!$arErrors)
				{
					$fname = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/install/db/' . mb_strtolower($DB->type) . '/adv.sql';
					$arErrors2 = $DB->RunSQLBatch($fname);
					if (!$arErrors2)
					{
						return true;
					}
					else
					{
						$arErrors = array_merge($arErrors, $arErrors2);
						return false;
					}
				}
				else
				{
					return false;
				}
			}
		}
		else
		{
			$stmp = MkDateTime(ConvertDateTime($cleanup_date, 'D.M.Y'), 'd.m.Y');
			if ($stmp)
			{
				$arrTables = [
					'b_stat_adv_guest' => 'DATE_HOST_HIT',
					'b_stat_adv_day' => 'DATE_STAT',
					'b_stat_adv_event_day' => 'DATE_STAT',
					'b_stat_day' => 'DATE_STAT',
					'b_stat_day_site' => 'DATE_STAT',
					'b_stat_event_day' => 'DATE_STAT',
					'b_stat_event_list' => 'DATE_ENTER',
					'b_stat_guest' => 'LAST_DATE',
					'b_stat_hit' => 'DATE_HIT',
					'b_stat_searcher_hit' => 'DATE_HIT',
					'b_stat_phrase_list' => 'DATE_HIT',
					'b_stat_referer' => 'DATE_LAST',
					'b_stat_referer_list' => 'DATE_HIT',
					'b_stat_searcher_day' => 'DATE_STAT',
					'b_stat_session' => 'DATE_LAST',
					'b_stat_page' => 'DATE_STAT',
					'b_stat_country_day' => 'DATE_STAT',
					'b_stat_path' => 'DATE_STAT'
				];

				foreach ($arrTables as $table_name => $date_name)
				{
					CStatistics::CleanUpTableByDate($cleanup_date, $table_name, $date_name);
				}
			}
		}
		return true;
	}

	///////////////////////////////////////////////////////////////////
	// recalculation of financial figures when the base currency changes
	///////////////////////////////////////////////////////////////////
	public static function RecountBaseCurrency($new_base_currency)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$base_currency = GetStatisticBaseCurrency();
		if ($base_currency != 'xxx' && $base_currency <> '')
		{
			if (CModule::IncludeModule('currency'))
			{
				if (CCurrency::GetByID($base_currency))
				{
					$rate = CCurrencyRates::GetConvertFactor($base_currency, $new_base_currency);
					if ($rate != 1 && $rate > 0)
					{
						$arUpdate = [
							['TABLE' => 'b_stat_adv', 'FIELDS' => ['COST', 'REVENUE']],
							['TABLE' => 'b_stat_event', 'FIELDS' => ['MONEY']],
							['TABLE' => 'b_stat_event_day', 'FIELDS' => ['MONEY']],
							['TABLE' => 'b_stat_event_list', 'FIELDS' => ['MONEY']]
						];
						set_time_limit(0);
						ignore_user_abort(true);
						$DB->StartTransaction();
						foreach ($arUpdate as $arr)
						{
							$arFields = $arr['FIELDS'];
							$strSql = 'UPDATE ' . $arr['TABLE'] . ' SET ';
							$i = 0;
							$str = '';
							foreach ($arFields as $field)
							{
								if ($i > 0)
								{
									$str .= ', ';
								}
								$str .= $field . ' = round(' . $field . '*' . $rate . ',2)';
								$i++;
							}
							$DB->Query($strSql . $str);
						}
						$DB->Commit();
					}
				}
			}
		}
	}

	// compatibility functions
	public static function GetEventParam($site_id = false)
	{
		return CStatEvent::GetGID($site_id);
	}

	public static function Set_Event($event1, $event2 = '', $event3 = '', $goto = '', $money = '', $currency = '', $chargeback = 'N', $site_id = false)
	{
		return CStatEvent::AddCurrent($event1, $event2, $event3, $money, $currency, $goto, $chargeback, $site_id);
	}

	public static function CheckForDDL()
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$rs = $DB->Query('select count(*) CNT from b_stat_ddl', true);
		if ($rs)
		{
			$ar = $rs->Fetch();
			if ($ar && intval($ar['CNT']) > 0)
			{
				return true;
			}
		}
		return false;
	}

	public static function GetDDL()
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$result = [];
		$rs = $DB->Query('select * from b_stat_ddl order by ID', true);
		if ($rs)
		{
			while ($ar = $rs->Fetch())
			{
				$result[] = $ar;
			}
		}
		return $result;
	}

	public static function ExecuteDDL($ID)
	{
		$ID = intval($ID);
		$DB = CDatabase::GetModuleConnection('statistic');
		$rs = $DB->Query('select * from b_stat_ddl where ID=' . $ID, true);
		if ($rs)
		{
			$bSuccess = false;
			if ($ar = $rs->Fetch())
			{
				if ($DB->Query($ar['SQL_TEXT'], true))
				{
					$bSuccess = true;
				}
				else
				{
					$connectionType = $DB->getConnection()->getType();

					if ($connectionType === 'mysql')
					{
						if (mb_strpos($DB->db_Error, 'Duplicate key name') === 0)
						{
							$bSuccess = true;
						}
						if (mb_strpos($DB->db_Error, "Can't DROP") === 0)
						{
							$bSuccess = true;
						}
					}
					elseif ($connectionType === 'pgsql')
					{
						// verbose pg errors carry SQLSTATE: object already exists (42P07/42710)
						// or does not exist (42704/42P01)
						if (
							mb_strpos($DB->db_Error, '42P07') !== false
							|| mb_strpos($DB->db_Error, '42710') !== false
							|| mb_strpos($DB->db_Error, '42704') !== false
							|| mb_strpos($DB->db_Error, '42P01') !== false
						)
						{
							$bSuccess = true;
						}
					}
					elseif ($connectionType === 'oracle')
					{
						if (mb_strpos($DB->db_Error, 'ORA-00955') === 0)
						{
							$bSuccess = true;
						}
						if (mb_strpos($DB->db_Error, 'ORA-01418') === 0)
						{
							$bSuccess = true;
						}
					}
					elseif ($connectionType === 'mssql')
					{
						if (mb_strpos($DB->db_Error, '#S0011') === 0)
						{
							$bSuccess = true;
						}
						if (mb_strpos($DB->db_Error, '#S0002') === 0)
						{
							$bSuccess = true;
						}
					}
				}
			}
			if ($bSuccess)
			{
				$DB->Query('delete from b_stat_ddl where ID=' . $ID, true);
				return true;
			}
		}
		return false;
	}
}
