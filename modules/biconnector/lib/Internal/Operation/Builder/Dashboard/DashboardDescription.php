<?php

namespace Bitrix\BIConnector\Internal\Operation\Builder\Dashboard;

use Bitrix\BIConnector\Internal\Repository\Mapper\SupersetDashboardInfoMapper;
use Bitrix\BIConnector\Internal\Repository\SupersetDashboardInfoRepository;
use Bitrix\BIConnector\Public\Command\DashboardInfo\AddSupersetDashboardInfoCommand;
use Bitrix\BIConnector\Public\Command\DashboardInfo\UpdateSupersetDashboardInfoCommand;
use Bitrix\BIConnector\Public\Provider\SupersetDashboardInfoProvider;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * The description of a dashboard, kept where the "About the report" form of the dashboard edit keeps it:
 * the dashboard info row, written by the same commands. The other fields of the row stay as they are.
 */
final class DashboardDescription
{
	public const MAX_LENGTH = 2000;

	public static function read(int $dashboardId): ?string
	{
		try
		{
			$description = self::provider()->getByDashboardId($dashboardId)?->getDescription();
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_string($description) && $description !== '' ? $description : null;
	}

	/**
	 * @param string $description Trimmed; an empty one clears the description.
	 */
	public static function write(int $dashboardId, string $description): Result
	{
		$description = trim($description);
		$value = $description !== '' ? $description : null;
		try
		{
			$info = self::provider()->getByDashboardId($dashboardId);
			if ($info !== null && (int)$info->getId() > 0)
			{
				$result = (new UpdateSupersetDashboardInfoCommand(
					id: (int)$info->getId(),
					publishedById: $info->getPublishedById(),
					publishedDate: $info->getPublishedDate(),
					updatedById: $info->getUpdatedById(),
					updatedDate: $info->getUpdatedDate(),
					description: $value,
					imageId: $info->getImageId(),
				))->run();
			}
			elseif ($value === null)
			{
				return new Result();
			}
			else
			{
				$result = (new AddSupersetDashboardInfoCommand(dashboardId: $dashboardId, description: $value))->run();
			}
		}
		catch (\Throwable $exception)
		{
			return (new Result())->addError(new Error($exception->getMessage()));
		}

		return $result->isSuccess() ? new Result() : (new Result())->addErrors($result->getErrors());
	}

	private static function provider(): SupersetDashboardInfoProvider
	{
		return new SupersetDashboardInfoProvider(new SupersetDashboardInfoRepository(new SupersetDashboardInfoMapper()));
	}
}
