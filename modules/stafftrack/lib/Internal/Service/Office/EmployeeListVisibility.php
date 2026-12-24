<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Access\OfficeStewardship;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Repository\OfficeAccessRequestRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;

/**
 * Whether a viewer may see the staff of an office by name: the card of an office and the page of its
 * staff both take the answer from here, so the two cannot drift apart.
 *
 * The mode of the office goes first. An office open to all shows its staff to every employee of the
 * intranet, and nothing else is read for it. A mode the caller has not read is read for the whole set at
 * once; an office the storage does not hold is taken to be on request.
 *
 * For an office on request four sources are joined by "or", and their order is the point of it. The row of
 * assignment goes first: one read by a unique key, it answers for the assigned employee without the chain of
 * the structure the circle stands on, and "assigned" is the row as it stands, whatever the state of the
 * account. The circle of custody goes second: its answer is remembered per user for the request, while the
 * row is read anew on every call. The offices the viewer manages as their office manager go third, by one
 * read of the index and only for the offices the first two left closed. The access granted on request goes
 * last and is read only for the offices still closed, all of them in one read.
 */
class EmployeeListVisibility
{
	protected OfficeEmployeeRepository $officeEmployeeRepository;
	protected OfficeAccessRequestRepository $officeAccessRequestRepository;
	protected OfficeRepository $officeRepository;

	public function __construct()
	{
		$this->officeEmployeeRepository = new OfficeEmployeeRepository();
		$this->officeAccessRequestRepository = new OfficeAccessRequestRepository();
		$this->officeRepository = new OfficeRepository();
	}

	/**
	 * Returns whether the viewer may see the staff of the office by name.
	 *
	 * @param int $officeId
	 * @param int $viewerId
	 * @param OfficeStaffVisibility|null $mode the mode of the office, when the caller has read its row
	 * @return bool
	 */
	public function isVisibleTo(int $officeId, int $viewerId, ?OfficeStaffVisibility $mode = null): bool
	{
		$modes = $mode === null ? [] : [$officeId => $mode];

		return $this->filterVisible([$officeId], $viewerId, $modes) !== [];
	}

	/**
	 * Returns those of the offices whose staff the viewer may see by name.
	 *
	 * @param int[] $officeIds
	 * @param int $viewerId
	 * @param array<int, OfficeStaffVisibility> $modes the modes the caller has read, by office
	 * @return int[] in the order the offices were asked in
	 */
	public function filterVisible(array $officeIds, int $viewerId, array $modes = []): array
	{
		if ($officeIds === [])
		{
			return [];
		}

		$modes += $this->readMissingModes($officeIds, $modes);

		$openOfficeIds = array_filter(
			$officeIds,
			static fn (int $officeId): bool => ($modes[$officeId] ?? null) === OfficeStaffVisibility::ALL,
		);
		$onRequestOfficeIds = array_values(array_diff($officeIds, $openOfficeIds));

		$visibleOfficeIds = $this->filterVisibleOnRequest($onRequestOfficeIds, $viewerId);
		if ($openOfficeIds !== [] && $this->isIntranetUser($viewerId))
		{
			$visibleOfficeIds = [...$visibleOfficeIds, ...$openOfficeIds];
		}

		return array_values(array_intersect($officeIds, $visibleOfficeIds));
	}

	public function getVisibleScope(int $viewerId): OfficeScope
	{
		if ($viewerId <= 0)
		{
			return OfficeScope::none();
		}

		if ($this->isCustodian($viewerId))
		{
			return OfficeScope::all();
		}

		$ownOfficeId = $this->officeEmployeeRepository->getOfficeIdsByUserIds([$viewerId])[$viewerId] ?? null;

		return OfficeScope::of(
			$this->isIntranetUser($viewerId),
			[
				...($ownOfficeId === null ? [] : [(int)$ownOfficeId]),
				...$this->getManagedOfficeIds($viewerId),
				...$this->getGrantedOfficeIdsByUser($viewerId),
			],
		);
	}

	protected function isCustodian(int $viewerId): bool
	{
		return OfficeCustody::getInstance()->isMember($viewerId);
	}

	/**
	 * @return int[]
	 */
	protected function getManagedOfficeIds(int $viewerId): array
	{
		return OfficeStewardship::getInstance()->getManagedOfficeIds($viewerId);
	}

	/**
	 * @param int[] $officeIds
	 * @return int[]
	 */
	protected function getGrantedOfficeIds(int $viewerId, array $officeIds): array
	{
		return $this->officeAccessRequestRepository->getGrantedOfficeIds($viewerId, $officeIds);
	}

	/**
	 * @return int[]
	 */
	protected function getGrantedOfficeIdsByUser(int $viewerId): array
	{
		return $this->officeAccessRequestRepository->getGrantedOfficeIdsByUser($viewerId);
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, OfficeStaffVisibility>
	 */
	protected function getStaffVisibilities(array $officeIds): array
	{
		return $this->officeRepository->getStaffVisibilityByIds($officeIds);
	}

	protected function isIntranetUser(int $viewerId): bool
	{
		return UserService::isIntranetUser($viewerId);
	}

	/**
	 * @param int[] $officeIds
	 * @param array<int, OfficeStaffVisibility> $modes
	 * @return array<int, OfficeStaffVisibility>
	 */
	private function readMissingModes(array $officeIds, array $modes): array
	{
		$missingOfficeIds = array_values(array_unique(array_diff($officeIds, array_keys($modes))));

		return $missingOfficeIds === [] ? [] : $this->getStaffVisibilities($missingOfficeIds);
	}

	/**
	 * @param int[] $officeIds
	 * @return int[]
	 */
	private function filterVisibleOnRequest(array $officeIds, int $viewerId): array
	{
		if ($officeIds === [])
		{
			return [];
		}

		$officeOfViewer = $this->officeEmployeeRepository->getOfficeIdsByUserIds([$viewerId])[$viewerId] ?? null;
		$foreignOfficeIds = array_filter($officeIds, static fn (int $officeId): bool => $officeId !== $officeOfViewer);
		if ($foreignOfficeIds === [] || $this->isCustodian($viewerId))
		{
			return $officeIds;
		}

		$closedOfficeIds = array_diff($foreignOfficeIds, $this->getManagedOfficeIds($viewerId));
		if ($closedOfficeIds !== [])
		{
			$grantedOfficeIds = $this->getGrantedOfficeIds($viewerId, array_values($closedOfficeIds));
			$closedOfficeIds = array_diff($closedOfficeIds, $grantedOfficeIds);
		}

		return array_values(array_diff($officeIds, $closedOfficeIds));
	}
}
