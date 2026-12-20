<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

abstract class Dto implements \JsonSerializable
{
	public function jsonSerialize(): array
	{
		return get_object_vars($this);
	}
}
