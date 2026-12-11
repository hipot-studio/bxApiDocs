<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Integration\Crm\DealCategoryProvider;
use Bitrix\Main\Engine\CurrentUser;

class DealCategory extends BaseController
{
	private int $userId;
	private DealCategoryProvider $dealCategoryProvider;

	protected function init()
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
		$this->dealCategoryProvider = Container::getCrmDealCategoryProvider();
	}

	public function listAction(int|null $currentCategoryId = null): array
	{
		return $this->dealCategoryProvider->getCategories($this->userId, $currentCategoryId);
	}
}
