<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TestRun;

final class DecisionReason
{
	public const SKIP_DEFAULT = 'skip_default';
	public const AUTHOR_CHOICE = 'author_choice';
	public const INVALID_SETTINGS = 'invalid_settings';
	public const NO_DECLARATION = 'no_declaration';
	public const UNSUPPORTED_MODE = 'unsupported_mode';

	private const CODES_BY_REASON = [
		'external side effect' => self::SKIP_DEFAULT,
		'author skip' => self::AUTHOR_CHOICE,
		'pinned output' => self::AUTHOR_CHOICE,
		'safe test substitution' => self::AUTHOR_CHOICE,
		'invalid test settings' => self::INVALID_SETTINGS,
		'unsafe test settings' => self::INVALID_SETTINGS,
		'missing activity description' => self::NO_DECLARATION,
		'invalid side effect declaration' => self::NO_DECLARATION,
		'activity is absent from plan' => self::NO_DECLARATION,
		'unsupported test substitution' => self::UNSUPPORTED_MODE,
		'unsupported plan version' => self::UNSUPPORTED_MODE,
	];

	public static function codeOf(string $reason): ?string
	{
		return self::CODES_BY_REASON[$reason] ?? null;
	}

	public static function isKnown(mixed $code): bool
	{
		return in_array($code, self::CODES_BY_REASON, true);
	}
}
