<?php

namespace Bitrix\Market\Internal\Service\ReviewSupport;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Web\Uri;
use Bitrix\Market\Application\Installed;
use Bitrix\Market\Application\MarketDetail;
use Bitrix\Market\Detail\DetailType;
use Bitrix\Market\Link;

class ReviewSupportContext
{
	public function normalizeReviewRating(mixed $rating): ?int
	{
		if (is_string($rating) && preg_match('/^[1-3]$/D', $rating) === 1)
		{
			$rating = (int)$rating;
		}

		return is_int($rating) && $rating >= 1 && $rating <= 3 ? $rating : null;
	}

	/** @return array{status:'ready',appName:string,cardUrl:string}|array{status:'not_applicable'|'no_access'|'error'} */
	public function resolveReviewContext(string $appCode): array
	{
		try
		{
			if ($appCode === '' || !mb_check_encoding($appCode, 'UTF-8') || mb_strlen($appCode, 'UTF-8') > 128
				|| !$this->isCloud())
			{
				return ['status' => 'not_applicable'];
			}
			$detail = (new MarketDetail($appCode, DetailType::App))->getInfo();
			if (($detail['REDIRECT_TO_SUPPORT_CHAT'] ?? null) !== 'Y')
			{
				return ['status' => 'not_applicable'];
			}
			if (($detail['REVIEWS']['CAN_REVIEW'] ?? null) !== 'Y' || !$this->hasReviewForm($appCode))
			{
				return ['status' => 'no_access'];
			}
			if (!is_string($detail['NAME'] ?? null) || $detail['NAME'] === '')
			{
				return ['status' => 'error'];
			}
			$path = (new Uri(Link::getDetailPage(rawurlencode($appCode))))->getPath();
			if (!str_starts_with($path, '/') || str_starts_with($path, '//'))
			{
				return ['status' => 'error'];
			}

			return ['status' => 'ready', 'appName' => $detail['NAME'], 'cardUrl' => $this->getPortalOrigin() . $path];
		}
		catch (\Throwable)
		{
			return ['status' => 'error'];
		}
	}

	protected function isCloud(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function hasReviewForm(string $appCode): bool
	{
		return Installed::getByCode($appCode) !== [];
	}

	protected function getPortalOrigin(): string
	{
		$host = defined('BX24_HOST_NAME') ? (string)BX24_HOST_NAME : Option::get('main', 'server_name', '');
		if ($host === '' || preg_match('/^[a-z0-9.-]+$/iD', $host) !== 1)
		{
			throw new \RuntimeException('Portal origin is unavailable');
		}

		return 'https://' . $host;
	}
}
