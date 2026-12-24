<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;

final class OfficeScope
{
	/**
	 * @param int[] $officeIds
	 */
	private function __construct(
		public readonly bool $all,
		public readonly bool $openOffices,
		public readonly array $officeIds,
		public readonly bool $listedInAnyMode = false,
	)
	{
	}

	public static function all(): self
	{
		return new self(true, false, []);
	}

	public static function none(): self
	{
		return new self(false, false, []);
	}

	/**
	 * @param int[] $officeIds
	 */
	public static function of(bool $openOffices, array $officeIds): self
	{
		return new self(false, $openOffices, self::normalizeIds($officeIds));
	}

	/**
	 * @param int[] $officeIds
	 */
	public static function listed(array $officeIds): self
	{
		return new self(false, false, self::normalizeIds($officeIds), true);
	}

	public function isEmpty(): bool
	{
		return !$this->all && !$this->openOffices && $this->officeIds === [];
	}

	public function contains(int $officeId, OfficeStaffVisibility $mode): bool
	{
		if ($this->all)
		{
			return true;
		}

		if ($mode === OfficeStaffVisibility::ALL && $this->openOffices)
		{
			return true;
		}

		if ($mode === OfficeStaffVisibility::ALL && !$this->listedInAnyMode)
		{
			return false;
		}

		return in_array($officeId, $this->officeIds, true);
	}

	/**
	 * @param int[] $officeIds
	 * @return int[]
	 */
	private static function normalizeIds(array $officeIds): array
	{
		$officeIds = array_filter(array_map('intval', $officeIds), static fn (int $id): bool => $id > 0);
		$officeIds = array_values(array_unique($officeIds));
		sort($officeIds);

		return $officeIds;
	}
}
