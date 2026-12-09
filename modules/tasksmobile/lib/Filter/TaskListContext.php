<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Main;
use Bitrix\Mobile\Filter\ListContext;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Project\Provider\FilterDataProvider;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Project\ProjectFilter;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Scrum\Provider\ScrumFilterDataProvider;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Scrum\ScrumFilter;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Workgroup\Provider\WorkgroupFilterDataProvider;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Workgroup\UserWorkgroupFilter;
use Bitrix\Socialnetwork\V2\Infrastructure\Filter\Workgroup\WorkgroupFilter;
use Bitrix\Socialnetwork\V2\Internal\DI\Container;
use Bitrix\Tasks\Helper;
use Bitrix\Tasks\Integration\SocialNetwork\Group;

/**
 * One task-side list for the unified filter: tasks of a user or a project, and the socialnetwork
 * lists of projects, scrums and groups.
 *
 * The web filter of the list is built once and kept: its constructor reads the stored options and
 * the whole preset set, and one request asks the context for both the options and the fields.
 */
final class TaskListContext implements ListContext
{
	private ?Helper\Filter $tasksFilter = null;
	private ?SonetFilterContext $sonetFilter = null;

	private function __construct(
		private readonly ListType $listType,
		private readonly int $groupId,
		private readonly int $userId,
	)
	{
	}

	public static function make(ListType $listType, int $groupId, int $userId): self
	{
		return new self($listType, $groupId, $userId);
	}

	public function canRead(): bool
	{
		if (!$this->isTaskList() || $this->groupId <= 0)
		{
			return true;
		}

		// descriptors of a group filter carry its stage titles and epics, so an unchecked groupId
		// would expose the structure of any project by enumeration
		return Group::canReadGroupTasks($this->userId, $this->groupId);
	}

	public function getOptions(): Main\UI\Filter\Options
	{
		return $this->isTaskList()
			? $this->getTasksFilter()->getOptions()
			: $this->getSonetFilter()->filter->getOptions();
	}

	public function getFieldArrays(): array
	{
		if ($this->isTaskList())
		{
			return array_values($this->getTasksFilter()->getFilters());
		}

		$sonet = $this->getSonetFilter();

		// the web builds the descriptors of a socialnetwork list the same way - a Main\Filter\Filter
		// over the provider of that list (V2\Infrastructure\Grid\Workgroup\WorkgroupGrid)
		return (new Main\Filter\Filter($sonet->filter->getId(), $sonet->provider))->getFieldArrays();
	}

	/**
	 * A task list has one entity behind it and the web filter groups nothing: the form draws the
	 * flat list of fields.
	 */
	public function getSections(): array
	{
		return [];
	}

	private function isTaskList(): bool
	{
		return $this->listType === ListType::Tasks;
	}

	/**
	 * Configured exactly like the web task list: these actions write to the filter storage shared
	 * with the web, and an instance built differently would persist foreign presets into it.
	 * Without an explicit grid context getContexts() falls back to every context at once, and
	 * forcing role presets on would store presets the web hides until tasks.REMOVE_CONTROL is done.
	 */
	private function getTasksFilter(): Helper\Filter
	{
		return $this->tasksFilter ??= Helper\Filter::getInstance($this->userId, $this->groupId)->setGanttMode(false);
	}

	private function getSonetFilter(): SonetFilterContext
	{
		return $this->sonetFilter ??= $this->createSonetFilter();
	}

	private function createSonetFilter(): SonetFilterContext
	{
		// the extranet preset is part of the default set the web stores: building the filter without
		// the site id drops it from the presets and a save() would erase it from the shared storage
		$extranetSiteId = Container::getInstance()->getExtranetUserService()->getExtranetSiteId();
		$userId = $this->userId;

		if ($this->listType === ListType::Scrum)
		{
			$filter = new ScrumFilter(currentUserId: $userId, extranetSiteId: $extranetSiteId);

			return new SonetFilterContext($filter, new ScrumFilterDataProvider($filter->getId()));
		}

		if ($this->listType === ListType::Groups || $this->listType === ListType::UserGroups)
		{
			$isCommonMode = ($this->listType === ListType::Groups);
			$filter = $isCommonMode
				? new WorkgroupFilter(currentUserId: $userId, extranetSiteId: $extranetSiteId)
				: new UserWorkgroupFilter(
					currentUserId: $userId,
					contextUserId: $userId,
					extranetSiteId: $extranetSiteId,
				);

			return new SonetFilterContext(
				$filter,
				new WorkgroupFilterDataProvider(
					gridId: $filter->getId(),
					isCommonMode: $isCommonMode,
					currentUserId: $userId,
					contextUserId: $userId,
				),
			);
		}

		// the remaining supported type: the enum admits no other
		$filter = new ProjectFilter(currentUserId: $userId, extranetSiteId: $extranetSiteId);

		return new SonetFilterContext($filter, new FilterDataProvider($filter->getId()));
	}
}
