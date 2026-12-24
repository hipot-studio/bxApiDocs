<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\SystemException;
use Bitrix\Rest\Analytic;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Internal\Access\Preset\IntegrationAccessGuard;
use Bitrix\Rest\Internal\Access\Preset\PresetAccessChecker;
use Bitrix\Rest\Internal\Access\User\Model\RestUserModel;
use Bitrix\Rest\Internal\Entity\Application\AppInstallCompletionMode;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Repository\IntegrationEventRepository;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;
use Bitrix\Rest\Internal\Service\OAuth\PortalRegistrationService;
use Bitrix\Rest\Internal\Service\PasswordPermission\PermissionListNormalizer;
use Bitrix\Rest\Preset\Data\Element;

final class ProviderBridge
{
	public function save(array $requestData, string $elementCode, int $id, int $userId): array
	{
		$id = (int)($requestData['ID'] ?? 0) > 0 ? (int)$requestData['ID'] : $id;
		$serviceLocator = ServiceLocator::getInstance();
		$stored = $id > 0 ? $serviceLocator->get(IntegrationRepository::class)->getById($id) : null;
		if ($id !== 0 && $stored === null)
		{
			return $this->createRefusalResponse(
				(new IntegrationError(IntegrationError::INTEGRATION_NOT_FOUND))->getMessage(),
			);
		}

		$preset = Element::get($elementCode);
		$preset['OPTIONS']['IS_APPLICATION_PERSONAL'] = $requestData['IS_APPLICATION_PERSONAL'] ?? 'N';

		try
		{
			$this->ensureCanSave($preset, $stored, $userId);
		}
		catch (SystemException $exception)
		{
			return $this->createRefusalResponse($exception->getMessage());
		}

		if ($this->hasInvalidCompletionMode($requestData))
		{
			return $this->createRefusalResponse(
				(new IntegrationError(IntegrationError::INVALID_INSTALL_COMPLETION_MODE))->getMessage(),
			);
		}

		try
		{
			$serviceLocator->get(PortalRegistrationService::class)->ensureRegistered();
		}
		catch (SystemException $exception)
		{
			return $this->createRefusalResponse($exception->getCode() . ': ' . $exception->getMessage());
		}

		$options = $preset['OPTIONS'];
		$isWebhookRegenerated = $stored !== null && $this->isWebhookRegenerated($requestData, $stored, $userId);
		if ($isWebhookRegenerated && !$this->removeRegeneratedWebhook($stored))
		{
			return ['status' => false];
		}

		$integration = $stored === null ? new Integration($userId, $elementCode, '') : clone $stored;
		$this->applyInputColumns($integration, $requestData, $options, $elementCode, $userId);
		if ($isWebhookRegenerated)
		{
			$integration->setPasswordId(0);
		}

		$result = $serviceLocator->get(IntegrationSaver::class)->save(
			$integration,
			$this->createSaveAdapters($requestData, $options, $stored !== null),
		);
		$integrationId = (int)($result->getData()['id'] ?? 0);
		$errors = $result->getErrorMessages();
		if ($stored !== null)
		{
			$errors = array_merge($errors, $this->removeNotPassedComponents($integration, $requestData, $options));
		}

		if ($integrationId > 0)
		{
			$errors = array_merge(
				$errors,
				$this->restoreInputColumns($integration, $requestData, $options, $elementCode, $userId),
			);
		}

		return $this->createSaveResponse($integrationId, $errors);
	}

	public function delete(int $id, ?int $userId): array
	{
		try
		{
			$serviceLocator = ServiceLocator::getInstance();
			$integration = $serviceLocator->get(IntegrationRepository::class)->getById($id);
			if ($integration === null)
			{
				return $this->createDeleteResponse([]);
			}

			try
			{
				$serviceLocator->get(IntegrationAccessGuard::class)->ensureCanDelete(
					$userId ?? 0,
					(int)$integration->getUserId(),
				);
			}
			catch (IntegrationRefusalException $exception)
			{
				return $this->createDeleteResponse([$exception->getError()->getMessage()]);
			}

			$result = $serviceLocator->get(IntegrationRemover::class)->removeIntegration(
				$integration,
				$this->createRemovalAdapters($integration),
			);

			return $this->createDeleteResponse($result->getErrorMessages());
		}
		finally
		{
			Access::getActiveEntity(true);
		}
	}

	private function ensureCanSave(array $preset, ?Integration $stored, int $userId): void
	{
		$accessChecker = new PresetAccessChecker(RestUserModel::createFromId($userId));
		if ($stored === null)
		{
			$accessChecker->ensureCanCreateOwn($preset);
		}
		elseif ((int)$stored->getUserId() === $userId)
		{
			$accessChecker->ensureCanEditOwn($preset);
		}
		else
		{
			$accessChecker->ensureCanEdit($preset);
		}
	}

	private function hasInvalidCompletionMode(array $requestData): bool
	{
		if (!array_key_exists('APPLICATION_INSTALL_COMPLETION_MODE', $requestData))
		{
			return false;
		}

		$mode = $requestData['APPLICATION_INSTALL_COMPLETION_MODE'];

		return !is_string($mode) || AppInstallCompletionMode::tryFrom($mode) === null;
	}

