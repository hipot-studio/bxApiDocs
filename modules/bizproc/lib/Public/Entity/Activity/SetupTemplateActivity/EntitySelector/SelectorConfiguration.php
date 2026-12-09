<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Entity\Activity\SetupTemplateActivity\EntitySelector;

use Bitrix\Main\Type\Contract\Arrayable;
use JsonSerializable;

readonly class SelectorConfiguration implements Arrayable, JsonSerializable
{
	public function __construct(
		public string $id,
		public string $title,
		public array $dialogOptions,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'title' => $this->title,
			'dialogOptions' => $this->dialogOptions,
		];
	}

	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
