<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Public\Message\BlocksBuilder\Field;

use Bitrix\Im\V2\Message\BlocksBuilder\Entity\Blocks\Field\Buttons\Type;

class Action extends AbstractField
{
	protected function __construct(
		readonly Type $type,
		readonly string $url,
	)
	{}

	public static function createLink(string $url): self
	{
		return new self(Type::LinkButton, $url);
	}

	public function jsonSerialize(): array
	{
		return [
			'type' => $this->type->value,
			'url' => $this->url,
		];
	}
}
