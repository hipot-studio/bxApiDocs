<?php

namespace Bitrix\Intranet\License\Widget\Content;

use Bitrix\Intranet\CurrentUser;
use Bitrix\Intranet\License\ExpirationDate;
use Bitrix\Intranet\License\ExpirationNotifier;
use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main;
use Bitrix\Main\Type\Date;

class License extends BaseContent
{
	private const RENEW_BUTTON_DAYS_BEFORE_EXPIRATION = 60;
	private const REMAINDER_IN_DAYS_BEFORE_EXPIRATION = 30;
	private const DAYS_BEFORE_BLOCK = 15;

	private Main\License $license;
	private ExpirationNotifier $expirationNotifier;
	private bool $isCIS;
	private bool $isCurrentUserAdmin;

	public function __construct()
	{
		$this->license = Application::getInstance()->getLicense();
		$this->isCIS = in_array($this->license->getRegion(), ['ru', 'by', 'kz']);
		$this->expirationNotifier = new ExpirationNotifier();
		$this->isCurrentUserAdmin = CurrentUser::get()->canDoOperation('bitrix24_config');
	}

	public function getName(): string
	{
		return 'license';
	}

	public function getConfiguration(): array
	{
		if (!$this->isTimeBound() && !$this->license->isDemo())
		{
			return [
				'isAvailable' => false,
			];
		}

		$expiration = $this->createExpiration();

		return [
			'isAvailable' => true,
			'button' => $this->getButtonConfiguration($expiration),
			'more' => $this->getMoreInformationConfiguration(),
			'messages' => [
				'expired' => $this->getExpiredMessage(),
				'block' => $this->getBlockMessage(),
				'remainder' => $this->getRemainderMessage($expiration),
			],
			'isExpired' => $this->isExpiredBy($expiration),
			'isDemo' => $this->license->isDemo(),
			'isAlmostExpired' => $this->isAlmostExpired($expiration),
			'isAlmostBlocked' => $this->isAlmostBlocked($expiration),
			'name' => $this->getLicenseName($expiration),
		];
	}

	public function isExpired(): bool
	{
		return $this->isExpiredBy($this->createExpiration());
	}

	protected function createExpiration(): ExpirationDate
	{
		return new ExpirationDate($this->license->getExpireDate(), new Date());
	}

	protected function isTimeBound(): bool
	{
		return $this->license->isTimeBound();
	}

	private function isExpiredBy(ExpirationDate $expiration): bool
	{
		// A time-bound license without an expiration date is treated as expired.
		return $this->isTimeBound() && ($expiration->getDate() === null || $expiration->isPassed());
	}

	private function isAlmostExpired(ExpirationDate $expiration): bool
	{
		return $this->isTimeBound() && $this->expirationNotifier->shouldNotifyAboutAlmostExpiration($expiration);
	}

	private function isAlmostBlocked(ExpirationDate $expiration): bool
	{
		return $this->isExpiredBy($expiration) && !$expiration->addDays(self::DAYS_BEFORE_BLOCK)->isPassed();
	}

	private function getButtonConfiguration(ExpirationDate $expiration): array
	{
		$daysLeft = $expiration->getDaysLeft();
		$isAvailable =
			$this->license->isDemo()
			|| ($daysLeft !== null && $daysLeft < self::RENEW_BUTTON_DAYS_BEFORE_EXPIRATION)
		;

		if ($this->license->isDemo())
		{
			return [
				'text' => Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_BUTTON_TEXT_DEMO'),
				'link' => (new Main\License\UrlProvider())->getPriceTableUrl(),
				'isAvailable' => $isAvailable,
			];
		}

		return [
			'text' => Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_BUTTON_TEXT_RENEW'),
			'link' => $this->isCIS
				? SITE_DIR . 'bitrix/admin/buy_support.php'
				: (new Main\License\UrlProvider())->getPurchaseHistoryUrl(),
			'isAdminRestricted' => $this->isCIS && !$this->isCurrentUserAdmin,
			'type' => $this->isCIS ? 'GET' : 'POST',
			'hashKey' => $this->isCIS ? null : $this->license->getHashLicenseKey(),
			'isAvailable' => $isAvailable,
		];
	}

	private function getExpiredMessage(): ?string
	{
		$tillShortFormat = FormatDate(
			Context::getCurrent()?->getCulture()?->getDayMonthFormat(),
			$this->license->getExpireDate()?->getTimestamp(),
		);

		return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_FINISH_DATE', [
			'#LICENSETILL#' => $tillShortFormat,
		]);
	}

	private function getBlockMessage(): ?string
	{
		$currentDate = (new Date())->getTimestamp();
		$licenseTill = $this->license->getExpireDate()?->add('+15 days')->getTimestamp();
		$blockDays = FormatDate(
			'ddiff',
			$currentDate,
			max($licenseTill, $currentDate));

		return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_REMAINDER_BLOCK_DAYS', [
			'#NUM_DAYS#' => $blockDays,
		]);
	}

	private function getRemainderMessage(ExpirationDate $expiration): ?string
	{
		$expireDate = $expiration->getDate();

		if (!$expireDate)
		{
			return null;
		}

		$expiredLicenseDate = $expireDate->getTimestamp();

		if ($expiration->isWithinDaysBefore(self::REMAINDER_IN_DAYS_BEFORE_EXPIRATION))
		{
			// Shifting back by the days left gives the same "today" the expiration is counted from.
			$currentDate = $expiration->addDays(-$expiration->getDaysLeft())->getDate()->getTimestamp();
			$remainder = FormatDate(
				"ddiff",
				$currentDate,
				$expiredLicenseDate);

			return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_REMAINDER_DAYS', [
				'#NUM_DAYS#' => $remainder,
			]);
		}

		$licenseTillShortFormat = FormatDate(
			Context::getCurrent()?->getCulture()?->getLongDateFormat(),
			$expiredLicenseDate,
		);

		return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_REMAINDER_DATE', [
			'#LICENSETILL#' => $licenseTillShortFormat,
		]);
	}

	private function getLicenseName(ExpirationDate $expiration): ?string
	{
		if ($this->license->isDemo())
		{
			return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_NAME_DEMO');
		}

		if ($this->isExpiredBy($expiration))
		{
			return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_NAME_DISABLED');
		}

		return Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_NAME_ACTIVE');
	}

	private function getMoreInformationConfiguration(): array
	{
		return [
			'text' => Loc::getMessage('INTRANET_LICENSE_WIDGET_CONTENT_LICENSE_MORE_INFORMATION'),
			'link' => SITE_DIR . 'bitrix/admin/update_system.php',
			'isAdminRestricted' => !$this->isCurrentUserAdmin,
		];
	}
}
