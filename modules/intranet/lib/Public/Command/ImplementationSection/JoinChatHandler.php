<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Command\ImplementationSection;

use Bitrix\Intranet\Internal\Integration\Im\Service\ImplementationSection\ResponsiblesChatService;
use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;
use Bitrix\Main\Result;
use Bitrix\Intranet\Internal\Exception\ImplementationSection\ChatNotFoundException;

class JoinChatHandler
{
	private readonly PortalStateRepository $storage;
	private readonly ResponsiblesChatService $chatService;

	public function __construct(?PortalStateRepository $storage = null, ?ResponsiblesChatService $chatService = null)
	{
		$this->storage = $storage ?? new PortalStateRepository();
		$this->chatService = $chatService ?? new ResponsiblesChatService();
	}

	public function __invoke(JoinChatCommand $command): Result
	{
		$chatId = $this->storage->load()->getHeader()->getChatId();

		if ($chatId === null)
		{
			throw new ChatNotFoundException();
		}

		$this->chatService->joinChat($chatId, $command->userId);

		return (new Result())->setData(['chatId' => $chatId]);
	}
}
