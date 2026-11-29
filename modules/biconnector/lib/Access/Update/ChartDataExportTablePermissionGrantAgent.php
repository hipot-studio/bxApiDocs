<?php

namespace Bitrix\BIConnector\Access\Update;

/**
 * Former agent of the initial grant of the table export right.
 *
 * The grant is no longer done by the chart data export. The class stays so that an agent left in the schedule
 * does not fail: it does nothing and removes itself.
 */
final class ChartDataExportTablePermissionGrantAgent
{
	/**
	 * @return string An empty string to be removed from the schedule.
	 */
	public static function run(): string
	{
		return '';
	}
}
