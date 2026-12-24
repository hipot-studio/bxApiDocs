<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller\Office;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\AbstractOfficeRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficeAccessDto;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;

class Access extends AbstractOfficeRestController
{
	/**
	 * @throws RestNotFoundException
	 */
	#[Hidden]
	public function getAction(?int $id = null): GetResponse
	{
		$userId = $this->getCurrentUserId();
		$access = new OfficeAccessDto();

		if ($id === null)
		{
			$access->create = $this->getOfficeProvider()->canCreateOfficeByCoordinates($userId);

			return new GetResponse($access);
		}

		if ($this->getOfficeProvider()->getSummaryById($id, $userId) === null)
		{
			throw new RestNotFoundException($id);
		}

		$officeProvider = $this->getOfficeProvider();
		$access->update = $officeProvider->canUpdateOffice($userId, $id);
		$access->delete = $officeProvider->canDeleteOffice($userId, $id);
		$access->manageAccess = $officeProvider->canManageOfficeAccess($userId, $id);
		$access->viewEmployees = $officeProvider->canViewOfficeEmployees($userId, $id);

		return new GetResponse($access);
	}

	protected function getOfficeProvider(): OfficeProvider
	{
		return new OfficeProvider();
	}
}
