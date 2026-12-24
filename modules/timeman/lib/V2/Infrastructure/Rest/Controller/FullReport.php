<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Infrastructure\Rest\Controller;

use Bitrix\Main\Provider\Params\FilterInterface;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\AccessDeniedException;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Timeman\Security\UserPermissionsManager;
use Bitrix\Timeman\Service\DependencyManager;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\IntranetUserFilter;
use Bitrix\Timeman\V2\Infrastructure\Controller\ActionFilter\ToolEnabledFilter;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\FullReportDto;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\FullReportDtoMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Dto\Mapping\FullReportListRequestMapper;
use Bitrix\Timeman\V2\Infrastructure\Rest\Request\FullReport\ListRequest;
use Bitrix\Timeman\V2\Public\Provider\FullReportProvider;
use Bitrix\Timeman\V2\Public\Provider\Params\FullReport\Filter;

#[DtoType(FullReportDto::class)]
final class FullReport extends RestController
{
	protected function getDefaultPreFilters()
	{
		return [
			new ToolEnabledFilter(),
			...parent::getDefaultPreFilters(),
			new IntranetUserFilter(),
		];
	}

	/**
	 * The MCP bridge runs the action alone, the subquery of a relation is run by the REST server only: comments are
	 * hidden from the tool, or a select of them would come back as reports without comments.
	 */
	#[McpTool(
		toolSetCode: 'timeman_rest_v3_report_read',
		descriptionOverride: 'List the sent work reports of one employee for a day, a week or a month: text, plans,'
			. ' period and review state; drafts are never returned. filter.userId is required: one employee by "=",'
			. ' e.g. [["userId", "=", 7]]; the current user needs the right to read the worktime of that employee.'
			. ' filter.dateFrom and filter.dateTo compare the bounds of the report period as stored: dateFrom is 00:00'
			. ' of the first day, dateTo is 00:00 of the last day, not its end. Reports crossing an interval:'
			. ' dateTo >= its start and dateFrom < its end. Default order: dateFrom desc, then id desc.'
			. ' A page holds at most 20 reports, pass pagination.page for the next one. Without select only id is'
			. ' returned, name the fields you need explicitly. Comments are not returned here: pass the report ids'
			. ' to timeman_fullreport_comment_list.',
		hiddenFields: ['comments'],
	)]
	public function listAction(
		ListRequest $request,
		FullReportProvider $provider,
		FullReportDtoMapper $mapper,
	): ListResponse
	{
		$listParams = FullReportListRequestMapper::mapToListParams($request);
		$reportOwnerUserId = $this->extractReportOwnerUserId($listParams->filter);
		if (!$this->getAccessManager()->canReadWorktime($reportOwnerUserId))
		{
			throw new AccessDeniedException();
		}

		$reports = $provider->getSubmittedReports($listParams);

		return new ListResponse($mapper->mapCollection($reports, $request));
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

	private function extractReportOwnerUserId(?FilterInterface $filter): int
	{
		if (!$filter instanceof Filter)
		{
			throw new AccessDeniedException();
		}

		$userIds = $filter->getUserIds();
		if (count($userIds) !== 1)
		{
			throw new AccessDeniedException();
		}

		return $userIds[0];
	}
}
