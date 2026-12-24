<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller\Employee;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\StaffTrack\Dictionary\EmployeeOfficeCardStatus;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\AbstractOfficeRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\EmployeeLocationDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeResultErrorMap;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficesRestFeature;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\DepartmentLocationsRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\RestFeatureAvailability;
use Bitrix\StaffTrack\Item\EmployeeOfficeCard;
use Bitrix\StaffTrack\Public\Provider\EmployeeOfficeProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;

class Location extends AbstractOfficeRestController
{
	protected ?string $dtoClass = EmployeeLocationDto::class;

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function getAction(int $userId): GetResponse
	{
		$result = $this->getEmployeeOfficeProvider()->getLocation($this->getCurrentUserId(), $userId);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_PROFILE,
			$userId,
		);

		return new GetResponse($this->toDto($userId, $result->getData()['card']));
	}

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function listAction(DepartmentLocationsRequest $request): ListResponse
	{
		$pagination = $request->pagination ?? PaginationStructure::create([]);
		$result = $this->getEmployeeOfficeProvider()->getDepartmentLocations(
			$this->getCurrentUserId(),
			$request->departmentId,
			$pagination->getLimit(),
			$pagination->getOffset(),
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_DEPARTMENT,
			$request->departmentId,
		);

		$items = new DtoCollection(EmployeeLocationDto::class);
		foreach ($result->getData()['cards'] as $userId => $card)
		{
			$items->add($this->toDto((int)$userId, $card));
		}

		return new ListResponse($items);
	}

	protected function getFeatureAvailability(): RestFeatureAvailability
	{
		return new OfficesRestFeature($this->getAvailabilityProvider(), allowTariffLocked: true);
	}

	protected function getAvailabilityProvider(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function getEmployeeOfficeProvider(): EmployeeOfficeProvider
	{
		return new EmployeeOfficeProvider();
	}

	private function toDto(int $userId, EmployeeOfficeCard $card): EmployeeLocationDto
	{
		$isAvailable = $card->status === EmployeeOfficeCardStatus::AVAILABLE;

		$location = new EmployeeLocationDto();
		$location->userId = $userId;
		$location->status = $card->status->value;
		$location->office = $isAvailable
			? ['id' => (int)$card->officeId, 'title' => (string)$card->title, 'address' => $card->address]
			: null
		;
		$location->presence = $isAvailable ? $card->presence?->value : null;

		return $location;
	}
}
