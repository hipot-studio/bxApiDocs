<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection\Step;

class ConfigureMenuStep extends Step
{
	public const CODE = 'configure_menu';

	public function getAction(): ?Action
	{
		return Action::helpdesk('21061616');
	}

	public function isAlreadyDone(?int $responsibleId): bool
	{
		return $responsibleId !== null && $this->getMenuItems($responsibleId) !== [];
	}

	protected function getMenuItems(int $userId): array
	{
		$items = \CUserOptions::GetOption('intranet', 'left_menu_sorted_items_' . SITE_ID, null, $userId);

		return is_array($items) ? $items : [];
	}
}
