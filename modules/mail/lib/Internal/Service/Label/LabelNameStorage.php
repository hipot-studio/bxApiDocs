<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Label;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Text\Emoji;

final class LabelNameStorage
{
	public const MAX_LENGTH = 128;

	public static function requiresEncoding(?Connection $connection = null): bool
	{
		return ($connection ?? Application::getConnection())->getType() === 'mysql';
	}

	public static function encode(string $name, ?bool $required = null): string
	{
		return ($required ?? self::requiresEncoding()) ? (Emoji::encode($name) ?? $name) : $name;
	}

	public static function decode(string $name, ?bool $required = null): string
	{
		if (!($required ?? self::requiresEncoding()))
		{
			return $name;
		}

		// A malformed marker must leave its closing colon available to start the next marker.
		$pattern = '/:
			(
				(?: f0[9ab] | f[1-3][89ab] | f48 ) [0-9a-f]
				(?: [89ab][0-9a-f] ){2}
			)
		:/ix';

		return preg_replace_callback($pattern, static fn (array $marker): string => hex2bin($marker[1]), $name) ?? $name;
	}

	public static function fitsColumn(string $name, ?bool $required = null): bool
	{
		return mb_strlen(self::encode($name, $required)) <= self::MAX_LENGTH;
	}
}
