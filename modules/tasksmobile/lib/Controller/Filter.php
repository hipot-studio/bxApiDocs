<?php

namespace Bitrix\TasksMobile\Controller;

use Bitrix\Main\Engine\ActionFilter\CloseSession;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Filter\Options;
use Bitrix\Mobile\Filter\FilterActionsTrait;
use Bitrix\Mobile\Filter\ListContext;
use Bitrix\Mobile\Filter\SavedFilterStorage;
use Bitrix\Socialnetwork\Component\WorkgroupList;
use Bitrix\TasksMobile\Cache\DeadlineCountersResetTrait;
use Bitrix\TasksMobile\Filter\FieldDescriptorNormalizer;
use Bitrix\TasksMobile\Filter\ListType;
use Bitrix\TasksMobile\Filter\RolePresets;
use Bitrix\TasksMobile\Filter\TaskListContext;
use Bitrix\Tasks\Helper;
use Bitrix\Tasks\Internals\Project\Provider;

Loader::requireModule('socialnetwork');

/**
 * Unified filter of the task lists plus the legacy preset actions the pre-filter screens still use.
 * Everything the unified filter does comes from the core trait; a task list is named by its
 * type and, for tasks, the project it belongs to.
 */
class Filter extends Controller
{
	use DeadlineCountersResetTrait;
	use FilterActionsTrait;

	/**
	 * Every action of this controller leaves the board of the actor as it was: a saved filter is a
	 * setting of a list, not task data, so neither the field dictionary nor a write over the presets
	 * can move a deadline. The list comes from the actions themselves - a filter action added later
	 * belongs here by the same reasoning.
	 */
	protected function getReadActionNames(): array
	{
		return array_keys($this->configureActions());
	}

	public function configureActions()
	{
		return $this->configureFilterActions() + [
			'getTaskListPresets' => [
				'+prefilters' => [new CloseSession()],
			],
			'getProjectListPresets' => [
				'+prefilters' => [new CloseSession()],
			],
			'getScrumListPresets' => [
				'+prefilters' => [new CloseSession()],
			],
			'getSearchBarPresets' => [
				'+prefilters' => [new CloseSession()],
			],
		];
	}

	protected function createListContext(array $context): ?ListContext
	{
		$listType = ListType::tryFrom((string)($context['listType'] ?? ListType::Tasks->value));
		if ($listType === null)
		{
			$this->addError(new Error('Unsupported list type.', 'UNSUPPORTED_LIST_TYPE'));

			return null;
		}

		$groupId = (int)($context['groupId'] ?? 0);

		return TaskListContext::make($listType, $groupId, (int)$this->getCurrentUser()->getId());
	}

	protected function getNormalizer(): FieldDescriptorNormalizer
	{
		return new FieldDescriptorNormalizer();
	}

	public function getTaskListPresetsAction(int $groupId = 0): array
	{
		$filterInstance = Helper\Filter::getInstance($this->getCurrentUser()->getId(), $groupId);
		RolePresets::enableForMobile();
		$filterOptions = $filterInstance->getOptions();
		$presets = $filterInstance->getAllPresets();
		$defaultPresetKey = $filterInstance->getDefaultPresetKey();

		foreach (array_keys($presets) as $id)
		{
			$filterSettings = ($filterOptions->getFilterSettings($id) ?? $filterOptions->getDefaultPresets()[$id]);
			$sourceFields = $filterInstance->getFilters();
			$presets[$id]['preparedFields'] = Options::fetchFieldValuesFromFilterSettings($filterSettings, [], $sourceFields);
		}

		return $this->preparePresetsForOutput($presets, $defaultPresetKey);
	}

	public function getProjectListPresetsAction(): array
	{
		$provider = new Provider($this->getCurrentUser()->getId(), WorkgroupList::MODE_TASKS_PROJECT);

		return $this->preparePresetsForOutput($provider->getPresets());
	}

	public function getScrumListPresetsAction(): array
	{
		$provider = new Provider($this->getCurrentUser()->getId(), WorkgroupList::MODE_TASKS_SCRUM);

		return $this->preparePresetsForOutput($provider->getPresets());
	}

	public function getSearchBarPresetsAction(int $groupId = 0): array
	{
		$filterInstance = (
			Helper\Filter::getInstance($this->getCurrentUser()->getId(), $groupId)->setGanttMode(false)
		);
		RolePresets::enableForMobile();

		$presets = $filterInstance->getAllPresets();
		$defaultPresetKey = $filterInstance->getDefaultPresetKey();

		return [
			'presets' => $this->preparePresetsForOutput($presets, $defaultPresetKey),
			'counters' => [],
		];
	}

	private function preparePresetsForOutput(array $presets, $defaultPresetKey = null): array
	{
		$presets = SavedFilterStorage::stripPseudoPresets($presets);

		if ($defaultPresetKey)
		{
			$presets[$defaultPresetKey]['default'] = true;
		}

		return array_map(
			static fn($key) => [
				'id' => $key,
				'name' => $presets[$key]['name'],
				'fields' => ($presets[$key]['preparedFields'] ?? []),
				'default' => (bool)$presets[$key]['default'],
			],
			array_keys($presets)
		);
	}
}
