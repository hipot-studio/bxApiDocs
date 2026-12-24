<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Adapter;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Security\Random;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Service\Integration\Component\OutgoingEventsRemover;
use Bitrix\Rest\Internal\Service\Integration\Component\OutgoingEventsSaver;
use Bitrix\Rest\Internal\Service\Integration\IntegrationTitleResolver;

final class OutgoingEventsAdapter implements ComponentAdapterInterface
{
	private const TOKEN_LENGTH = 32;

	public function __construct(
		private readonly string $handlerUrl = '',
		private readonly array $events = [],
	)
	{
	}

	public function prepare(): void
	{
	}

	public function save(Integration $integration): void
	{
		$integration->setOutgoingNeeded(true);
		$title = ServiceLocator::getInstance()
			->get(IntegrationTitleResolver::class)
			->resolve($integration)
		;
		$token = (string)$integration->getApplicationToken() ?: Random::getString(self::TOKEN_LENGTH);
		$this->getSaver()->save(
			(int)$integration->getId(),
			(int)$integration->getUserId(),
			$title,
			$token,
			$this->handlerUrl,
			$this->events,
		);

		$integration
			->setApplicationToken($token)
			->setOutgoingHandlerUrl(trim($this->handlerUrl))
			->setOutgoingEvents($this->events)
		;
	}

	public function remove(Integration $integration): void
	{
		$this->getRemover()->remove((int)$integration->getId());
		$integration
			->setOutgoingNeeded(false)
			->setOutgoingHandlerUrl(null)
			->setOutgoingEvents([])
		;
	}

	private function getSaver(): OutgoingEventsSaver
	{
		return ServiceLocator::getInstance()->get(OutgoingEventsSaver::class);
	}

	private function getRemover(): OutgoingEventsRemover
	{
		return ServiceLocator::getInstance()->get(OutgoingEventsRemover::class);
	}
}
