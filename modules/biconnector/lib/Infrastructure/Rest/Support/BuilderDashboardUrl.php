<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Support;

use Bitrix\BIConnector\Integration\Superset\Model\SupersetDashboardTable;
use Bitrix\Main\Engine\UrlManager;

/**
 * The address of a report on the portal, as the report list of the interface opens it, for the answers of REST:
 * the agent gives the user a link, not an id. Only an added field; the fields the answers had stay as they were.
 */
final class BuilderDashboardUrl
{
	public static function of(int $dashboardId): string
	{
		$path = SupersetDashboardTable::wakeUpObject($dashboardId)->getDetailUrl()->getUri();

		return rtrim(UrlManager::getInstance()->getHostUrl(), '/') . $path;
	}

	/**
	 * The record with its `url` next to its `id`; a record without a positive id is returned as it is.
	 */
	public static function addTo(mixed $record): mixed
	{
		if (!is_array($record) || !is_int($record['id'] ?? null) || $record['id'] <= 0)
		{
			return $record;
		}

		return $record + ['url' => self::of($record['id'])];
	}
}
