<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Dto\ImplementationSection;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Web\Uri;

final class BlockAction
{
	private function __construct(
		public readonly string $type,
		public readonly string $value,
	)
	{
	}

	public static function link(string $url): self
	{
		if (
			!str_starts_with($url, '/')
			|| str_starts_with($url, '//')
			|| preg_match('/[\\\\\x00-\x20]/', $url) === 1
		)
		{
			throw new ArgumentException('A local URL is required.', 'url');
		}

		return new self('link', $url);
	}

	public static function featurePromoter(string $code): self
	{
		if (trim($code) === '')
		{
			throw new ArgumentException('A feature promoter code is required.', 'code');
		}

		return new self('featurePromoter', $code);
	}

	public static function sidePanel(string $url): self
	{
		if (
			!str_starts_with($url, '/')
			|| str_starts_with($url, '//')
			|| preg_match('/[\\\\\x00-\x20]/', $url) === 1
			|| (new Uri($url))->getHost() !== ''
		)
		{
			throw new ArgumentException('A local slider URL is required.', 'url');
		}

		return new self('sidePanel', $url);
	}
}
