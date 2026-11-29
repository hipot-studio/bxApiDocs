<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Provider\Quota;

use Bitrix\Disk\Internal\Service\Quota\QuotaAssignmentPreview;
use Bitrix\Disk\Internal\Service\Quota\QuotaRecipientResolver;
use Bitrix\Disk\Internal\Service\Quota\QuotaSelectionCoverage;

/**
 * Reads who the recipients of a bulk quota assignment are; changes no quota.
 */
class QuotaRecipientProvider
{
	public function __construct(
		private readonly QuotaRecipientResolver $recipientResolver,
		private readonly QuotaSelectionCoverage $selectionCoverage,
		private readonly QuotaAssignmentPreview $assignmentPreview,
	)
	{
	}

	/**
	 * @return list<array{entityType: string, entityId: int, includeNested: bool}>|null Null for invalid input.
	 */
	public function normalizeEntities(mixed $raw): ?array
	{
		return QuotaRecipientResolver::normalize($raw);
	}

	/**
	 * @param list<array{entityType: string, entityId: int, includeNested: bool}> $entities Normalized items.
	 * @return array{groups: list<array{key: string, userIds: int[]}>, unavailable: string[]}
	 */
	public function resolveRecipients(array $entities): array
	{
		return $this->recipientResolver->resolve($entities);
	}

	/**
	 * @param int[] $userIds
	 * @return array{departments: list<array{id: int, includeNested: bool, name: string, userIds: int[]}>}
	 */
	public function describeSelection(array $userIds): array
	{
		return $this->selectionCoverage->describe($userIds);
	}

	/**
	 * @param int[] $userIds
	 * @param int $quotaGb Limit in whole gigabytes.
	 * @return array{
	 *     activeUserIds: int[],
	 *     excluded: list<array{userId: int, name: string}>,
	 *     existingCount: int,
	 *     existingSizes: int[],
	 *     belowUsageCount: int,
	 *     unknownUsageCount: int,
	 * }
	 */
	public function previewAssignment(array $userIds, int $quotaGb): array
	{
		return $this->assignmentPreview->preview($userIds, $quotaGb);
	}
}
