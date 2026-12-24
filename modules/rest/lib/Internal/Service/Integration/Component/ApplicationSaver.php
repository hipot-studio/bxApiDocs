<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\SystemException;
use Bitrix\Rest;
use Bitrix\Rest\Internal\Entity\Application;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\Application\AppRepository;
use Bitrix\Rest\Internal\Repository\Mapper\AppMapper;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Internal\Service\OAuth\PortalRegistrationService;

class ApplicationSaver
{
	private const APP_VERSION = '1';

	public function __construct(
		private readonly AppRepository $appRepository = new AppRepository(),
		private readonly AppMapper $appMapper = new AppMapper(),
		private readonly PortalRegistrationService $portalRegistrationService = new PortalRegistrationService(),
	)
	{
	}

	public function save(
		?int $appId,
		string $title,
		array $scope,
		string $url,
		?string $installUrl,
		?Application\AppInstallCompletionMode $completionMode,
		bool $mobile,
		array $menuNames,
		array $placements,
		?int $personalOwnerId,
		bool $skipInstallEvent,
	): Application\App
	{
		$this->ensurePortalRegistered();

		$isApiOnly = Application\AppInstallCompletionMode::isApiOnly($menuNames);
		$storedApp = $appId > 0 ? $this->appRepository->getById($appId) : null;
		$storedRow = $storedApp === null ? [] : $this->appMapper->convertToRow($storedApp);
		$fields = array_merge($storedRow, [
			'URL' => trim($url),
			'URL_INSTALL' => trim((string)$installUrl),
			'SCOPE' => $scope,
			'ONLY_API' => $isApiOnly ? 'Y' : 'N',
			'INSTALL_COMPLETION_MODE' => $completionMode?->value,
			'MOBILE' => $mobile && !$isApiOnly ? 'Y' : 'N',
			'APP_NAME' => $title,
		]);

		if (empty($fields['SCOPE']))
		{
			throw new IntegrationComponentException([new IntegrationError(IntegrationError::EMPTY_SCOPE)]);
		}

		$eventErrors = $this->runLocalAppSaveEvent($storedRow, $fields);
		if ($eventErrors !== [])
		{
			throw new IntegrationComponentException($eventErrors);
		}

		if (empty($fields['URL']))
		{
			throw new IntegrationComponentException([new IntegrationError(IntegrationError::INCORRECT_URL)]);
		}

		if (!$this->isPlacementListValid($placements))
		{
			throw new IntegrationComponentException([new IntegrationError(IntegrationError::INVALID_PLACEMENT)]);
		}

		if ($placements !== [])
		{
			$accessPlacements = Rest\Preset\Data\Rest::getAccessPlacement((array)$fields['SCOPE']);
			$placementErrors = [];
			foreach ($placements as $placement)
			{
				if (!in_array($placement, $accessPlacements, true))
				{
					$placementErrors[] = new IntegrationError(
						IntegrationError::ACCESS_PLACEMENT,
						['#PLACEMENT_CODE#' => $placement],
					);
				}
			}
			if ($placementErrors !== [])
			{
				throw new IntegrationComponentException($placementErrors);
			}
		}

		$modeValue = is_string($fields['INSTALL_COMPLETION_MODE'] ?? null) ? $fields['INSTALL_COMPLETION_MODE'] : '';
		$mode = Application\AppInstallCompletionMode::tryFrom($modeValue)
			?? $completionMode
			?? Application\AppInstallCompletionMode::resolve(
				trim((string)($fields['URL_INSTALL'] ?? '')),
				$isApiOnly,
				null,
			)
		;
		$app = $this->fillApp($storedApp, $fields, $mode);
		$langs = [];
		foreach ($menuNames as $languageId => $menuName)
		{
			$langs[] = new Application\AppLang(
				appId: $app->getId() ?? 0,
				languageId: (string)$languageId,
				menuName: (string)$menuName,
			);
		}
		$app->setLangs($langs);

		if ($personalOwnerId !== null)
		{
			$app->setAccess('U' . $personalOwnerId);
			$app->setAttribute(Application\AppAttributeCode::OwnerUserId->value, (string)$personalOwnerId);
		}

		try
		{
			$this->appRepository->save($app);
		}
		catch (PersistenceException $exception)
		{
			$previous = $exception->getPrevious();
			if ($previous !== null && !$previous instanceof Rest\OAuthException)
			{
				throw $previous;
			}

			throw new IntegrationComponentException(
				[new Error(($previous ?? $exception)->getMessage())],
				$app->getId(),
			);
		}
		catch (Rest\OAuthException $exception)
		{
			throw new IntegrationComponentException([new Error($exception->getMessage())], $app->getId());
		}

		$this->completeWrite($app, $storedApp === null, $skipInstallEvent);

		return $app;
	}