	private function isWebhookRegenerated(array $requestData, Integration $stored, int $userId): bool
	{
		return (int)$stored->getPasswordId() > 0
			&& (($requestData['MODE'] ?? null) === 'GEN_SAVE' || (int)$stored->getUserId() !== $userId)
		;
	}

	private function removeRegeneratedWebhook(Integration $stored): bool
	{
		Analytic::logToFile(
			'integrationRegen',
			'integration' . $stored->getId(),
			$stored->getElementCode(),
			'code',
		);

		try
		{
			ServiceLocator::getInstance()
				->get(Component\IncomingWebhookRemover::class)
				->remove((int)$stored->getPasswordId())
			;
		}
		catch (IntegrationComponentException)
		{
			return false;
		}

		return true;
	}

	private function applyInputColumns(
		Integration $integration,
		array $requestData,
		array $options,
		string $elementCode,
		int $userId,
	): void
	{
		$scope = $requestData['SCOPE'] ?? null;
		$query = $requestData['QUERY'] ?? null;

		$integration
			->setElementCode($elementCode)
			->setUserId($userId)
			->setTitle((string)($requestData['TITLE'] ?? ''))
			->setScope(
				is_array($scope)
					? ServiceLocator::getInstance()->get(PermissionListNormalizer::class)->normalize($scope)
					: []
			)
			->setQuery(is_array($query) && $query !== [] ? $query : null)
			->setApplicationOnlyApi(
				$this->shouldSaveApplication($requestData, $options)
					? AppInstallCompletionMode::isApiOnly($this->getList($requestData, 'APPLICATION_LANG_NAME'))
					: ($requestData['APPLICATION_ONLY_API'] ?? null) === 'Y'
			)
			->setOutgoingNeeded(($requestData['OUTGOING_NEEDED'] ?? null) === 'Y')
			->setWidgetNeeded(($requestData['WIDGET_NEEDED'] ?? null) === 'Y')
			->setApplicationNeeded(($requestData['APPLICATION_NEEDED'] ?? null) === 'Y')
			->setOutgoingHandlerUrl($this->getTrimmed($requestData, 'OUTGOING_HANDLER_URL'))
			->setOutgoingEvents($this->getList($requestData, 'OUTGOING_EVENTS'))
			->setWidgetHandlerUrl($this->getTrimmed($requestData, 'WIDGET_HANDLER_URL'))
			->setWidgetList($this->getList($requestData, 'WIDGET_LIST'))
			->setBotHandlerUrl($this->getTrimmed($requestData, 'BOT_HANDLER_URL'))
		;
	}

	private function getInputColumns(Integration $integration): array
	{
		return [
			$integration->getElementCode(),
			$integration->getUserId(),
			$integration->getTitle(),
			$integration->getScope(),
			$integration->getQuery(),
			$integration->isApplicationOnlyApi(),
			$integration->isOutgoingNeeded(),
			$integration->isWidgetNeeded(),
			$integration->isApplicationNeeded(),
			$integration->getOutgoingHandlerUrl(),
			$integration->getOutgoingEvents(),
			$integration->getWidgetHandlerUrl(),
			$integration->getWidgetList(),
			$integration->getBotHandlerUrl(),
		];
	}

	private function createSaveAdapters(array $requestData, array $options, bool $isUpdate): array
	{
		$adapters = [];
		if ($isUpdate && $this->isAllowedByPreset($options, 'BOT_NEEDED'))
		{
			$adapters[] = new Adapter\ChatBotAdapter(
				$this->getString($requestData, 'BOT_NAME'),
				$this->getString($requestData, 'BOT_TYPE'),
				$this->getString($requestData, 'BOT_HANDLER_URL'),
			);
		}

		if ($this->isAllowedByPreset($options, 'QUERY_NEEDED'))
		{
			$adapters[] = new Adapter\IncomingWebhookAdapter();
		}

		if ($this->shouldSaveOutgoingEvents($requestData, $options))
		{
			$adapters[] = new Adapter\OutgoingEventsAdapter(
				$this->getTrimmed($requestData, 'OUTGOING_HANDLER_URL'),
				$this->getList($requestData, 'OUTGOING_EVENTS'),
			);
		}

		if ($this->shouldSaveWidget($requestData, $options))
		{
			$widgetUrl = $this->getTrimmed($requestData, 'WIDGET_HANDLER_URL');
			$adapters[] = new Adapter\ApplicationAdapter(
				url: $widgetUrl,
				installUrl: $widgetUrl,
				completionMode: AppInstallCompletionMode::Immediate,
				menuNames: $this->getWidgetNames($requestData),
				placements: $this->getList($requestData, 'WIDGET_LIST'),
				isWidget: true,
				isPersonal: false,
			);
		}
		elseif ($this->shouldSaveApplication($requestData, $options))
		{
			$menuNames = $this->getList($requestData, 'APPLICATION_LANG_NAME');
			$completionMode = $requestData['APPLICATION_INSTALL_COMPLETION_MODE'] ?? '';
			$adapters[] = new Adapter\ApplicationAdapter(
				url: $this->getTrimmed($requestData, 'APPLICATION_URL_HANDLER'),
				installUrl: $this->getTrimmed($requestData, 'APPLICATION_URL_INSTALL'),
				completionMode: AppInstallCompletionMode::tryFrom($completionMode),
				isMobile: !AppInstallCompletionMode::isApiOnly($menuNames)
					&& ($requestData['APPLICATION_MOBILE'] ?? 'N') === 'Y',
				menuNames: $menuNames,
				skipInstallEvent: !empty($requestData['APPLICATION_SKIP_INSTALL_EVENT']),
				isPersonal: false,
			);
		}

		return $adapters;
	}

