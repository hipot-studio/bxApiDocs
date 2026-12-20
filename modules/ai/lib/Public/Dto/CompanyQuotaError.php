<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Dto;

use Bitrix\Main\Context;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\CompanyQuotaDetails;

Loc::loadMessages(__FILE__);

final class CompanyQuotaError
{
	public const CODE = 'LIMIT_IS_EXCEEDED_BAAS';

	/**
	 * Adds the company contract only after the caller has confirmed a company quota refusal.
	 *
	 * @param Error $legacyError Original error, including existing slider and message data.
	 * @param bool $confirmedCompanyQuota Confirmation from the quota refusal source, not an HTTP status.
	 * @param string $detailsUrl Company navigation URL supplied by the public URL provider.
	 * @param string|null $type Confirmed free/paid type; unknown values remain null.
	 * @param CompanyQuotaDetails|null $details Authoritative platform details, if available.
	 * @param bool $usePaidPromo Offer the paid promo before details in the interactive error handler.
	 * @return Error
	 */
	public static function fromConfirmedQuota(
		Error $legacyError,
		bool $confirmedCompanyQuota,
		string $detailsUrl,
		?string $type = null,
		?CompanyQuotaDetails $details = null,
		bool $usePaidPromo = true,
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
		$sliderCode = $type === 'free' ? 'limit_subscription_market_access_buy_marketplus' : null;
		$message = self::formatMessage($type, $details?->windowId, self::formatResetAt($details?->resetAt));
		$actionUrl = $sliderCode === null ? $detailsUrl : '/stream/?feature_promoter=' . $sliderCode;
		$hasAction = str_starts_with($actionUrl, '/')
			&& !str_starts_with($actionUrl, '//')
			&& !preg_match('/[\x00-\x20\[\]<>"\'\\\\]/', $actionUrl);
		$action = Loc::getMessage($type === 'free' ? 'AI_COMPANY_QUOTA_PROMO' : 'AI_COMPANY_QUOTA_DETAILS');
		$customData['sliderCode'] = $sliderCode;
		$customData['showSliderWithMsg'] = $sliderCode !== null;
		$customData['msgForIm'] = $message . ($hasAction ? "\n[URL=" . $actionUrl . ']' . $action . '[/URL]' : '');
		$customData['messageWithHtmlLink'] = nl2br(htmlspecialcharsbx($message))
			. ($hasAction ? '<br><a href="' . htmlspecialcharsbx($actionUrl) . '">'
				. htmlspecialcharsbx($action) . '</a>' : '');
		$mainData = is_array($customData['mainData'] ?? null) ? $customData['mainData'] : [];
		$customData['mainData'] = array_replace($mainData, [
			'sliderCode' => $customData['sliderCode'],
			'showSliderWithMsg' => $customData['showSliderWithMsg'],
			'msgForIm' => $customData['msgForIm'],
			'errorCode' => self::CODE,
		]);

		$navigation = ['detailsUrl' => $detailsUrl];
		if ($usePaidPromo && $type === 'paid' && $hasAction)
		{
			$navigation['promoCode'] = 'limit_subscription_market_ai_spent';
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
