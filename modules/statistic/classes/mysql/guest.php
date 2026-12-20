<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/statistic/classes/general/guest.php';

class CGuest extends CAllGuest
{
	public static function GetLastByID($ID)
	{
		$DB = CDatabase::GetModuleConnection('statistic');
		$ID = intval($ID);
		if ($ID > 0)
		{
			$sqlHelper = $DB->getConnection()->getSqlHelper();
			$isToday = \Bitrix\Statistic\Helper\DateHelper::sameDay('G.LAST_DATE', $sqlHelper->getCurrentDateFunction());
			$strSql = '
				SELECT
					G.ID,
					G.FAVORITES,
					G.LAST_USER_ID,
					A.ID as LAST_ADV_ID,
					CASE WHEN ' . $isToday . " THEN 'Y' ELSE 'N' END AS LAST
				FROM b_stat_guest G
				LEFT JOIN b_stat_adv A ON A.ID = G.LAST_ADV_ID
				WHERE G.ID = " . $ID
			;
			$res = $DB->Query($strSql);
		}
		else
		{
			$res = new CDBResult;
			$res->InitFromArray([]);
		}
		return $res;
	}
}
