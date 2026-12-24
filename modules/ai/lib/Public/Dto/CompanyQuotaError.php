<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Dto;

use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyQuotaDetails;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsDetailsProvider;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsUrlProvider;

Loc::loadMessages(__FILE__);

final class CompanyQuotaError
{
	public const CODE = 'LIMIT_IS_EXCEEDED_BAAS';
	private const FREE_PROMO_CODE = 'limit_subscription_market_access_buy_marketplus';
	private const PAID_PROMO_CODE = 'limit_new_ai';
	private const PAID_HELPDESK_PROMO_CODE = 'limit_subscription_market_ai_spent';

	/**
	 * Adds the company contract only after the caller has confirmed a company quota refusal.
	 *
	 * @param Error $legacyError Original error, including existing slider and message data.
	 * @param bool $confirmedCompanyQuota Confirmation from the quota refusal source, not an HTTP status.
	 * @param string $detailsUrl Company navigation URL supplied by the public URL provider.
	 * @param string|null $type Confirmed free/paid type; unknown values remain null.
	 * @param CompanyQuotaDetails|null $details Authoritative platform details, if available.
	 * @param bool $usePaidPromo Offer the paid promo before details in the interactive error handler.
	 * @param bool $useHelpdeskPaidPromo Include the paid promo even when the details URL is unavailable.
	 * @param bool $linkToHelpdeskPaidPromo Link to that campaign from the message formats.
	 * @return Error
	 */
	public static function fromConfirmedQuota(
		Error $legacyError,
		bool $confirmedCompanyQuota,
		string $detailsUrl,
		?string $type = null,
		?CompanyQuotaDetails $details = null,
		bool $usePaidPromo = true,
		bool $useHelpdeskPaidPromo = false,
		bool $linkToHelpdeskPaidPromo = false,
	): Error
	{
		if (!$confirmedCompanyQuota)
		{
			return $legacyError;
		}

		$customData = $legacyError->getCustomData();
		if (!is_array($customData))
		{
			$customData = [];
		}
		$type = in_array($type, ['free', 'paid'], true) ? $type : null;
		$sliderCode = $type === 'free' ? self::FREE_PROMO_CODE : null;
		$message = self::formatMessage($type, $details?->windowId, self::formatResetAt($details?->resetAt));
		$hasPaidHelpdeskPromo = $type === 'paid' && $usePaidPromo && $useHelpdeskPaidPromo;
		$actionCode = $hasPaidHelpdeskPromo && $linkToHelpdeskPaidPromo ? self::PAID_HELPDESK_PROMO_CODE : $sliderCode;
		$actionUrl = $actionCode === null ? $detailsUrl : '/stream/?feature_promoter=' . $actionCode;
		$hasAction = self::isPortalAction($actionUrl);
		$action = Loc::getMessage($type === 'free' ? 'AI_COMPANY_QUOTA_PROMO' : 'AI_COMPANY_QUOTA_DETAILS');
		$customData['sliderCode'] = $sliderCode;
		$customData['showSliderWithMsg'] = $sliderCode !== null;
		$customData['msgForIm'] = $message . ($hasAction ? "\n[URL=" . $actionUrl . ']' . $action . '[/URL]' : '');
		$customData['messageWithHtmlLink'] = self::formatHtmlMessage($message, $hasAction ? $actionUrl : null, $action);
		$mainData = is_array($customData['mainData'] ?? null) ? $customData['mainData'] : [];
		$customData['mainData'] = array_replace($mainData, [
			'sliderCode' => $customData['sliderCode'],
			'showSliderWithMsg' => $customData['showSliderWithMsg'],
			'msgForIm' => $customData['msgForIm'],
			'errorCode' => self::CODE,
		]);

		$navigation = ['detailsUrl' => $detailsUrl];
		if ($usePaidPromo && $type === 'paid' && ($hasAction || $useHelpdeskPaidPromo))
		{
			$navigation['promoCode'] = $actionCode === self::PAID_HELPDESK_PROMO_CODE ? $actionCode : self::PAID_PROMO_CODE;
			if ($useHelpdeskPaidPromo)
			{
				$navigation['useHelpdeskPromo'] = true;
			}
		}

		$customData['companyQuota'] = [
			'scope' => 'company',
			'type' => $type,
			'window' => in_array($details?->windowId, ['month', 'week', 'day'], true) ? $details->windowId : null,
			'blockedUntil' => $details?->resetAt?->format(DATE_ATOM),
			'navigation' => $navigation,
		];

		return new Error($message, self::CODE, $customData);
	}

	/** Presentation of a confirmed refusal when its owner only stores the terminal status. */
	public static function forCompanyViewer(): Error
	{
		$details = null;
		$url = '';
		if (Loader::includeModule('vibecodeconnector'))
		{
			if (method_exists(AiLimitsDetailsProvider::class, 'forCompany'))
			{
				$details = ServiceLocator::getInstance()->get(AiLimitsDetailsProvider::class)->forCompany();
			}

			if (class_exists(AiLimitsUrlProvider::class))
			{
				$url = (new AiLimitsUrlProvider())->getCompanyUrl();
			}
		}

		return self::fromConfirmedQuota(
			new Error('', self::CODE),
			true,
			$url,
			$details?->type,
			$details,
			useHelpdeskPaidPromo: true,
			linkToHelpdeskPaidPromo: true,
		);
	}

