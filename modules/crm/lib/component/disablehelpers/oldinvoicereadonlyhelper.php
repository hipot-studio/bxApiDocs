<?php

namespace Bitrix\Crm\Component\DisableHelpers;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Settings\InvoiceSettings;
use Bitrix\Crm\Settings\OldInvoiceSunset;
use Bitrix\Main\Config\Option;

final class OldInvoiceReadonlyHelper extends BaseDisableHelper
{
	public const INSTALL_DATE_OPTION = 'old_invoice_sunset_install_date';
	public const WARNING_LAST_SHOWN_FIELD = 'old_invoice_warning_alert_last_shown';
	public const EXPORT_ONLY_WARNING_LAST_SHOWN_FIELD = 'old_invoice_export_only_warning_alert_last_shown';
	public const LEGACY_LAST_SHOWN_FIELD = 'old_invoice_readonly_alert_last_time_shown_date';

	private const SUNSET_PERIOD_DAYS = 30;
	private const LAST_TIME_SHOWN_OPTION_NAME = 'timestamp';

	private static ?bool $readOnlyCache = null;

	public function __construct(private readonly ?int $now = null)
	{
	}

	public static function isOldInvoiceReadOnly(int $entityTypeId): bool
	{
		if ($entityTypeId !== \CCrmOwnerType::Invoice)
		{
			return false;
		}

		return self::computeReadOnly();
	}

	public function shouldEnforceReadOnly(): bool
	{
		return self::computeReadOnly();
	}

	public function canShowAlert(): bool
	{
		if ($this->getSunsetState()['phase'] !== 'warning' || !OldInvoiceAccess::hasInvoices())
		{
			return false;
		}

		if (Container::getInstance()->getUserPermissions()->isCrmAdmin())
		{
			return true;
		}

		$daysSinceLastTimeShown = $this->getDaysSinceLastTimeShown(
			self::EXPORT_ONLY_WARNING_LAST_SHOWN_FIELD,
			self::LAST_TIME_SHOWN_OPTION_NAME,
		);

		return $daysSinceLastTimeShown === null;
	}

	public function getJsParams(array $context = []): array
	{
		$isAdmin = Container::getInstance()->getUserPermissions()->isCrmAdmin();

		if ($this->getSunsetState()['phase'] === 'warning')
		{
			$contentOptions = [
				'daysUntilDisable' => $this->getDaysLeftUntilDisable(),
				'isAdmin' => $isAdmin,
			];

			if (!$isAdmin)
			{
				$contentOptions['lastTimeShownField'] = self::EXPORT_ONLY_WARNING_LAST_SHOWN_FIELD;
				$contentOptions['lastTimeShownOptionName'] = self::LAST_TIME_SHOWN_OPTION_NAME;
			}

			return [
				'contentName' => AlertContent::OLD_INVOICE_EXPORT_ONLY_WARNING->value,
				'contentOptions' => $contentOptions,
			];
		}

		return [
			'contentName' => AlertContent::OLD_INVOICE_READONLY->value,
			'contentOptions' => [
				'isAdmin' => $isAdmin,
			],
		];
	}

	private static function computeReadOnly(): bool
	{
		if (self::$readOnlyCache !== null)
		{
			return self::$readOnlyCache;
		}

		if (!InvoiceSettings::getCurrent()->isOldInvoicesEnabled())
		{
			return self::$readOnlyCache = true;
		}

		$installTimestamp = (int)Option::get('crm', self::INSTALL_DATE_OPTION, 0);
		if ($installTimestamp <= 0)
		{
			return self::$readOnlyCache = true;
		}

		$deadlineTimestamp = $installTimestamp + (self::SUNSET_PERIOD_DAYS * 86400);
		if (time() >= $deadlineTimestamp)
		{
			self::cleanupAfterTransitionToReadOnly();

			return self::$readOnlyCache = true;
		}

		return self::$readOnlyCache = false;
	}

	private function getDaysLeftUntilDisable(): int
	{
		return $this->getSunsetState()['daysUntilDisable'];
	}

	private function getSunsetState(): array
	{
		if ($this->now === null)
		{
			return OldInvoiceSunset::getState();
		}

		return OldInvoiceSunset::calculateState(
			$this->now,
			(int)Option::get('crm', OldInvoiceSunset::WARNING_START_OPTION, 0),
			Option::get('crm', 'old_invoice_enable', 'N') === 'Y',
			Option::get('crm', OldInvoiceSunset::ALLOW_ONLY_EXPORT_OPTION, 'N') === 'Y',
		);
	}

	private static function cleanupAfterTransitionToReadOnly(): void
	{
		Option::delete('crm', ['name' => self::INSTALL_DATE_OPTION]);
		\CUserOptions::DeleteOptionsByName('crm', self::WARNING_LAST_SHOWN_FIELD);
	}
}