	private function ensurePortalRegistered(): void
	{
		try
		{
			$this->portalRegistrationService->ensureRegistered();
		}
		catch (SystemException $exception)
		{
			throw IntegrationComponentException::fromSystemException($exception);
		}
	}

	private function completeWrite(Application\App $app, bool $isNew, bool $skipInstallEvent): void
	{
		$appId = (int)$app->getId();
		$mode = $app->getInstallCompletionMode();

		try
		{
			$syncResult = Rest\EventTable::syncInstallEventHandlers($appId, $mode, (string)$app->getUrlInstall());

			if ($mode === Application\AppInstallCompletionMode::Immediate && $isNew && !$skipInstallEvent)
			{
				Rest\AppTable::install($appId);
			}
		}
		catch (Rest\OAuthException $exception)
		{
			throw new IntegrationComponentException([new Error($exception->getMessage())], $appId);
		}

		$this->clearSonetGroupCache();

		if (!$syncResult->isSuccess())
		{
			throw new IntegrationComponentException($syncResult->getErrors(), $appId);
		}
	}

	/**
	 * @return Error[]
	 */
	private function runLocalAppSaveEvent(array $storedRow, array &$fields): array
	{
		$errors = [];
		foreach (GetModuleEvents('rest', 'OnRestLocalAppSave', true) as $eventHandler)
		{
			$eventResult = ExecuteModuleEventEx($eventHandler, [$storedRow, &$fields]);
			if ($eventResult !== null)
			{
				$errors[] = new Error(strip_tags((string)$eventResult));
			}
		}

		return $errors;
	}

	private function isPlacementListValid(array $placements): bool
	{
		foreach ($placements as $placement)
		{
			if (!is_string($placement) || $placement === '')
			{
				return false;
			}
		}

		return true;
	}

	private function fillApp(
		?Application\App $storedApp,
		array $fields,
		Application\AppInstallCompletionMode $mode,
	): Application\App
	{
		$clientId = (string)($fields['CLIENT_ID'] ?? '');
		$url = (string)$fields['URL'];
		$installUrl = (string)($fields['URL_INSTALL'] ?? '');
		$scope = (array)$fields['SCOPE'];
		$appName = (string)($fields['APP_NAME'] ?? '');
		$mobile = ($fields['MOBILE'] ?? 'N') === 'Y';

		if ($storedApp === null)
		{
			return new Application\App(
				clientId: $clientId === '' ? null : $clientId,
				code: $clientId === '' ? null : $clientId,
				url: $url,
				scope: $scope,
				origin: Application\AppOrigin::Local,
				installed: $mode === Application\AppInstallCompletionMode::Immediate,
				installCompletionMode: $mode,
				urlInstall: $installUrl,
				version: self::APP_VERSION,
				appName: $appName,
				mobile: $mobile,
			);
		}

		return $storedApp
			->setClientId($clientId)
			->setCode($clientId)
			->setUrl($url)
			->setUrlInstall($installUrl)
			->setScope($scope)
			->setOrigin(Application\AppOrigin::Local)
			->setAppName($appName)
			->setInstallCompletionMode($mode)
			->setMobile($mobile)
		;
	}

	private function clearSonetGroupCache(): void
	{
		if (defined('BX_COMP_MANAGED_CACHE'))
		{
			Main\Application::getInstance()
				->getTaggedCache()
				->clearByTag('sonet_group')
			;
		}
	}
}
