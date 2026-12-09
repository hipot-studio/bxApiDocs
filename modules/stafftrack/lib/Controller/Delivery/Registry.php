<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Public\Provider\Delivery\RegistryProvider;

/**
 * Registry of the deliveries section: stafftrack.Delivery.Registry.*. The defaults of the base controller
 * (Authentication, Csrf) stay and the section filter is appended to them.
 */
class Registry extends Controller
{
	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @return array{clients: array}
	 */
	#[CloseSession]
	public function listAction(): array
	{
		return ['clients' => (new RegistryProvider($this->userId))->list()];
	}
}
