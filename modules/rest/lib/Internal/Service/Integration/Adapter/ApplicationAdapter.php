<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Adapter;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Rest\Analytic;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Service\Integration\Component;
use Bitrix\Rest\Internal\Service\Integration\IntegrationTitleResolver;
use Bitrix\Rest\Internal\Service\OAuth\PortalRegistrationService;
use Bitrix\Rest\Internal\Service\PasswordPermission\PermissionListNormalizer;

final class ApplicationAdapter implements ComponentAdapterInterface
{
	public function __construct(
		private readonly string $url = '',
		private readonly ?string $installUrl = null,
		private readonly ?AppInstallCompletionMode $completionMode = null,
		private readonly bool $isMobile = false,
		private readonly array $menuNames = [],
		private readonly bool $skipInstallEvent = false,
		private readonly array $placements = [],
		private readonly bool $isWidget = false,
		private readonly bool $isPersonal = false,
	)
	{
	}

	public function prepare(): void
	{
		try
		{
			ServiceLocator::getInstance()
				->get(PortalRegistrationService::class)
				->ensureRegistered()
			;
		}
		catch (SystemException $exception)
		{
			throw IntegrationComponentException::fromSystemException($exception);
		}
	}

	public function save(Integration $integration): void
	{
		$title = ServiceLocator::getInstance()
			->get(IntegrationTitleResolver::class)
			->resolve($integration)
		;
		$scope = ServiceLocator::getInstance()
			->get(PermissionListNormalizer::class)
			->normalize($integration->getScope())
		;
		$saver = $this->getSaver();
		$storedAppId = (int)$integration->getAppId();
		$tag = 'integration' . (int)$integration->getId();

		$integration
			->setWidgetNeeded($this->isWidget)
			->setApplicationNeeded(!$this->isWidget)
		;

		$appId = 0;
		try
		{
			$app = $saver->save(
				$storedAppId > 0 ? $storedAppId : null,
				$title,
				$scope,
				$this->url,
				$this->installUrl,
				$this->completionMode,
				$this->isMobile,
				$this->isWidget ? [] : $this->menuNames,
				$this->placements,
				$this->isPersonal ? (int)$integration->getUserId() : null,
				$this->skipInstallEvent,
			);
			$appId = (int)$app->getId();
		}
		catch (IntegrationComponentException $exception)
		{
			$appId = (int)$exception->getEntityId();

			throw $exception;
		}
		finally
		{
			if ($appId > 0)
			{
				if ($appId !== $storedAppId)
				{
					Analytic::logToFile('integrationAppCreated', $tag, $integration->getElementCode(), 'code');
				}

				$integration->setAppId($appId);
			}
		}

		$createdEmbeddings = ServiceLocator::getInstance()
			->get(Component\ApplicationEmbeddingSaver::class)
			->save(
				$app,
				$this->placements,
				$this->isWidget ? $this->menuNames : [],
			)
		;
		$this->logCreatedEmbeddings($tag, $integration->getElementCode(), $createdEmbeddings);

		if ($this->placements !== [])
		{
			$integration
				->setWidgetHandlerUrl(trim($this->url))
				->setWidgetList($this->placements)
			;
		}
	}

	public function remove(Integration $integration): void
	{
		$appId = (int)$integration->getAppId();
		if ($appId > 0)
		{
			ServiceLocator::getInstance()
				->get(Component\ApplicationRemover::class)
				->remove($appId)
			;
			$integration->setAppId(null);
		}

		$integration
			->setWidgetNeeded(false)
			->setApplicationNeeded(false)
			->setWidgetHandlerUrl(null)
			->setWidgetList([])
		;
	}

	private function logCreatedEmbeddings(string $tag, string $elementCode, array $createdEmbeddings): void
	{
		if ($createdEmbeddings === [])
		{
			return;
		}

		Analytic::logToFile('integrationPlacementCreated', $tag, $elementCode, 'integrationCode');
		foreach ($createdEmbeddings as $placement)
		{
			Analytic::logToFile('integrationPlacementCreated', $tag, $placement, 'placementCode');
		}
	}

	private function getSaver(): Component\ApplicationSaver
	{
		return ServiceLocator::getInstance()->get(Component\ApplicationSaver::class);
	}
}
