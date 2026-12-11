<?php

namespace Bitrix\Crm\Timeline\Rest\HistoryItem;

use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Crm\Traits\Singleton;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyHistoryGuard;
use Bitrix\Main\Engine\Response\DataType\Page;

final class ItemList
{
	use Singleton;

	private ListParams\Builder $listParamsBuilder;
	private ItemListQueries $queries;
	private PermissionChecker $permissionChecker;
	private ListAnswerMaker $answerMaker;


	public function __construct()
	{
		$this->listParamsBuilder = ListParams\Builder::getInstance();
		$this->queries = ItemListQueries::getInstance();
		$this->permissionChecker = PermissionChecker::getInstance();
		$this->answerMaker = ListAnswerMaker::getInstance();
	}

	public function execute(ListParams\Params $params, UserPermissions $userPermissions): ?Page
	{
		if (!$this->permissionChecker->userHasPermissionToEntity($params, $userPermissions))
		{
			return $this->emptyResult();
		}

		// One guard serves the request: the pipelines the queries are cut by are not read anew for the answer.
		$guard = new LegacyHistoryGuard();
		$closedChanges = $this->changesClosedTo($params, $userPermissions->getUserId(), $guard);

		$foundIds = $this->queries->queryTimelineIdsByFilter($params, $closedChanges);

		if (empty($foundIds))
		{
			return $this->emptyResult();
		}

		$rows = $this->queries->queryTimelineWithBindingsByIds($foundIds, $params->getOrder());

		$result = $this->answerMaker->makeAnswer(
			$params->getSelect(),
			$userPermissions,
			$rows,
			$this->recordsNamedBy($params),
			$guard,
		);

		return new Page(
			'items',
			$result,
			$this->queries->totalCount($params, $closedChanges),
		);
	}

	/**
	 * The changes of the fields closed to the reader: the queries of the page and of the total leave them out
	 * by themselves, so a page is as long as it says and the total tells nothing of them. Nothing is read for
	 * a list that cuts nothing: the guard asks the switch, the administrator of the hit and the settings before
	 * the roles of the reader ({@see LegacyHistoryGuard::mayCloseAnythingTo()}).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function changesClosedTo(ListParams\Params $params, int $readerId, LegacyHistoryGuard $guard): array
	{
		// Only an administrator lists without a record, and nothing is closed to an administrator.
		if (!$params->getFilter()->hasBindingsFilter() || !$guard->mayCloseAnythingTo($readerId))
		{
			return [];
		}

		return $guard->closedChangesOfList($params->getFilter()->getBindingsFilter(), $readerId);
	}

	/**
	 * The records the reader lists the entries of: he named them himself, and his right to read each is checked.
	 *
	 * @return list<array{ENTITY_TYPE_ID: int, ENTITY_ID: int}>
	 */
	private function recordsNamedBy(ListParams\Params $params): array
	{
		$records = [];
		foreach ((array)$params->getFilter()->getBindingsFilter() as $binding)
		{
			if (is_array($binding))
			{
				$records[] = [
					'ENTITY_TYPE_ID' => (int)($binding['ENTITY_TYPE_ID'] ?? 0),
					'ENTITY_ID' => (int)($binding['ENTITY_ID'] ?? 0),
				];
			}
		}

		return $records;
	}

	private function emptyResult(): Page
	{
		return new Page('items', [], 0);
	}



}
