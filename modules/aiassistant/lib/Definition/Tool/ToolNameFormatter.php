<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Tool;

final class ToolNameFormatter
{
	public const SEPARATOR = '_';
	private const MAX_LENGTH = 64;
	private const UNSUPPORTED_CHARS_PATTERN = '/[^a-zA-Z0-9_-]/';

	public static function format(string $toolName): string
	{
		$sanitized = self::sanitize($toolName);

		if (strlen($sanitized) <= self::MAX_LENGTH)
		{
			return $sanitized;
		}

		return self::getPrefixedHash($toolName, $sanitized);
	}

	private static function sanitize(string $value): string
	{
		// Replace any disallowed characters with '-'
		$sanitized = preg_replace(self::UNSUPPORTED_CHARS_PATTERN, '-', $value) ?? '';

		// Collapse repeated hyphens and underscores separately
		$sanitized = preg_replace('/-+/', '-', $sanitized) ?? '';
		$sanitized = preg_replace('/_+/', '_', $sanitized) ?? '';

		// Trim leading/trailing separators
		$sanitized = trim($sanitized, '-_');

		return $sanitized !== '' ? $sanitized : 'x';
	}

	private static function hashSuffix(string $toolName): string
	{
		$raw = hash('sha256', $toolName, true);
		$hash = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

		return substr($hash, 0, 10);
	}

	private static function getPrefixedHash(string $toolName, string $sanitized): string
	{
		$hash = self::hashSuffix($toolName);
		$roomForPrefix = self::MAX_LENGTH - 1 - strlen($hash);
		$prefix = substr($sanitized, 0, max(0, $roomForPrefix));
		$prefix = rtrim($prefix, self::SEPARATOR);

		return $prefix !== ''
			? ($prefix . self::SEPARATOR . $hash)
			: $hash;
	}
}
