<?php

namespace Bitrix\BizprocMobile\Controller\Action\Workflow;

use Bitrix\Bizproc;
use Bitrix\Bizproc\Api\Data\WorkflowStateService\WorkflowStateToGet;
use Bitrix\Bizproc\Api\Service\WorkflowCommentService;
use Bitrix\Bizproc\Api\Service\WorkflowStateService;
use Bitrix\BizprocMobile\UI\WorkflowUserGridView;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mobile\Provider\UserRepository;
use Bitrix\Mobile\UI\StatefulList\BaseAction;

class LoadListAction extends BaseAction
{
	public function run(PageNavigation $pageNavigation, array $extra = [])
	{
		$currentUserId = $this->getCurrentUser()->getId();

		if ($pageNavigation->getOffset() === 0)
		{
			Bizproc\Integration\Push\WorkflowPush::subscribeUser($currentUserId);

			$userCounters = new \Bitrix\Bizproc\Workflow\WorkflowUserCounters($currentUserId);
			$userCounters->sync();
		}

		$service = new WorkflowStateService();
		$toGet = new WorkflowStateToGet();

		$toGet->setFilterUserId($currentUserId);

		if (!empty($extra['filterPresetId']))
		{
			$toGet->setFilterPresetId($extra['filterPresetId']);
		}

		if (!empty($extra['filterSearchQuery']) && is_string($extra['filterSearchQuery']))
		{
			$toGet->setFilterSearchQuery($extra['filterSearchQuery']);
		}

		if (!empty($extra['filterParams']['ID']) && is_array($extra['filterParams']['ID']))
		{
			$toGet->setFilterWorkflowIds(
				array_map(
				'strval',
				$extra['filterParams']['ID'],
				)
			);
		}

		$toGet->setLimit($pageNavigation->getLimit());
		$toGet->setOffset($pageNavigation->getOffset());
		$toGet->setAdditionalSelectFields(['STARTED_BY', 'STATE_TITLE', 'TEMPLATE.NAME']);

		$result = $service->getList($toGet);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return $this->showErrors();
		}

		$userIds = [];
		$items = [];
		$workflowIds = [];
		foreach ($result->getWorkflowStatesCollection() as $workflowState)
		{
			$workflowView = new WorkflowUserGridView($workflowState, $currentUserId);
			$workflowView->setModified($result->getUserModified($workflowState->getId()));

			$items[] = $workflowView;
			$workflowIds[] = $workflowState->getId();

			$faces = $workflowView->getFaces();
			$userIds[] = $faces->getUniqueUserIds();
		}

		// The badge of a row is counted while the row is serialized, so the whole page is counted before
		// the answer leaves: a page of twenty then costs what a page of five does. The counting itself
		// belongs to bizproc, and a row asked about by itself still answers the way it always has.
		(new WorkflowCommentService())->primeUnreadCounters($workflowIds, (int)$currentUserId);

		return [
			'items' => $items,
			'users' => UserRepository::getByIds(array_merge(...$userIds)),
			'permissions' => [],
		];
	}
}
