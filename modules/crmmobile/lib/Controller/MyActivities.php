<?php

declare(strict_types=1);

namespace Bitrix\CrmMobile\Controller;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\CrmMobile\MyActivities\ActivityCompleteAccess;
use Bitrix\CrmMobile\MyActivities\ActivityListPageItem;
use Bitrix\CrmMobile\MyActivities\ActivityListQuery;
use Bitrix\CrmMobile\MyActivities\ActivityViewQuery;
use Bitrix\CrmMobile\MyActivities\ListItemMapper;
use Bitrix\CrmMobile\MyActivities\Preset;
use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\UI\PageNavigation;

/**
 * Activities of the current user for the JN section "My activities".
 */
class MyActivities extends Base
{
	public function configureActions(): array
	{
		return [
			'loadItems' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
			'get' => [
				'+prefilters' => [
					new CloseSession(),
				],
			],
		];
	}

	/**
	 * @param array{presetId?: string, search?: string} $extra
	 */
	public function loadItemsAction(PageNavigation $pageNavigation, array $extra = []): ?array
	{
		$container = Container::getInstance();
		$userId = $container->getContext()->getUserId();
		$permissions = $container->getUserPermissions($userId);
		if (!$permissions->entityType()->canReadSomeItemsInCrmOrAutomatedSolutions())
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$presetId = $extra['presetId'] ?? null;
		$search = $extra['search'] ?? '';

		$rows = $this->createListQuery($userId)->execute(
			Preset::fromRequest(is_string($presetId) ? $presetId : null),
			is_string($search) ? $search : '',
			$pageNavigation->getOffset(),
			$pageNavigation->getLimit(),
		);

		return [
			'items' => array_map(
				static fn(ActivityListPageItem $item): array => $item->toArray(),
				$this->createListItemMapper($permissions)->mapList($rows),
			),
		];
	}

	/**
	 * An activity the user cannot read is answered as a missing one.
	 */
	public function getAction(int $activityId): ?array
	{
		$userId = Container::getInstance()->getContext()->getUserId();
		$activity = $activityId > 0 ? $this->createViewQuery($userId)->execute($activityId) : null;
		if ($activity === null)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		return [
			'activity' => $activity->toArray(),
		];
	}

	protected function createListQuery(int $userId): ActivityListQuery
	{
		return new ActivityListQuery($userId);
	}

	protected function createListItemMapper(UserPermissions $permissions): ListItemMapper
	{
		return new ListItemMapper(
			completeAccess: ActivityCompleteAccess::forPermissions($permissions->getCrmPermissions()),
		);
	}

	protected function createViewQuery(int $userId): ActivityViewQuery
	{
		return new ActivityViewQuery($userId);
	}
}
