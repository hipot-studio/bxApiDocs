<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Result;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationCommandRefusedException;
use Bitrix\Rest\Internal\Service\Integration\Adapter;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Internal\Service\Integration\IntegrationSaver;
use Bitrix\Rest\Internal\Service\PasswordPermission\PermissionListNormalizer;

trait ComponentAdapterTrait
{
	/**
	 * @param Component\IntegrationComponent[] $components
	 * @return Adapter\ComponentAdapterInterface[]
	 */
	private function createAdapters(array $components, bool $regenerateWebhook = false): array
	{
		$adapters = [];
		$regeneratingAdapter = null;
		foreach ($components as $component)
		{
			$adapter = $this->createAdapter($component, $regenerateWebhook);
			if (
				$regeneratingAdapter === null
				&& $component instanceof Component\IncomingWebhookComponent
				&& ($component->regenerate || $regenerateWebhook)
			)
			{
				$regeneratingAdapter = $adapter;

				continue;
			}

			$adapters[] = $adapter;
		}

		if ($regenerateWebhook && $regeneratingAdapter === null)
		{
			$regeneratingAdapter = new Adapter\IncomingWebhookAdapter(true);
		}

		if ($regeneratingAdapter !== null)
		{
			array_unshift($adapters, $regeneratingAdapter);
		}

		return $adapters;
	}

	/**
	 * @param Component\IntegrationComponent[] $components
	 */
	private function saveIntegration(
		Integration $integration,
		array $components,
		bool $regenerateWebhook = false,
	): IntegrationResult
	{
		try
		{
			$adapters = $this->createAdapters($components, $regenerateWebhook);
			$result = ServiceLocator::getInstance()
				->get(IntegrationSaver::class)
				->save($integration, $adapters)
			;
		}
		catch (IntegrationCommandRefusedException $exception)
		{
			return (new IntegrationResult())->addErrors($exception->getErrors());
		}

		return $this->createIntegrationResult($result);
	}

	private function createAdapter(
		Component\IntegrationComponent $component,
		bool $regenerateWebhook,
	): Adapter\ComponentAdapterInterface
	{
		return match (true)
		{
			$component instanceof Component\IncomingWebhookComponent => new Adapter\IncomingWebhookAdapter(
				$component->regenerate || $regenerateWebhook,
			),
			$component instanceof Component\ChatBotComponent => new Adapter\ChatBotAdapter(
				$component->name,
				$component->type,
				$component->handlerUrl,
			),
			$component instanceof Component\OutgoingEventsComponent => new Adapter\OutgoingEventsAdapter(
				$component->handlerUrl,
				$component->events,
			),
			$component instanceof Component\ApplicationComponent => new Adapter\ApplicationAdapter(
				$component->url,
				$component->installUrl,
				$component->completionMode === null
					? null
					: AppInstallCompletionMode::tryFrom($component->completionMode)
						?? throw $this->createInvalidCompletionModeException(),
				$component->mobile,
				$component->menuNames,
				$component->skipInstallEvent,
				$component->placements,
				$component->isWidget,
				$component->isPersonal,
			),
			default => throw $this->createUnknownComponentException($component),
		};
	}

	/**
	 * @return Adapter\ComponentAdapterInterface[]
	 */
	private function createRemovalAdapters(Integration $integration): array
	{
		$adapters = [new Adapter\ChatBotAdapter()];
		if ((int)$integration->getPasswordId() > 0)
		{
			$adapters[] = new Adapter\IncomingWebhookAdapter();
		}

		$adapters[] = new Adapter\OutgoingEventsAdapter();
		if ((int)$integration->getAppId() > 0)
		{
			$adapters[] = new Adapter\ApplicationAdapter();
		}

		return $adapters;
	}

	/**
	 * @param Component\IntegrationComponent[] $components
	 * @return Adapter\ComponentAdapterInterface[]
	 */
	private function createComponentRemovalAdapters(array $components): array
	{
		return array_map(
			fn(Component\IntegrationComponent $component): Adapter\ComponentAdapterInterface => match (true)
			{
				$component instanceof Component\IncomingWebhookComponent => new Adapter\IncomingWebhookAdapter(),
				$component instanceof Component\ChatBotComponent => new Adapter\ChatBotAdapter(),
				$component instanceof Component\OutgoingEventsComponent => new Adapter\OutgoingEventsAdapter(),
				$component instanceof Component\ApplicationComponent => new Adapter\ApplicationAdapter(),
				default => throw $this->createUnknownComponentException($component),
			},
			array_values($components),
		);
	}

	/**
	 * @param Component\IntegrationComponent[] $components
	 */
	private function getPresetFlags(array $components): array
	{
		return array_map(
			fn(Component\IntegrationComponent $component): array => match (true)
			{
				$component instanceof Component\IncomingWebhookComponent => ['QUERY_NEEDED'],
				$component instanceof Component\ChatBotComponent => ['BOT_NEEDED'],
				$component instanceof Component\OutgoingEventsComponent => ['OUTGOING_NEEDED'],
				$component instanceof Component\ApplicationComponent => ['APPLICATION_NEEDED', 'WIDGET_NEEDED'],
				default => throw $this->createUnknownComponentException($component),
			},
			array_values($components),
		);
	}

	/**
	 * @param Component\IntegrationComponent[] $components
	 */
	private function isApplicationPersonal(array $components): bool
	{
		$isPersonal = false;
		foreach ($components as $component)
		{
			if ($component instanceof Component\ApplicationComponent)
			{
				if (!$component->isPersonal)
				{
					return false;
				}

				$isPersonal = true;
			}
		}

		return $isPersonal;
	}

	private function applyIntegrationData(Integration $integration, ?string $title, ?array $scope, ?array $query): void
	{
		if ($title !== null)
		{
			$integration->setTitle($title);
		}

		if ($scope !== null)
		{
			$integration->setScope(
				ServiceLocator::getInstance()
					->get(PermissionListNormalizer::class)
					->normalize($scope),
			);
		}

		if ($query !== null)
		{
			$integration->setQuery($query === [] ? null : $query);
		}
	}

	private function createIntegrationResult(Result $result): IntegrationResult
	{
		$integrationResult = new IntegrationResult();
		$integrationResult->addErrors($result->getErrors());
		$integrationId = $result->getData()['id'] ?? null;
		if ($integrationId !== null)
		{
			$integrationResult->setIntegrationId((int)$integrationId);
		}

		return $integrationResult;
	}

	private function createInvalidCompletionModeException(): IntegrationCommandRefusedException
	{
		return new IntegrationCommandRefusedException([
			new IntegrationError(IntegrationError::INVALID_INSTALL_COMPLETION_MODE),
		]);
	}

	private function createUnknownComponentException(Component\IntegrationComponent $component): ArgumentException
	{
		return new ArgumentException(
			'Integration component ' . $component::class . ' is not supported',
			'components',
		);
	}
}
