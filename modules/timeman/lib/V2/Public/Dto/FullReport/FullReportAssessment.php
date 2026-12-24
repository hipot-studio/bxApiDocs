<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Dto\FullReport;

enum FullReportAssessment: string
{
	case Pending = 'pending';
	case Approved = 'approved';
	case Disapproved = 'disapproved';
	case NotRequired = 'notRequired';
	case Confirmed = 'confirmed';

	public function hasAssessor(): bool
	{
		return match ($this)
		{
			self::Approved, self::Disapproved, self::Confirmed => true,
			self::Pending, self::NotRequired => false,
		};
	}
}
