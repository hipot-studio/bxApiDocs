<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\Diagnostic;

final class CoworkAnnualSummaryLog
{
	public const AUDIT_TYPE_ID = 'VIBECODECONNECTOR_COWORK_ANNUAL_SUMMARY';

	public function recordFailure(int $year, string $reason, ?int $httpStatus): void
	{
		\CEventLog::Log(
			\CEventLog::SEVERITY_WARNING,
			self::AUDIT_TYPE_ID,
			'vibecodeconnector',
			(string)$year,
			json_encode(
				['reason' => $reason, 'httpStatus' => $httpStatus],
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
			),
		);
	}
}
