<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Controller\FullReport;

use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Timeman\Security\UserPermissionsManager;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\IntranetUserFilter;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\ToolEnabledFilter;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\FullReportCommentDto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\CommentMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\FullReport\CommentListRequest;
use Bitrix\Timeman\V2\Public\Provider\FullReportCommentProvider;

#[DtoType(FullReportCommentDto::class)]
final class Comment extends RestController
{
	private const PARENT_FIELD = 'reportId';

	protected function getDefaultPreFilters()
	{
		return [
			new ToolEnabledFilter(),
			...parent::getDefaultPreFilters(),
			new IntranetUserFilter(),
		];
	}

	#[McpTool(
		toolSetCode: 'timeman_rest_v3_report_read',
		descriptionOverride: 'List the published comments to sent work reports, by default in ascending id order;'
			. ' service messages are not returned. filter.reportId is required: one report by "=" or several by "in",'
			. ' e.g. [["reportId", "in", [12, 15]]]; take the ids from timeman_fullreport_list. The whole request is'
			. ' refused when a report does not exist, is not sent or the current user may not read the worktime of its'
			. ' author. A report prepared by AI has no comments. A page holds at most 20 comments, pass'
			. ' pagination.page for the next one. Without select only id is returned.',
	)]
	public function listAction(
		CommentListRequest $request,
		FullReportCommentProvider $provider,
		CommentMapper $mapper,
	): ListResponse
	{
		$query = $mapper->mapQuery($request, self::PARENT_FIELD);
		$this->checkReadAccess($query['ids'], $provider);

		$comments = $provider->getComments($query['ids'], $query['order'], $query['pager'], $query['fields']);

		return new ListResponse(
			$mapper->mapCollection($comments, FullReportCommentDto::class, self::PARENT_FIELD, $request),
		);
	}

	protected function getAccessManager(): UserPermissionsManager
	{
		global $USER;

		if (!$USER instanceof \CUser)
		{
			throw new AccessDeniedException();
		}

		return DependencyManager::getInstance()->getUserPermissionsManager($USER);
	}

	/**
	 * Every report is sent and its worktime is readable, or the whole request is refused: the answer does not tell
	 * a report that does not exist or is a draft from a report of somebody else.
	 *
	 * @param list<int> $reportIds
	 */
	private function checkReadAccess(array $reportIds, FullReportCommentProvider $provider): void
	{
		$ownerIds = $provider->getOwnerIds($reportIds);
		$accessManager = $this->getAccessManager();

		$readableOwnerIds = [];
		foreach ($reportIds as $reportId)
		{
			$ownerId = $ownerIds[$reportId] ?? null;
			if ($ownerId === null)
			{
				throw new AccessDeniedException();
			}

			if (isset($readableOwnerIds[$ownerId]))
			{
				continue;
			}

			if (!$accessManager->canReadWorktime($ownerId))
			{
				throw new AccessDeniedException();
			}

			$readableOwnerIds[$ownerId] = true;
		}
	}
}
