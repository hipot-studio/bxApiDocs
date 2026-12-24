<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller\Office;

use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequiredFieldInRequestException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestAccessDeniedException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Exception\RestNotFoundException;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\AbstractOfficeRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficeEmployeeAddReportDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto\OfficeEmployeePreviewDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\OfficeResultErrorMap;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\AddOfficeEmployeesRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request\OfficeEmployeesRequest;
use Bitrix\StaffTrack\Public\Command\Office\AddEmployees;
use Bitrix\StaffTrack\Public\Command\Office\OfficeDto;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;
use Bitrix\StaffTrack\Public\Provider\OfficeStaffPreviewProvider;

class Employee extends AbstractOfficeRestController
{
	private const MOVES_FINGERPRINT_FIELD = 'movesFingerprint';

	protected ?string $dtoClass = OfficeEmployeePreviewDto::class;

	private ?OfficeProvider $officeProvider = null;
	private ?OfficeStaffPreviewProvider $staffPreviewProvider = null;

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function previewAction(OfficeEmployeesRequest $request): GetResponse
	{
		$userId = $this->getCurrentUserId();
		$officeId = $request->officeId;
		$this->assertOfficeIsEditable($userId, $officeId);

		$pagination = $request->pagination ?? PaginationStructure::create([]);
		$entities = $this->getStaffPreviewProvider()->buildSelectorEntities(
			$request->departmentIds,
			$request->withSubdepartments,
			$request->userIds,
		);

		$result = $this->getStaffPreviewProvider()->previewMovers(
			$userId,
			$entities,
			[],
			$pagination->getOffset(),
			$pagination->getLimit(),
			$officeId,
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_UPDATE,
			$officeId,
		);

		return new GetResponse(OfficeEmployeePreviewDto::fromPage($result->getData()));
	}

	/**
	 * @throws RestException
	 */
	#[Hidden]
	public function addAction(AddOfficeEmployeesRequest $request): GetResponse
	{
		$userId = $this->getCurrentUserId();
		$officeId = $request->officeId;
		$this->assertOfficeIsEditable($userId, $officeId);

		$fingerprint = $request->movesFingerprint;
		if ($fingerprint === null || $fingerprint === '')
		{
			throw new RequiredFieldInRequestException(self::MOVES_FINGERPRINT_FIELD);
		}

		$entities = $this->getStaffPreviewProvider()->buildSelectorEntities(
			$request->departmentIds,
			$request->withSubdepartments,
			$request->userIds,
		);

		$result = $this->createAddEmployeesCommand($userId)->execute(
			OfficeDto::createFromArray(['id' => $officeId]),
			$entities,
			$fingerprint === OfficeEmployeePreviewDto::NO_MOVES_FINGERPRINT ? '' : $fingerprint,
		);
		$this->getResultExceptionMapper()->throwIfFailed(
			$result,
			OfficeResultErrorMap::create(),
			OfficeResultErrorMap::REASON_UPDATE,
			$officeId,
		);

		return new GetResponse(OfficeEmployeeAddReportDto::fromReport($result->getData()));
	}

	protected function getOfficeProvider(): OfficeProvider
	{
		return $this->officeProvider ??= new OfficeProvider();
	}

	protected function getStaffPreviewProvider(): OfficeStaffPreviewProvider
	{
		return $this->staffPreviewProvider ??= new OfficeStaffPreviewProvider();
	}

	protected function createAddEmployeesCommand(int $userId): AddEmployees
	{
		return new AddEmployees($userId);
	}

	/**
	 * @throws RestNotFoundException
	 * @throws RestAccessDeniedException
	 */
	private function assertOfficeIsEditable(int $userId, int $officeId): void
	{
		if (!$this->getOfficeProvider()->exists($officeId))
		{
			throw new RestNotFoundException($officeId);
		}

		if (!$this->getOfficeProvider()->canUpdateOffice($userId, $officeId))
		{
			throw new RestAccessDeniedException(OfficeResultErrorMap::REASON_UPDATE);
		}
	}
}
