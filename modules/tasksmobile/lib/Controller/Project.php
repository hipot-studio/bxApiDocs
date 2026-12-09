<?php

namespace Bitrix\TasksMobile\Controller;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Engine\Response;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\ObjectPropertyException;
use Bitrix\Main\SystemException;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Socialnetwork\Component\WorkgroupList;
use Bitrix\Socialnetwork\V2\Feature;
use Bitrix\Tasks\Internals\Project\Provider;
use Bitrix\Tasks\Internals\Project\Pull\PullDictionary;
use Bitrix\TasksMobile\Cache\DeadlineCountersResetTrait;
use Bitrix\TasksMobile\Filter\ProjectFilterState;

Loader::requireModule('socialnetwork');

class Project extends Controller
{
	use DeadlineCountersResetTrait;

	/**
	 * Watching the list writes a row in b_pull_watch and nothing else, and the project screen asks for it on
	 * every opening - a reset there would cost the board a recount for a subscription. Pinning stays out: it
	 * writes a user option all the same, and the screens ask for it only when the user pins something.
	 */
	protected function getReadActionNames(): array
	{
		return [
			'list',
			'startWatchList',
		];
	}

	/**
	 * @throws SqlQueryException
	 * @throws ObjectPropertyException
	 * @throws ArgumentException
	 * @throws SystemException
	 * @throws LoaderException
	 */
	public function listAction(
		array $filter = [],
		array $select = [],
		array $order = [],
		array $params = [],
		PageNavigation $pageNavigation = null
	): ?Response\DataType\Page
	{
		$projects = [];
		$isNewProjectsOn = class_exists(Feature::class) && Feature::isNewProjectsOn();
		$userId = (int)CurrentUser::get()->getId();

		$provider = new Provider(
			$userId,
			$params['mode'],
			$params['mode'] === WorkgroupList::MODE_TASKS_PROJECT && $isNewProjectsOn,
		);

		$mode = (string)$params['mode'];
		$requestPresetId = (string)($params['siftThroughFilter']['presetId'] ?? '');

		// the read half of this same request is answered by the pointer of the storage shared with the
		// web (resolvePresetId), so the filter the client applied is written before it is read: without
		// this, coming back to the list brings back the filter the user has already replaced
		ProjectFilterState::rememberApplied(
			$mode,
			$userId,
			$requestPresetId,
			ProjectFilterState::extractFormValues($filter),
		);

		$presetId = ProjectFilterState::resolvePresetId($mode, $userId, $requestPresetId, $filter);
		// the flag of the module decides whether the values of the form narrow the list at all: a client
		// already built keeps sending them after the flag is switched off, because the value of the flag
		// is mirrored on the device (the new screen does the same, ProjectV2Provider::normalizeFilter)
		$filter = ProjectFilterState::resolveRequestFilter($filter);

		$query = $provider->getPrimaryProjectsQuery($select);
		$query = $provider->getQueryWithFilter($query, $filter, $presetId);
		$query
			->setOrder($order)
			->setOffset($pageNavigation->getOffset())
			->setLimit($pageNavigation->getLimit())
			->countTotal(true)
		;
		$res = $query->exec();
		while ($project = $res->fetch())
		{
			$projects[$project['ID']] = $project;
		}

		if (!empty($projects))
		{
			$projects = $provider->fillIsExtranet($projects);
			$projects = $provider->fillActions($projects);
			$projects = $provider->fillTabsData($projects);
			$projects = $provider->fillAvatars($projects);
			$projects = $provider->fillMembers($projects);
			$projects = $provider->fillCounters($projects);

			$projects = $this->convertKeysToCamelCase($projects);
		}

		return new Response\DataType\Page('projects', array_values($projects), $res->getCount());
	}

	public function pinAction(int $projectId, string $mode): void
	{
		(new Provider(CurrentUser::get()->getId(), $mode))->pin([$projectId]);
	}

	public function unpinAction(int $projectId, string $mode): void
	{
		(new Provider(CurrentUser::get()->getId(), $mode))->unpin([$projectId]);
	}

	public function startWatchListAction(): bool
	{
		return \CPullWatch::Add(CurrentUser::get()->getId(), PullDictionary::PULL_PROJECTS_TAG, true);
	}
}
