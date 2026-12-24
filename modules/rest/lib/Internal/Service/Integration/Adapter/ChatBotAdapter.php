<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Adapter;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Service\Integration\Component\ChatBotRemover;
use Bitrix\Rest\Internal\Service\Integration\Component\ChatBotSaver;

final class ChatBotAdapter implements ComponentAdapterInterface
{
	public function __construct(
		private readonly string $name = '',
		private readonly string $type = '',
		private readonly string $handlerUrl = '',
	)
	{
	}

	public function prepare(): void
	{
	}

	public function save(Integration $integration): void
	{
		$botId = null;
		try
		{
			$botId = $this->getSaver()->save(
				(int)$integration->getId(),
				$integration->getBotId(),
				$this->name,
				$this->type,
				$this->handlerUrl,
			);
		}
		catch (IntegrationComponentException $exception)
		{
			$botId = $exception->getEntityId();

			throw $exception;
		}
		finally
		{
			if ($botId !== null)
			{
				$integration
					->setBotId($botId)
					->setBotHandlerUrl(trim($this->handlerUrl))
				;
			}
		}
	}

	public function remove(Integration $integration): void
	{
		$this->getRemover()->remove((int)$integration->getId(), $integration->getBotId());
		$integration->setBotId(null);
	}

	private function getSaver(): ChatBotSaver
	{
		return ServiceLocator::getInstance()->get(ChatBotSaver::class);
	}

	private function getRemover(): ChatBotRemover
	{
		return ServiceLocator::getInstance()->get(ChatBotRemover::class);
	}
}
