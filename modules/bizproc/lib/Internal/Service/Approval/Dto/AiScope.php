<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * How much of the document an AI condition sends to the model: the whole request the performer already
 * sees in the task, or only the fields the author of the rule listed.
 *
 * The author of the rule picks the scope and sees the pick in the editor, because the wide one sends
 * more than the rule itself shows (ADR, "ИИ-условие"). An unknown scope is not guessed at the far end:
 * it is refused where the request arrives, and a stored one that cannot be read means the default.
 */
enum AiScope: string
{
	case WHOLE = 'WHOLE';
	case FIELDS = 'FIELDS';

	/** the scope of a condition stored without a readable one (ADR Q1) */
	public const DEFAULT = self::WHOLE;

	public static function fromString(mixed $scope): self
	{
		return (is_string($scope) ? self::tryFrom(mb_strtoupper(trim($scope))) : null) ?? self::DEFAULT;
	}
}
