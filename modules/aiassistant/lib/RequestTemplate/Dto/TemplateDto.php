<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Dto;

use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;

/**
 * A catalog record with the one text the reader is going to see: the repository has already chosen
 * it by language, so nothing downstream has to know how many languages the record carries.
 *
 * `key` and not `id`: the launch contract knows a record by TEMPLATE_KEY, and the numeric id never
 * leaves the repository.
 */
final class TemplateDto
{
	public function __construct(
		public readonly string $key,
		public readonly TemplateType $type,
		public readonly int $version,
		public readonly string $title,
		public readonly string $instruction,
		public readonly ?string $clusterCode,
		public readonly int $sort,
		public readonly bool $isNew,
		public readonly bool $isRecommended,
	)
	{
	}
}
