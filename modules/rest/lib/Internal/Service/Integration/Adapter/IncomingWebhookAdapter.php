<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Adapter;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\Analytic;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationCommandRefusedException;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Service\Integration\Component\IncomingWebhookRemover;
use Bitrix\Rest\Internal\Service\Integration\Component\IncomingWebhookSaver;
use Bitrix\Rest\Internal\Service\Integration\IntegrationTitleResolver;

final class IncomingWebhookAdapter implements ComponentAdapterInterface
{
	public function __construct(
		private readonly bool $regenerate = false,
	)
	{
	}

	public function prepare(): void
	{
	}

	public function save(Integration $integration): void
	{
		$passwordId = (int)$integration->getPasswordId();
		if ($this->regenerate && $passwordId > 0)
		{
			Analytic::logToFile(
				'integrationRegen',
				'integration' . $integration->getId(),
				$integration->getElementCode(),
				'code',
			);

			try
			{
				$this->getRemover()->remove($passwordId);
			}
			catch (IntegrationComponentException $exception)
			{
				throw new IntegrationCommandRefusedException($exception->getErrors());
			}

			$integration->setPasswordId(null);
		}

		$title = ServiceLocator::getInstance()
			->get(IntegrationTitleResolver::class)
			->resolve($integration)
		;
		$integration->setPasswordId(
			$this->getSaver()->save(
				$integration->getPasswordId(),
				(int)$integration->getUserId(),
				$title,
				$integration->getScope(),
			),
		);
	}

	public function remove(Integration $integration): void
	{
		$passwordId = (int)$integration->getPasswordId();
		if ($passwordId > 0)
		{
			$this->getRemover()->remove($passwordId);
		}

		$integration->setPasswordId(null);
	}

	private function getSaver(): IncomingWebhookSaver
	{
		return ServiceLocator::getInstance()->get(IncomingWebhookSaver::class);
	}

	private function getRemover(): IncomingWebhookRemover
	{
		return ServiceLocator::getInstance()->get(IncomingWebhookRemover::class);
	}
}
