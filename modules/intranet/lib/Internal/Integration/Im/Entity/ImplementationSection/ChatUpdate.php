<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Integration\Im\Entity\ImplementationSection;

final class ChatUpdate
{
	public function __construct(
		public readonly ?int $chatId,
		public readonly bool $responsibleAdded = false,
		public readonly bool $previousResponsibleRemoved = false,
	)
	{
	}
}
