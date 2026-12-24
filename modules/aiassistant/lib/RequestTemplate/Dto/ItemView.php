<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Dto;

use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;

/**
 * A record as the launch contract describes it: the shape every action answers with, and the only
 * place that knows the names of its fields.
 *
 * `id` is the key of the record, not the row id: the client sends it back in the launch triple.
 * `instruction` is carried by the full view alone - the catalog of a whole portal would otherwise
 * travel with every text in it.
 */
final class ItemView
{
	public function __construct(
		public readonly string $id,
		public readonly int $version,
		public readonly TemplateType $type,
		public readonly string $title,
		public readonly string $instructionPreview,
		public readonly bool $isNew,
		public readonly bool $isFavorite,
		public readonly ?string $instruction = null,
	)
	{
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		$view = [
			'id' => $this->id,
			'version' => $this->version,
			'type' => $this->type->value,
			'title' => $this->title,
			'instructionPreview' => $this->instructionPreview,
			'isNew' => $this->isNew,
			'isFavorite' => $this->isFavorite,
		];

		if ($this->instruction !== null)
		{
			$view['instruction'] = $this->instruction;
		}

		return $view;
	}
}
