<?php

namespace Bitrix\Crm\Component\EntityDetails\TimelineMenuBar;

use Bitrix\Crm\Entity\EntityEditorConfigScope;
use Bitrix\Crm\Feature;
use Bitrix\Crm\Service\Container;

final class ComponentParams
{
	public static function build(
		int $entityTypeId,
		int $entityId,
		?int $categoryId,
		string $scope,
		string $guid,
		bool $readOnly,
		array $extras,
	): array
	{
		$container = Container::getInstance();

		$allowMoveItems = false;
		if (!$readOnly)
		{
			$allowMoveItems =
				$scope === EntityEditorConfigScope::PERSONAL
				|| $container->getUserPermissions()->isAdminForEntity($entityTypeId, $categoryId)
			;
		}

		return [
			'GUID' => $guid,
			'MENU_ID' => MenuIdResolver::getMenuId(
				$entityTypeId,
				(string)$container->getContext()->getUserId(),
				$categoryId,
			),
			'ALLOW_MOVE_ITEMS' => $allowMoveItems,
			'ENTITY_TYPE_ID' => $entityTypeId,
			'ENTITY_ID' => $entityId,
			'ENTITY_CATEGORY_ID' => $categoryId,
			'ENTITY_CONFIG_SCOPE' => $scope,
			'READ_ONLY' => $readOnly,
			'COMMENT_TEXT_EDITOR_ENABLED' => Feature::enabled(Feature\TimelineCommentTextEditor::class) === true,
			'EXTRAS' => [
				'IS_MY_COMPANY' => $extras['IS_MY_COMPANY'] ?? 'N',
				'ANALYTICS' => $extras['ANALYTICS'] ?? [],
			],
		];
	}
}
