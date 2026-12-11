<?php

namespace Bitrix\Crm\Category;

use Bitrix\Crm\Category\Entity\DealCategoryTable;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;

final class DealCategoryVisitTracker
{
	public const THRESHOLD_OPTION_NAME = 'deal_category_new_threshold';
	public const USER_OPTION_CATEGORY = 'crm.deal_category_visit';

	public static function getThreshold(): int
	{
		$threshold = Option::get('crm', self::THRESHOLD_OPTION_NAME, '');
		if ($threshold !== '')
		{
			return (int)$threshold;
		}

		$row = DealCategoryTable::getList([
			'select' => ['ID'],
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		])->fetch();
		$greatestId = (int)($row['ID'] ?? 0);

		/* Insert-if-absent instead of Option::set(): the option cache of this process may miss a threshold
		a concurrent first call has already stored, and that earlier value must not be overwritten. */
		$connectionPool = Application::getInstance()->getConnectionPool();
		$connectionPool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			$helper = $connection->getSqlHelper();
			$name = $helper->forSql(self::THRESHOLD_OPTION_NAME);
			$connection->queryExecute($helper->getInsertIgnore(
				'b_option',
				' (MODULE_ID, NAME, VALUE) ',
				"VALUES ('crm', '{$name}', '{$greatestId}')",
			));
			$stored = $connection->queryScalar(
				"SELECT VALUE FROM b_option WHERE MODULE_ID = 'crm' AND NAME = '{$name}'"
			);
		}
		finally
		{
			$connectionPool->useMasterOnly(false);
		}

		if (!is_string($stored))
		{
			// the stored row is not visible here (e.g. an outer transaction snapshot), so nothing is overwritten
			return $greatestId;
		}

		// the value stored already: this only drops the option caches that lack it
		Option::set('crm', self::THRESHOLD_OPTION_NAME, $stored);

		return (int)$stored;
	}

	public static function isNewForUser(int $categoryId, int $userId): bool
	{
		return $categoryId > 0
			&& $categoryId > self::getThreshold()
			&& \CUserOptions::GetOption(self::USER_OPTION_CATEGORY, (string)$categoryId, null, $userId) === null
		;
	}

	public static function recordVisit(
		string $originalComponentPage,
		bool $isRestricted,
		int $categoryId,
		int $userId,
	): bool
	{
		if (
			!in_array(
				$originalComponentPage,
				['category', 'kanbancategory', 'calendarcategory', 'activitycategory'],
				true,
			)
			|| $isRestricted
			|| $userId <= 0
			|| !self::isNewForUser($categoryId, $userId)
			|| !DealCategory::exists($categoryId)
		)
		{
			return false;
		}

		$readableIds = Container::getInstance()->getUserPermissions($userId)
			->category()->getAvailableForReadingCategoriesIds(\CCrmOwnerType::Deal)
		;
		if (!in_array($categoryId, $readableIds, true))
		{
			return false;
		}

		return \CUserOptions::SetOption(self::USER_OPTION_CATEGORY, (string)$categoryId, 'Y', false, $userId);
	}

	public static function eraseVisits(int $categoryId): void
	{
		\CUserOptions::DeleteOptionsByName(self::USER_OPTION_CATEGORY, (string)$categoryId);
	}
}