	private function removeNotPassedComponents(Integration $integration, array $requestData, array $options): array
	{
		$adapters = [];
		if (
			!$this->shouldSaveOutgoingEvents($requestData, $options)
			&& ServiceLocator::getInstance()
				->get(IntegrationEventRepository::class)
				->getOutgoingEvents((int)$integration->getId()) !== []
		)
		{
			$adapters[] = new Adapter\OutgoingEventsAdapter();
		}

		if (
			!$this->shouldSaveWidget($requestData, $options)
			&& !$this->shouldSaveApplication($requestData, $options)
			&& (int)$integration->getAppId() > 0
		)
		{
			$adapters[] = new Adapter\ApplicationAdapter();
		}

		if ($adapters === [])
		{
			return [];
		}

		return ServiceLocator::getInstance()
			->get(IntegrationRemover::class)
			->removeComponents($integration, $adapters)
			->getErrorMessages()
		;
	}

	private function restoreInputColumns(
		Integration $integration,
		array $requestData,
		array $options,
		string $elementCode,
		int $userId,
	): array
	{
		$columns = $this->getInputColumns($integration);
		$this->applyInputColumns($integration, $requestData, $options, $elementCode, $userId);
		if ($this->getInputColumns($integration) === $columns)
		{
			return [];
		}

		return $this->saveRow($integration);
	}

	private function saveRow(Integration $integration): array
	{
		try
		{
			ServiceLocator::getInstance()->get(IntegrationRepository::class)->save($integration);
		}
		catch (PersistenceException $exception)
		{
			if ($exception->getPrevious() !== null)
			{
				throw $exception;
			}

			$errors = $exception->getErrors() ?: [new Error($exception->getMessage())];

			return array_map(static fn(Error $error): string => $error->getMessage(), $errors);
		}

		return [];
	}

	private function shouldSaveOutgoingEvents(array $requestData, array $options): bool
	{
		return $this->isRequested($requestData, $options, 'OUTGOING_NEEDED')
			&& $this->getTrimmed($requestData, 'OUTGOING_HANDLER_URL') !== ''
			&& $this->getList($requestData, 'OUTGOING_EVENTS') !== []
		;
	}

	private function shouldSaveWidget(array $requestData, array $options): bool
	{
		return $this->isRequested($requestData, $options, 'WIDGET_NEEDED')
			&& $this->getTrimmed($requestData, 'WIDGET_HANDLER_URL') !== ''
			&& is_array($requestData['WIDGET_LIST'] ?? null)
		;
	}

	private function shouldSaveApplication(array $requestData, array $options): bool
	{
		return !$this->shouldSaveWidget($requestData, $options)
			&& $this->isRequested($requestData, $options, 'APPLICATION_NEEDED')
		;
	}

	private function isRequested(array $requestData, array $options, string $flag): bool
	{
		return $this->isAllowedByPreset($options, $flag) && ($requestData[$flag] ?? null) === 'Y';
	}

	private function isAllowedByPreset(array $options, string $flag): bool
	{
		return ($options[$flag] ?? null) !== 'D';
	}

	private function getWidgetNames(array $requestData): array
	{
		$names = [];
		foreach ($this->getList($requestData, 'WIDGET_LANG_LIST') as $languageId => $fields)
		{
			if (is_array($fields) && is_scalar($fields['TITLE'] ?? null))
			{
				$names[$languageId] = (string)$fields['TITLE'];
			}
		}

		return $names;
	}

	private function getString(array $requestData, string $key): string
	{
		$value = $requestData[$key] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}

	private function getTrimmed(array $requestData, string $key): string
	{
		return trim($this->getString($requestData, $key));
	}

	private function getList(array $requestData, string $key): array
	{
		$value = $requestData[$key] ?? null;

		return is_array($value) ? $value : [];
	}

	private function createRefusalResponse(string $message): array
	{
		return [
			'status' => false,
			'errors' => [$message],
		];
	}

	private function createSaveResponse(int $id, array $errors): array
	{
		$response = [
			'status' => empty($errors),
			'ID' => $id > 0 ? $id : null,
		];
		if (!empty($errors))
		{
			$response['errors'] = $errors;
		}

		return $response;
	}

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

	private function createDeleteResponse(array $errors): array
	{
		if (empty($errors))
		{
			return ['result' => 'success'];
		}

		return [
			'result' => 'error',
			'errors' => $errors,
		];
	}
}