	/**
	 * Resolves the action in the portal web view from live or saved company quota data.
	 */
	public static function getWebActionUrl(array $quota): string
	{
		return self::buildWebActionUrl($quota, '/online/');
	}

	/** @return array{message: string, messageWithHtmlLink: string} */
	public static function formatForViewer(array $quota): array
	{
		$blockedUntil = $quota['blockedUntil'] ?? null;
		$resetAt = is_string($blockedUntil) ? DateTime::tryParse($blockedUntil, DATE_ATOM) : null;
		$type = $quota['type'] ?? null;
		$message = self::formatMessage($type, $quota['window'] ?? null, self::formatResetAt($resetAt));
		$url = self::buildWebActionUrl($quota, '/stream/');
		$label = Loc::getMessage($type === 'free' ? 'AI_COMPANY_QUOTA_PROMO' : 'AI_COMPANY_QUOTA_DETAILS');

		return [
			'message' => $message,
			'messageWithHtmlLink' => self::formatHtmlMessage($message, self::isPortalAction($url) ? $url : null, $label),
		];
	}

	private static function isPortalAction(string $url): bool
	{
		return str_starts_with($url, '/')
			&& !str_starts_with($url, '//')
			&& !preg_match('/[\x00-\x20\[\]<>"\'\\\\]/', $url)
		;
	}

	private static function formatHtmlMessage(string $message, ?string $url, ?string $label): string
	{
		return nl2br(htmlspecialcharsbx($message))
			. ($url !== null ? '<br><a href="' . htmlspecialcharsbx($url) . '">' . htmlspecialcharsbx($label) . '</a>' : '')
		;
	}

	private static function buildWebActionUrl(array $quota, string $promoPage): string
	{
		$navigation = $quota['navigation'] ?? [];
		$promoCode = match ($quota['type'] ?? null) {
			'free' => self::FREE_PROMO_CODE,
			'paid' => ($navigation['useHelpdeskPromo'] ?? false) === true ? ($navigation['promoCode'] ?? null) : null,
			default => null,
		};

		return is_string($promoCode) && $promoCode !== ''
			? $promoPage . '?feature_promoter=' . rawurlencode($promoCode)
			: ($navigation['detailsUrl'] ?? '')
		;
	}

	/** @param array{'#DATE#': string, '#TIME#': string}|null $resumeAt Localized end of the company quota block. */
	public static function formatMessage(
		?string $type,
		?string $window,
		?array $resumeAt,
		?string $languageId = null,
	): string
	{
		$type = match ($type) {
			'free', 'paid' => $type,
			default => '',
		};
		$window = match ($window) {
			'day', 'week', 'month' => $window,
			default => '',
		};
		$key = match ($type . ':' . $window) {
			'free:day' => 'AI_COMPANY_QUOTA_FREE_DAY',
			'free:week' => 'AI_COMPANY_QUOTA_FREE_WEEK',
			'free:month' => 'AI_COMPANY_QUOTA_FREE_MONTH',
			'free:' => 'AI_COMPANY_QUOTA_FREE',
			'paid:day' => 'AI_COMPANY_QUOTA_PAID_DAY',
			'paid:week' => 'AI_COMPANY_QUOTA_PAID_WEEK',
			'paid:month' => 'AI_COMPANY_QUOTA_PAID_MONTH',
			'paid:' => 'AI_COMPANY_QUOTA_PAID',
			':day' => 'AI_COMPANY_QUOTA_DAY',
			':week' => 'AI_COMPANY_QUOTA_WEEK',
			':month' => 'AI_COMPANY_QUOTA_MONTH',
			default => 'AI_COMPANY_QUOTA_EXHAUSTED',
		};
		$message = Loc::getMessage($key, null, $languageId);

		return $resumeAt === null
			? $message
			: $message . ' ' . Loc::getMessage('AI_COMPANY_QUOTA_RESUME_AT', $resumeAt, $languageId);
	}

	private static function formatResetAt(?DateTime $resetAt): ?array
	{
		if ($resetAt === null)
		{
			return null;
		}

		$local = DateTime::createFromTimestamp($resetAt->getTimestamp());
		if (\CTimeZone::Enabled())
		{
			$local->toUserTime();
		}
		$culture = Context::getCurrent()?->getCulture();
		$dateFormat = $culture?->getDayMonthFormat() ?: 'j F';
		$timeFormat = $culture?->getShortTimeFormat() ?: 'H:i';

		return [
			'#DATE#' => FormatDate($dateFormat, $local, false, Loc::getCurrentLang()),
			'#TIME#' => $local->format($timeFormat),
		];
	}
}
