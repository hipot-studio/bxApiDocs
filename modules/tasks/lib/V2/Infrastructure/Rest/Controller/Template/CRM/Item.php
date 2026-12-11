<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template\CRM;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Access\TemplateAccessChecker;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Infrastructure\Rest\Dto\CrmItemDto;
use Bitrix\Tasks\V2\Infrastructure\Rest\Exception\Template\NotFoundException;
use Bitrix\Tasks\V2\Infrastructure\Rest\Request\Template\CRM\Item\ListRequest;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Integration\CRM\Provider\CrmItemProvider;
use Bitrix\Tasks\V2\Public\Provider\Params\Template\TemplateParams;
use Bitrix\Tasks\V2\Public\Provider\Template\TemplateProvider;

#[DtoType(CrmItemDto::class)]
class Item extends RestController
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
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CRM_ITEM_LISTACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_INFRASTRUCTURE_REST_CONTROLLER_TEMPLATE_CRM_ITEM_LISTACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function listAction(
		ListRequest $request,
		TemplateProvider $templateProvider,
		CrmItemProvider $crmItemProvider,
		TemplateAccessChecker $accessChecker,
	): ListResponse
	{
		$accessChecker->assertCanRead($request->templateId, $this->context);

		$template = $templateProvider->get(new TemplateParams(
			templateId: $request->templateId,
			userId: $this->userId,
			group: false,
			members: false,
			checkLists: false,
			crm: true,
			tags: false,
			subTemplates: false,
			userFields: false,
			relatedTasks: false,
			permissions: false,
			parent: false,
			checkTemplateAccess: false,
			params: false,
		));
		if ($template === null)
		{
			throw new NotFoundException($request->templateId);
		}

		$items = $crmItemProvider->getByIdsByTemplateId(
			ids: $template->crmItemIds ?? [],
			templateId: $request->templateId,
			userId: $this->userId,
		);
		$dtoCollection = new DtoCollection(CrmItemDto::class);
		foreach ($items as $item)
		{
			$dtoCollection->add(CrmItemDto::fromEntity($item, $request));
		}

		return new ListResponse($dtoCollection);
	}
}
