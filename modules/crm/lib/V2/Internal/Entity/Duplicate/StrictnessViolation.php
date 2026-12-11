<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

/**
 * One rule condition whose field the type has, but whose requested {@see MatchStrictness} is not
 * among that field's own `allowedStrictness`
 * ({@see \Bitrix\Crm\V2\Internal\Service\Duplicate\FieldCatalog::getFields()}) — the shape
 * `DUPLICATE_SEARCH_STRICTNESS_NOT_ALLOWED` reports as its `customData`.
 */
final readonly class StrictnessViolation
{
	/** @param string[] $allowedStrictness */
	public function __construct(
		public string $fieldId,
		public array $allowedStrictness,
	)
	{
	}
}

