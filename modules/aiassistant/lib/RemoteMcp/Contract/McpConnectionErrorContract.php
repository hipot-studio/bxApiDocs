<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Contract;

final class McpConnectionErrorContract
{
	public const CATEGORY_AUTHORIZATION = 'authorization';
	public const CATEGORY_NETWORK = 'network';
	public const CATEGORY_GENERIC = 'generic';

	public const CODE_AUTH_INVALID_CREDENTIALS = 'AUTH_INVALID_CREDENTIALS';
	public const CODE_NETWORK_TIMEOUT = 'NETWORK_TIMEOUT';
	public const CODE_NETWORK_UNREACHABLE = 'NETWORK_UNREACHABLE';
	public const CODE_GENERIC_UNKNOWN = 'GENERIC_UNKNOWN';

	public static function normalizeCategory(mixed $category): string
	{
		$normalized = is_scalar($category) ? (string)$category : '';
		if (!in_array($normalized, self::getAllowedCategories(), true))
		{
			return self::CATEGORY_GENERIC;
		}

		return $normalized;
	}

	public static function normalizeCode(mixed $code): string
	{
		$normalized = is_scalar($code) ? (string)$code : '';
		if (!in_array($normalized, self::getAllowedCodes(), true))
		{
			return self::CODE_GENERIC_UNKNOWN;
		}

		return $normalized;
	}

	public static function getGenericCustomData(): array
	{
		return [
			'category' => self::CATEGORY_GENERIC,
			'code' => self::CODE_GENERIC_UNKNOWN,
		];
	}

	private static function getAllowedCategories(): array
	{
		return [
			self::CATEGORY_AUTHORIZATION,
			self::CATEGORY_NETWORK,
			self::CATEGORY_GENERIC,
		];
	}

	private static function getAllowedCodes(): array
	{
		return [
			self::CODE_AUTH_INVALID_CREDENTIALS,
			self::CODE_NETWORK_TIMEOUT,
			self::CODE_NETWORK_UNREACHABLE,
			self::CODE_GENERIC_UNKNOWN,
		];
	}
}
