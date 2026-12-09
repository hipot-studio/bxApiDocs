<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Infrastructure\Controller\Integration\AiAgent\Request;

use Bitrix\Main\Validation\Rule\PositiveNumber;

/**
 * The one parameter the access actions of a row of the list take: the launched copy they are about.
 *
 * The rule lives on the property and is checked by the validation service, not by an `if` inside the action:
 * a non-positive id is refused before any service of the feature is asked anything.
 */
class AgentTemplateRequest
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $templateId,
	)
	{
	}

	public static function fromRequest(mixed $templateId): self
	{
		if (is_bool($templateId) || !is_scalar($templateId))
		{
			return new self(0);
		}

		$value = filter_var($templateId, FILTER_VALIDATE_INT);

		return new self($value === false ? 0 : (int)$value);
	}
}
