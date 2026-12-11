<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\Provider\Params\Pager;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\InvalidPaginationException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Mapping\Template\HistoryRecordDtoMapper;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\Template\HistoryRecordDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\History\CountRequest;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\History\ListRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Public\Provider\Template\Params\TemplateHistoryCountParams;
use Bitrix\Tasks\V2\Public\Provider\Template\Params\TemplateHistoryParams;
use Bitrix\Tasks\V2\Public\Provider\Template\TemplateHistoryProvider;

#[DtoType(HistoryRecordDto::class)]
class History extends RestController
{
	protected ?Context $context = null;
	protected int $userId;

	protected function init(): void
	{
		$this->userId = (int)CurrentUser::get()->getId();
		$this->context = new Context($this->userId);

		parent::init();
	}

	protected function getDefaultPreFilters(): array
	{
		return [...parent::getDefaultPreFilters(), new IsEnabledFilter()];
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_HISTORY_LISTACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_HISTORY_LISTACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function listAction(
		ListRequest $request,
		TemplateHistoryProvider $provider,
		HistoryRecordDtoMapper $mapper,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$templateId = $this->getTemplateId($request->filter);
		$this->checkReadAccess($templateId, $accessChecker);

		$pagination = $request->pagination ?? PaginationStructure::create([]);
		if ($pagination->getLimit() < 1)
		{
			throw new InvalidPaginationException(['limit' => $pagination->getLimit()]);
		}
		if ($pagination->getOffset() < 0)
		{
			throw new InvalidPaginationException(['offset' => $pagination->getOffset()]);
		}

		$logs = $provider->tail(new TemplateHistoryParams(
			templateId: $templateId,
			userId: $this->userId,
			pager: new Pager($pagination->getLimit(), $pagination->getOffset()),
			checkAccess: false,
		));

		return new ListResponse($mapper->mapToDtoCollection($logs, $templateId, $request));
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_HISTORY_COUNTACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_HISTORY_COUNTACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function countAction(
		CountRequest $request,
		TemplateHistoryProvider $provider,
		TemplateAccessChecker $accessChecker,
	): ArrayResponse
	{
		$templateId = $this->getTemplateId($request->filter);
		$this->checkReadAccess($templateId, $accessChecker);

		$count = $provider->count(new TemplateHistoryCountParams(
			templateId: $templateId,
			userId: $this->userId,
			checkAccess: false,
		));

		return new ArrayResponse(['count' => (int)$count]);
	}

	private function getTemplateId(?FilterStructure $filter): int
	{
		$conditions = $filter?->getSimpleFilterConditions();
		if (!isset($conditions['templateId']) || (int)$conditions['templateId'] <= 0)
		{
			throw new RequiredFieldInRequestException('filter');
		}

		return (int)$conditions['templateId'];
	}

	private function checkReadAccess(int $templateId, TemplateAccessChecker $accessChecker): void
	{
		$accessChecker->assertCanRead($templateId, $this->context);
	}
}
