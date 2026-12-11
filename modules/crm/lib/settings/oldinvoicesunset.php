<?php

namespace Bitrix\Crm\Settings;

use Bitrix\Main\Config\Option;

final class OldInvoiceSunset
{
	public const WARNING_START_OPTION = 'old_invoice_allow_only_export_warning_start';
	public const ALLOW_ONLY_EXPORT_OPTION = 'old_invoice_allow_only_export';
	public const PHASE_BEFORE = 'before';
	public const PHASE_WARNING = 'warning';
	public const PHASE_EXPORT_ONLY = 'export_only';

	private const WARNING_SECONDS = 30 * 86400;

	public static function isExportOnly(): bool
	{
		return Option::get('crm', 'old_invoice_enable', 'N') === 'Y'
			&& Option::get('crm', self::ALLOW_ONLY_EXPORT_OPTION, 'N') === 'Y';
	}

	public static function getState(): array
	{
		return self::calculateState(
			time(),
			(int)Option::get('crm', self::WARNING_START_OPTION, 0),
			Option::get('crm', 'old_invoice_enable', 'N') === 'Y',
			Option::get('crm', self::ALLOW_ONLY_EXPORT_OPTION, 'N') === 'Y',
		);
	}

	public static function calculateState(
		int $now,
		int $warningStart,
		bool $oldInvoiceEnabled,
		bool $allowOnlyExport,
	): array
	{
		$deadline = $warningStart > 0 ? $warningStart + self::WARNING_SECONDS : null;

		if ($oldInvoiceEnabled && $allowOnlyExport)
		{
			return [
				'phase' => self::PHASE_EXPORT_ONLY,
				'deadline' => $deadline,
				'daysUntilDisable' => 0,
			];
		}

		if (!$oldInvoiceEnabled || $warningStart <= 0 || $now < $warningStart)
		{
			return [
				'phase' => self::PHASE_BEFORE,
				'deadline' => $deadline,
				'daysUntilDisable' => 0,
			];
		}

		$secondsUntilDeadline = max(0, $deadline - $now);
		$daysUntilDisable = $secondsUntilDeadline < 86400
			? 0
			: (int)ceil($secondsUntilDeadline / 86400);

		return [
			'phase' => self::PHASE_WARNING,
			'deadline' => $deadline,
			'daysUntilDisable' => $daysUntilDisable,
		];
	}
}
