<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Controller;

use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Enabled;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Exception\RestException;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Structure\Filtering\Condition;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Filtering\Operator;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\AbstractCheckInRestController;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\CheckInListPageToken;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\CheckInRestEnabledProvider;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto\CheckInMarkerDto;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Request\CheckInListRequest;
use Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Response\CheckInListResponse;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarker;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodMarkerPosition;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriodMarkersProvider;

#[DtoType(CheckInMarkerDto::class)]
#[Enabled(CheckInRestEnabledProvider::class)]
class CheckIn extends AbstractCheckInRestController
{
	public const MAX_OFFSET = 1000;

	private const FILTER_FIELD = 'filter';
	private const PAGE_TOKEN_FIELD = 'pageToken';
	private const PAGINATION_FIELD = 'pagination';
	private const KIND_FIELD = 'kind';

	protected ?string $dtoClass = CheckInMarkerDto::class;

	/**
	 * @throws RestException
	 */
	#[Title('Check-in marks of employees')]
	#[Description(
		'Marks of the employee timeline for a period: manual check-ins, stays recorded by the phone and manual'
		. ' check-ins made during a stay. Without userId the marks of every employee the caller can read come'
		. ' in a row, employee by employee. dateFrom and dateTo are days YYYY-MM-DD in the employee time zone,'
		. ' the period is up to 31 days. filter accepts only kind with = and in,'
		. ' for example [["kind", "in", ["manual", "merged"]]]. A page holds 50 marks by default (pagination.limit'
		. ' up to 1000). For the next page pass pageToken = nextPageToken of the previous response with the same'
		. ' userId, dateFrom, dateTo and filter; nextPageToken null means there are no more marks.'
	)]
	#[Enabled(CheckInRestEnabledProvider::class)]
	#[McpTool(
		toolSetCode: 'stafftrack_rest_v3_checkin_read',
		descriptionOverride: 'List the check-in marks of employees for a period: manual check-ins (kind "manual"),'
			. ' stays at one place recorded by the phone (kind "stay") and manual check-ins made during a stay'
			. ' (kind "merged"). dateFrom and dateTo are required days YYYY-MM-DD in the employee time zone,'
			. ' the period is at most 31 days, e.g. dateFrom "2026-11-01", dateTo "2026-11-30". Pass userId for one'
			. ' employee; without it the marks of every employee whose check-ins the current user may see come in'
			. ' a row, employee by employee. filter accepts only kind with "=" or "in",'
			. ' e.g. [["kind", "in", ["manual", "merged"]]]. A mark holds the start in UTC and in the employee time'
			. ' zone, the end and duration of a stay, the comment of a manual check-in, coordinates and address.'
			. ' A page holds 50 marks by default (pagination.limit up to 1000). For the next page pass'
			. ' pageToken = nextPageToken of the previous response with the same userId, dateFrom, dateTo and filter;'
			. ' nextPageToken null means there are no more marks.',
	)]
	public function listAction(CheckInListRequest $request): CheckInListResponse
	{
		$userIds = $this->resolveEmployeeIds($request->userId);
		$period = $this->parsePeriod($request->dateFrom, $request->dateTo);
		$kinds = $this->parseKinds($request->filter);
		$pagination = $request->pagination ?? PaginationStructure::create([]);
		$scope = CheckInListPageToken::scopeOf($request->userId, $request->dateFrom, $request->dateTo, $kinds);
		$after = $this->parsePageToken($request->pageToken, $pagination, $scope, $period);

		$page = $this->getMarkersProvider()->getPage(
			$userIds,
			$period,
			$kinds,
			$pagination->getLimit(),
			$after,
			$pagination->getOffset(),
			$this->getCurrentUserId(),
		);

		$items = new DtoCollection(CheckInMarkerDto::class);
		foreach ($page->markers as $marker)
		{
			$items->add(CheckInMarkerDto::fromMarker($marker));
		}

		return new CheckInListResponse(
			$items,
			$page->next === null ? null : CheckInListPageToken::encode($page->next, $scope),
		);
	}

	protected function getMarkersProvider(): CheckInPeriodMarkersProvider
	{
		return new CheckInPeriodMarkersProvider();
	}

	/**
	 * @throws RequestValidationException
	 */
	private function parsePageToken(
		?string $pageToken,
		PaginationStructure $pagination,
		string $scope,
		LocalPeriod $period,
	): ?PeriodMarkerPosition
	{
		if ($pageToken === null)
		{
			if ($pagination->getOffset() > self::MAX_OFFSET)
			{
				$this->throwValidation(
					self::PAGINATION_FIELD,
					(string)Loc::getMessage('STAFFTRACK_REST_CHECK_IN_OFFSET_TOO_LARGE', ['#MAX#' => self::MAX_OFFSET]),
				);
			}

			return null;
		}

		if ($pagination->getOffset() > 0)
		{
			$this->throwValidation(
				self::PAGE_TOKEN_FIELD,
				(string)Loc::getMessage('STAFFTRACK_REST_CHECK_IN_PAGE_TOKEN_WITH_OFFSET'),
			);
		}

		$position = CheckInListPageToken::decode($pageToken, $scope, $period);
		if ($position === null)
		{
			$this->throwValidation(
				self::PAGE_TOKEN_FIELD,
				(string)Loc::getMessage('STAFFTRACK_REST_CHECK_IN_PAGE_TOKEN_INVALID'),
			);
		}

		return $position;
	}

	/**
	 * @return list<string>|null
	 * @throws RequestValidationException
	 */
	private function parseKinds(?FilterStructure $filter): ?array
	{
		if ($filter === null)
		{
			return null;
		}

		$conditions = $filter->getConjunctiveConditions(Operator::Equal, Operator::In);
		if (count($conditions) !== self::countConditions($filter))
		{
			$this->throwUnsupportedFilter();
		}

		$kinds = PeriodMarker::KINDS;
		foreach ($conditions as $condition)
		{
			if ($condition->getLeftOperand() !== self::KIND_FIELD)
			{
				$this->throwUnsupportedFilter();
			}

			$values = $condition->getOperator() === Operator::In
				? $condition->getRightOperand()
				: [$condition->getRightOperand()];
			$kinds = array_values(array_intersect($kinds, array_map(self::toKind(...), $values)));
		}

		return $kinds;
	}

	private static function countConditions(FilterStructure $filter): int
	{
		$count = 0;
		foreach ($filter->getConditions() as $condition)
		{
			$count += $condition instanceof Condition ? 1 : self::countConditions($condition);
		}

		return $count;
	}

	private static function toKind(mixed $value): string
	{
		return $value instanceof \BackedEnum ? (string)$value->value : (string)$value;
	}

	/**
	 * @throws RequestValidationException
	 */
	private function throwUnsupportedFilter(): never
	{
		$this->throwValidation(
			self::FILTER_FIELD,
			(string)Loc::getMessage('STAFFTRACK_REST_CHECK_IN_FILTER_UNSUPPORTED'),
		);
	}
}
