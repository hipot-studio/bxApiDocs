<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version;

use Bitrix\Main\Type\DateTime;

/**
 * ALG-10: turns an enriched AI-agents grid row into the render parameters of its
 * version cell (DTO-10).
 *
 * Reads the row and nothing else: the version state is already batch-enriched by
 * UpgradeAvailabilityService and the clickable predicate by AiAgentsGridHelper, so
 * the cell adds no per-row queries and asks for no rights of its own.
 */
final class VersionCellResolver
{
	/**
	 * @param array $row An enriched grid row. Expected keys: ID, SYSTEM_CODE, MODIFIED, the
	 *   UpgradeAvailabilityDto fields isComparable, hasSystemOrigin, hasNewVersion, isCustomized,
	 *   plus canUpgrade. Both isComparable and hasSystemOrigin read as false when missing: the row
	 *   did not come from the grid path, so nothing was compared for it and no link to a reference
	 *   is established. A missing canUpgrade reads as false for the same reason, and that is also
	 *   what a disabled feature leaves behind: the enrichment that sets it is closed by the flag.
	 */
	public function resolve(array $row): VersionCellDto
	{
		if (!empty($row['SYSTEM_CODE']))
		{
			return new VersionCellDto(date: $this->timestampOrNull($row['MODIFIED'] ?? null));
		}

		return new VersionCellDto(
			state: $this->resolveState($row),
			templateId: $this->templateIdOrNull($row['ID'] ?? null),
			canUpgrade: (bool)($row['canUpgrade'] ?? false),
		);
	}

	private function resolveState(array $row): VersionCellState
	{
		// The four states below are read off hasNewVersion/isCustomized, and a pair of false flags
		// only means "up to date" once the comparison behind them actually happened. A row that was
		// not compared - no installed version, no reference, an unreadable revision - falls into one
		// of the two categories that have no version to show.
		if (!(bool)($row['isComparable'] ?? false))
		{
			if ((bool)($row['hasSystemOrigin'] ?? false))
			{
				return VersionCellState::Undetermined;
			}

			return VersionCellState::ManualBuild;
		}

		$hasNewVersion = (bool)($row['hasNewVersion'] ?? false);
		$isCustomized = (bool)($row['isCustomized'] ?? false);

		if ($hasNewVersion && $isCustomized)
		{
			return VersionCellState::CustomizedUpgradeAvailable;
		}

		if ($hasNewVersion)
		{
			return VersionCellState::UpgradeAvailable;
		}

		if ($isCustomized)
		{
			return VersionCellState::Customized;
		}

		return VersionCellState::UpToDate;
	}

	private function timestampOrNull(mixed $value): ?int
	{
		return $value instanceof DateTime ? $value->getTimestamp() : null;
	}

	private function templateIdOrNull(mixed $value): ?int
	{
		$templateId = filter_var($value, FILTER_VALIDATE_INT, [
			'options' => [
				'min_range' => 1,
			],
		]);

		return $templateId === false ? null : $templateId;
	}
}
