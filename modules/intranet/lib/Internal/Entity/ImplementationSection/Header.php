<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Entity\ImplementationSection;

class Header
{
	public function __construct(
		private ?SetupPath $setupPath,
		private ?int $chatId,
	)
	{
	}

	public function getSetupPath(): ?SetupPath
	{
		return $this->setupPath;
	}

	public function setSetupPath(SetupPath $setupPath): void
	{
		$this->setupPath = $setupPath;
	}

	public function getChatId(): ?int
	{
		return $this->chatId;
	}

	public function setChatId(?int $chatId): void
	{
		$this->chatId = $chatId;
	}
}
