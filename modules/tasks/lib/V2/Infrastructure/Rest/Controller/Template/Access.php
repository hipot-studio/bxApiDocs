<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Rest\Controller\Template;

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Tasks\V2\Infrastructure\Rest\Controller\ActionFilter\IsEnabledFilter;
use Bitrix\Tasks\V2\Internal\Access\Context\Context;
use Bitrix\Tasks\V2\Internal\Access\Service\TemplateRightService;
use Bitrix\Tasks\V2\Internal\Access\Task\ActionDictionary;

class Access extends RestController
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
		return [
			...parent::getDefaultPreFilters(),
			new IsEnabledFilter(),
		];
	}

	#[Title(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_ACCESS_GET_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'TASKS_V2_REST_CONTROLLER_TEMPLATE_ACCESS_GET_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function getAction(
		int $id,
		TemplateRightService $templateRightService,
	): ArrayResponse
	{
		if ($id <= 0)
		{
			throw new InvalidRequestFieldTypeException('id', 'integer');
		}

		$rights = $templateRightService->get(ActionDictionary::TEMPLATE_ACTIONS, $id, $this->userId);

		return new ArrayResponse($rights);
	}
}
