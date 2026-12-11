<?php

namespace Bitrix\Crm\Controller\EntityDetails;

use Bitrix\Crm\Component\EntityDetails\CardView\LayoutBuilder;
use Bitrix\Crm\Controller\Base;
use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Service\Container;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use CCrmOwnerType;

final class CardView extends Base
{
	public const ERROR_UNSUPPORTED_TYPE = 'UNSUPPORTED_TYPE';

	public function configureActions(): array
	{
		$configureActions = parent::configureActions();
		$configureActions['load'] = [
			'+prefilters' => [
				new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				new ActionFilter\Scope(ActionFilter\Scope::AJAX),
			],
		];

		return $configureActions;
	}

	public function loadAction(
		int $entityTypeId,
		int $entityId,
		array $parts = [
			LayoutBuilder::PART_EDITOR,
			LayoutBuilder::PART_STAGES,
			LayoutBuilder::PART_TABS,
			LayoutBuilder::PART_MENUBAR,
		],
		array $tabIds = [],
		?string $menuBarId = null,
	): ?array
	{
		if (!$this->isSupportedEntityType($entityTypeId))
		{
			$this->addError(new Error(
				ErrorCode::getEntityTypeNotSupportedError($entityTypeId)->getMessage(),
				self::ERROR_UNSUPPORTED_TYPE,
			));

			return null;
		}

		$container = Container::getInstance();
		if ($entityId <= 0 || !$container->getUserPermissions()->item()->canRead($entityTypeId, $entityId))
		{
			$this->addError(ErrorCode::getAccessDeniedError());

			return null;
		}

		$item = $container->getFactory($entityTypeId)?->getItem($entityId);
		if ($item === null)
		{
			$this->addError(ErrorCode::getNotFoundError());

			return null;
		}

		$layout = (new LayoutBuilder($item, $container->getContext()->getUserId()))->build(
			array_values(array_filter($parts, 'is_string')),
			array_values(array_filter($tabIds, 'is_string')),
			$menuBarId,
		);

		$container->getPullManager()->subscribeOnCardView($layout['view']['configId']);

		return $layout;
	}

	private function isSupportedEntityType(int $entityTypeId): bool
	{
		if ($entityTypeId === CCrmOwnerType::Deal)
		{
			return true;
		}

		return
			CCrmOwnerType::isPossibleDynamicTypeId($entityTypeId)
			&& Container::getInstance()->getTypeByEntityTypeId($entityTypeId) !== null
		;
	}
}
