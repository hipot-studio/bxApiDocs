<?php

namespace Bitrix\Location\Routing;

final class OptimizeOptions
{
	public function __construct(private readonly int $deadlineSeconds)
	{
	}

	public function getDeadlineSeconds(): int
	{
		return $this->deadlineSeconds;
	}
}
