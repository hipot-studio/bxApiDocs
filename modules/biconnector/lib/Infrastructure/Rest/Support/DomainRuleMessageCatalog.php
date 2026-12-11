<?php

namespace Bitrix\BIConnector\Infrastructure\Rest\Support;

use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\DeleteDashboardOperation;
use Bitrix\BIConnector\Internal\Operation\Builder\Dashboard\PublishDashboardOperation;

/**
 * Operation refusal messages that are safe to answer with a localized phrase of their own.
 * Only an exact match counts: an unknown, dynamic or upstream text never gets a phrase here.
 */
final class DomainRuleMessageCatalog
{
	private const PREFIX = 'BICONNECTOR_REST_BUILDER_EXCEPTION_DOMAIN_RULE_';

	public static function phraseCode(string $message): ?string
	{
		$suffix = self::suffixes()[$message] ?? null;

		return $suffix === null ? null : self::PREFIX . $suffix;
	}

	/**
	 * @return array<string, string>
	 */
	private static function suffixes(): array
	{
		return [
			'Select at least one group.' => 'PLACEMENT_SELECT_GROUP',
			'Confirm scope changes with mode groups.' => 'PLACEMENT_CONFIRM_SCOPE_MODE',
			'An existing group membership is required.' => 'PLACEMENT_MEMBERSHIP_REQUIRED',
			'Unknown scope selection.' => 'PLACEMENT_UNKNOWN_SCOPE',
			'Scopes retained by groups cannot be removed.' => 'PLACEMENT_SCOPES_RETAINED_BY_GROUPS',
			'Dashboard is not a member of this group.' => 'PLACEMENT_NOT_GROUP_MEMBER',
			DeleteDashboardOperation::HAS_COPIES_EXPLANATION => 'DELETE_HAS_COPIES',
			PublishDashboardOperation::NO_TIME_RANGE_MESSAGE => 'PUBLISH_NO_TIME_RANGE',
			'Cannot revoke public share links of dashboard' => 'UNPUBLISH_INCOMPLETE',
			'Error while changing publish property in superset' => 'UNPUBLISH_INCOMPLETE',
			'Cannot save draft status of dashboard' => 'UNPUBLISH_INCOMPLETE',
			'Dashboard source exceeds the byte limit.' => 'LAYOUT_SOURCE_TOO_LARGE',
			'Dashboard source must contain valid JSON objects.' => 'LAYOUT_SOURCE_INVALID_JSON',
			'The dashboard layout is structurally broken.' => 'LAYOUT_BROKEN',
			'The operation batch exceeds its item limit.' => 'LAYOUT_BATCH_TOO_LARGE',
			'The layout answer exceeds the byte limit.' => 'LAYOUT_ANSWER_TOO_LARGE',
			'Dashboard source: incomplete_layout.' => 'LAYOUT_SOURCE_INCOMPLETE',
			'The layout write exceeds the byte limit.' => 'LAYOUT_WRITE_TOO_LARGE',
		];
	}
}
