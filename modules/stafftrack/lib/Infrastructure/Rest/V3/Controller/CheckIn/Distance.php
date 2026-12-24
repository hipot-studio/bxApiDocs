<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller\CheckIn;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Enabled;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\AbstractCheckInRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\CheckInRestEnabledProvider;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto\CheckInDistanceDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request\CheckInDistanceListRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request\CheckInDistancePaginationStructure;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request\CheckInDistanceRequest;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriodDistanceProvider;

#[DtoType(CheckInDistanceDto::class)]
#[Enabled(CheckInRestEnabledProvider::class)]
class Distance extends AbstractCheckInRestController
{
	protected ?string $dtoClass = CheckInDistanceDto::class;

	/**
	 * @throws RestException
	 */
	#[Title('Distance of an employee by days')]
	#[Description(
		'Distance along the mobile points of the employee for each day of the period, for example to account'
		. ' fuel. dateFrom and dateTo are days YYYY-MM-DD in the employee time zone, the period is up to 31 days.'
	)]
	#[Enabled(CheckInRestEnabledProvider::class)]
	#[McpTool(
		toolSetCode: 'stafftrack_rest_v3_checkin_read',
		descriptionOverride: 'Get the distance one employee covered by days of a period, measured along the points'
			. ' recorded by the phone, for example to account fuel. userId, dateFrom and dateTo are required:'
			. ' dateFrom and dateTo are days YYYY-MM-DD in the employee time zone, the period is at most 31 days.'
			. ' Returns totalKm and for each day distanceKm, pointCount and isClosed; a day that is not closed'
			. ' is still in progress. The current user needs the right to see the check-ins of that employee.',
	)]
	public function getAction(CheckInDistanceRequest $request): GetResponse
	{
		$userId = $this->assertEmployeeReadable($request->userId);
		$period = $this->parsePeriod($request->dateFrom, $request->dateTo);

		return new GetResponse(
			CheckInDistanceDto::fromPeriodDistance($this->getDistanceProvider()->get($userId, $period)),
		);
	}

	/**
	 * @throws RestException
	 */
	#[Title('Distance of employees by days')]
	#[Description(
		'Distance by days for every employee the caller can read, up to 10 employees per page.'
		. ' dateFrom and dateTo are days YYYY-MM-DD in the employee time zone, the period is up to 31 days.'
	)]
	#[Enabled(CheckInRestEnabledProvider::class)]
	#[McpTool(
		toolSetCode: 'stafftrack_rest_v3_checkin_read',
		descriptionOverride: 'List the distance by days of a period for every employee whose check-ins the current'
			. ' user may see, measured along the points recorded by the phone. dateFrom and dateTo are required days'
			. ' YYYY-MM-DD in the employee time zone, the period is at most 31 days. A page holds at most'
			. ' 10 employees, pass pagination.offset for the next one. For one employee use'
			. ' stafftrack_checkin_distance_get.',
	)]
	public function listAction(CheckInDistanceListRequest $request): ListResponse
	{
		$period = $this->parsePeriod($request->dateFrom, $request->dateTo);
		$pagination = $request->pagination ?? CheckInDistancePaginationStructure::createDefault();
		$userIds = array_slice(
			$this->getReadableUserIds($this->getCurrentUserId()),
			$pagination->getOffset(),
			$pagination->getLimit(),
		);

		$items = new DtoCollection(CheckInDistanceDto::class);
		foreach ($userIds as $userId)
		{
			$items->add(CheckInDistanceDto::fromPeriodDistance($this->getDistanceProvider()->get($userId, $period)));
		}

		return new ListResponse($items);
	}

	protected function getDistanceProvider(): CheckInPeriodDistanceProvider
	{
		return new CheckInPeriodDistanceProvider();
	}
}
