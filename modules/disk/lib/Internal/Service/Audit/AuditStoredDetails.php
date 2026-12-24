<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use Bitrix\Disk\Internal\Entity\Audit\AuditResult;
use Bitrix\Disk\Internal\Enum\Audit\AuditEventCode;

final class AuditStoredDetails
{
	public static function defaults(string $eventCode, string $result, string $targetType, ?string $subjectId): array
	{
		return match ($eventCode)
		{
			AuditEventCode::ObjectCreated->value => ['objectType' => $targetType],
			AuditEventCode::RightsSubjectAdded->value,
			AuditEventCode::RightsSubjectChanged->value,
			AuditEventCode::RightsSubjectRemoved->value => $subjectId === null ? [] : ['accessCode' => $subjectId],
			AuditEventCode::TrashcanEmptied->value => $subjectId === null ? [] : ['storageId' => (int)$subjectId],
			default => $result === AuditResult::SUCCESS ? self::successDetails($eventCode) : [],
		};
	}

	private static function successDetails(string $eventCode): array
	{
		return match ($eventCode)
		{
			AuditEventCode::PublicLinkPasswordEnabled->value => ['passwordEnabled' => true],
			AuditEventCode::PublicLinkPasswordDisabled->value => ['passwordEnabled' => false],
			AuditEventCode::PublicLinkDisabled->value => ['disabled' => true],
			AuditEventCode::RightsInheritanceEnabled->value => [
				'oldMode' => AuditRightsDiffBuilder::MODE_CUSTOM,
				'newMode' => AuditRightsDiffBuilder::MODE_INHERITED,
			],
			AuditEventCode::RightsInheritanceDisabled->value => [
				'oldMode' => AuditRightsDiffBuilder::MODE_INHERITED,
				'newMode' => AuditRightsDiffBuilder::MODE_CUSTOM,
			],
			AuditSettingsEventFactory::EVENT_ENABLED => ['oldEnabled' => 'N', 'newEnabled' => 'Y'],
			AuditSettingsEventFactory::EVENT_DISABLED => ['oldEnabled' => 'Y', 'newEnabled' => 'N'],
			default => [],
		};
	}
}
