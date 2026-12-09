<?php

namespace Bitrix\Disk\Controller\Integration;

use Bitrix\Disk;
use Bitrix\Disk\Config\Feature\VibeofficeAdministrationFlag;
use Bitrix\Disk\Document;
use Bitrix\Disk\Internals\Engine;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;
use Bitrix\Main\Security\Cipher;
use Bitrix\Main\Security\SecurityException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Main\Web\Json;
use Throwable;

final class B24Documents extends Engine\Controller
{
	public function configureActions()
	{
		return [
			'verifyDomain' => [
				'prefilters' => [],
			],
			'baasServiceStatus' => [
				'prefilters' => [],
			],
		];
	}

	public function unregisterCloudClientAction(string $languageId): void
	{
		if (!$this->getCurrentUser()->isAdmin())
		{
			$this->addError(new Error('Only administrator can unregister portal.'));

			return;
		}

		$unregisterCloudClientResult = (new Disk\Public\Command\UnregisterCloudClientCommand())->run();

		if ($unregisterCloudClientResult->isSuccess())
		{
			if (!Document\Vibeoffice\Feature::servesPortalEditing())
			{
				Disk\Configuration::setDefaultViewerService(Document\BitrixHandler::getCode());
			}
		}
		else
		{
			$this->addErrors($unregisterCloudClientResult->getErrors());
		}
	}

	public function registerCloudClientAction(string $serviceUrl, string $languageId): void
	{
		if (!$this->getCurrentUser()->isAdmin())
		{
			$this->addError(new Error('Only administrator can register portal and connect cloud server.'));

			return;
		}

		$configuration = new Document\OnlyOffice\Configuration();
		if ($configuration->getStoredCloudRegistrationData())
		{
			$this->wakeBoxAgent();

			return;
		}

		$cloudRegistration = (new Document\OnlyOffice\Cloud\Registration($serviceUrl))
			->setLanguageId($languageId)
		;

		$result = $cloudRegistration->registerPortal();
		if ($result->isSuccess() && isset($result->getData()['client']))
		{
			$selection = (new Document\Vibeoffice\Box\CloudDocumentsChoice())->select();

			// The box agent compares and publishes a recovered registration under the same lock, so it can never
			// overwrite the server an administrator registers while it is recovering.
			try
			{
				Document\Vibeoffice\Box\CloudDocumentsSelection::withLock(static function () use ($configuration, $result): void {
					$configuration->storeCloudRegistration($result->getData()['client']);
					Option::set('disk', 'documents_enabled', 'Y');
					Option::set('disk', 'disk_onlyoffice_server', $result->getData()['documentServer']['host']);
				}, 10);
			}
			catch (\Bitrix\Main\SystemException)
			{
				$this->addError(new Error('The document editor selection is being changed. Try again.'));

				return;
			}
			$this->wakeBoxAgent();

			if (!$selection->isSuccess())
			{
				$this->addErrors($selection->getErrors());
			}
		}
		else
		{
			$this->addErrors($result->getErrors());
		}
	}

	private function wakeBoxAgent(): void
	{
		try
		{
			if (ModuleManager::isModuleInstalled('bitrix24'))
			{
				return;
			}

			$result = Document\Vibeoffice\Box\AutoConnectJournal::enable();
			if (!$result->isSuccess())
			{
				$this->addErrors($result->getErrors());

				return;
			}
			if ($result->getData()['wake'])
			{
				Document\Vibeoffice\Cloud\AutoConnectSchedule::runSoon(time());
			}
		}
		catch (Throwable)
		{
			// The hourly agent can pick up the saved registration.
		}
	}

	public function getVibeofficeStateAction(Document\Vibeoffice\Box\ConnectionService $service): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}

		return $service->getState();
	}

	#[ActionFilter\Attribute\Rule\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function connectVibeofficeAction(
		Document\Vibeoffice\Box\ConnectionService $service,
		string $serviceUrl,
		string $languageId,
	): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}

		return $this->vibeofficeResult($service->connect($serviceUrl, $languageId));
	}

	#[ActionFilter\Attribute\Rule\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function restoreVibeofficeAction(
		Document\Vibeoffice\Box\ConnectionService $service,
		string $serviceUrl,
		string $languageId,
		string $compromised = 'N',
		string $confirmedDomain = '',
	): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}

		return $this->vibeofficeResult($service->restore(
			$serviceUrl, $languageId, $compromised === 'Y', $confirmedDomain,
		));
	}

	#[ActionFilter\Attribute\Rule\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function checkVibeofficeAction(
		Document\Vibeoffice\Box\ConfirmationService $confirmation,
		Document\Vibeoffice\Box\ConnectionService $connection,
	): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}
		$data = $this->vibeofficeResult($confirmation->check());
		if ($data === null)
		{
			return null;
		}

		return ['state' => $connection->getState(), 'probe' => $data['probe']];
	}

	#[ActionFilter\Attribute\Rule\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function rotateVibeofficeKeyAction(Document\Vibeoffice\Box\ConnectionService $service): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}

		return $this->vibeofficeResult($service->rotate());
	}

	#[ActionFilter\Attribute\Rule\HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function setVibeofficeEnabledAction(
		Document\Vibeoffice\Configuration $configuration,
		Document\Vibeoffice\Box\ConnectionService $service,
		Document\Vibeoffice\Box\ConnectionGuard $guard,
		string $enabled,
	): ?array
	{
		if (!$this->checkVibeofficeAdmin())
		{
			return null;
		}
		if (!in_array($enabled, ['Y', 'N'], true))
		{
			$this->addError(new Error('', 'vibeoffice_invalid_enabled', []));

			return null;
		}

		return $this->vibeofficeResult($guard->withLock(function () use (
			$configuration, $service, $guard, $enabled,
		): Result {
			$box = $guard->checkBoxPortal();
			if (!$box->isSuccess())
			{
				return $box;
			}
			if ($enabled === 'Y')
			{
				$managed = $configuration->getManagedState();
				if ($managed !== null && !($managed['activated'] ?? false))
				{
					return (new Result())->addError(new Error('', 'vibeoffice_not_activated'));
				}
				if (!$configuration->hasReadableCredentials())
				{
					return (new Result())->addError(new Error('', 'vibeoffice_not_connected'));
				}
			}
			try
			{
				if ($enabled === 'Y')
				{
					$configuration->enableOnPortal();
					// Switching VibeOffice back on resumes the hourly check, so a later loss of keys is restored again.
					// A Docs refusal of the administrator stays: only Docs registration lifts it.
					if (Document\Vibeoffice\Box\AutoConnectJournal::isDisabledByVibeofficeSwitch())
					{
						Document\Vibeoffice\Box\AutoConnectJournal::reset();
					}
				}
				else
				{
					$configuration->disableOnPortal();
					Document\Vibeoffice\Box\AutoConnectJournal::disable(
						Document\Vibeoffice\Box\AutoConnectJournal::DISABLED_BY_VIBEOFFICE,
					);
				}
			}
			catch (ConfigurationException)
			{
				return (new Result())->addError(new Error('', 'vibeoffice_feature_change_failed', [
					'enabled' => Document\Vibeoffice\Feature::isEnabledOnPortal(),
				]));
			}

			return (new Result())->setData(['state' => $service->getState()]);
		}));
	}

	private function checkVibeofficeAdmin(): bool
	{
		if (
			!$this->getCurrentUser()->isAdmin()
			|| !class_exists(Feature::class)
			|| !Feature::isEnabled(VibeofficeAdministrationFlag::class)
		)
		{
			$this->addError(new Error('', 'access_denied'));

			return false;
		}

		return true;
	}

	private function vibeofficeResult(Result $result): ?array
	{
		if ($result->isSuccess())
		{
			return $result->getData();
		}
		$allowed = [
			'tariff_restriction', 'demo_restriction', 'domain_verification',
			'vibeoffice_restore_required', 'vibeoffice_unknown_key', 'vibeoffice_confirm_incomplete',
			'vibeoffice_operation_in_progress', 'vibeoffice_platform_unavailable',
			'vibeoffice_http_not_allowed', 'vibeoffice_protocol_unsupported',
			'vibeoffice_service_outdated', 'vibeoffice_documentproxy_unavailable',
			'vibeoffice_box_only', 'vibeoffice_local_override', 'vibeoffice_quiet_required',
			'vibeoffice_custom_server_selected', 'vibeoffice_domain_confirmation_required',
			'vibeoffice_not_connected', 'vibeoffice_not_activated', 'vibeoffice_activation_failed',
			'vibeoffice_feature_change_failed',
		];
		foreach ($result->getErrors() as $error)
		{
			$code = in_array($error->getCode(), $allowed, true)
				? $error->getCode() : 'vibeoffice_documentproxy_unavailable';
			$data = is_array($error->getCustomData()) ? $error->getCustomData() : [];
			$this->addError(new Error('', $code, $this->vibeofficeErrorData($code, $data)));
		}

		return null;
	}

	private function vibeofficeErrorData(string $code, array $data): array
	{
		$safe = [];
		$counts = match ($code)
		{
			'vibeoffice_quiet_required' => ['activeSessions', 'pendingDeliveries'],
			'vibeoffice_confirm_incomplete' => ['revokePending'],
			default => [],
		};
		if (
			in_array($code, ['vibeoffice_quiet_required', 'vibeoffice_feature_change_failed'], true)
			&& is_bool($data['enabled'] ?? null)
		)
		{
			$safe['enabled'] = $data['enabled'];
		}
		foreach ($counts as $field)
		{
			if (is_int($data[$field] ?? null) && $data[$field] >= 0)
			{
				$safe[$field] = $data[$field];
			}
		}
		if (in_array($code, ['vibeoffice_domain_confirmation_required', 'domain_verification'], true))
		{
			foreach (['requestDomain', 'domain'] as $field)
			{
				if (!is_string($data[$field] ?? null) || strlen($data[$field]) > 2048
					|| preg_match('/[\x00-\x20\x7f]/', $data[$field]) === 1)
				{
					continue;
				}
				$uri = new Uri($data[$field]);
				if (in_array($uri->getScheme(), ['http', 'https'], true) && $uri->getHost() !== ''
					&& $uri->getUserInfo() === '' && in_array($uri->getPath(), ['', '/'], true)
					&& $uri->getQuery() === '' && $uri->getFragment() === '')
				{
					$safe[$field] = $data[$field];
				}
			}
		}
		if ($code === 'vibeoffice_platform_unavailable')
		{
			if (is_int($data['httpStatus'] ?? null) && $data['httpStatus'] >= 100 && $data['httpStatus'] <= 599)
			{
				$safe['httpStatus'] = $data['httpStatus'];
			}
			if (in_array($data['platformCode'] ?? null, [
				'unauthorized', 'rate_limited', 'internal', 'validation',
				'unknown_host', 'unknown_key', 'host_exists', 'no_webhook_url',
			], true))
			{
				$safe['platformCode'] = $data['platformCode'];
			}
		}
		if ($code === 'vibeoffice_protocol_unsupported' && ($data['supported'] ?? null) === [1])
		{
			$safe['supported'] = [1];
		}

		return $safe;
	}

	public function verifyDomainAction(): ?array
	{
		$configuration = new Document\OnlyOffice\Configuration();
		$tempSecretForDomainVerification = $configuration->getTempSecretForDomainVerification();
		if (!$tempSecretForDomainVerification)
		{
			$diagnostics = null;
			try
			{
				$diagnostics = $configuration->describeEmptyTempSecret();
			}
			catch (\Throwable)
			{
				// Diagnostics must never change the answer.
			}
			$this->addError(new Error('Empty secret.', 0, $diagnostics));

			return null;
		}

		try
		{
			$cipher = new Cipher();
			$message = base64_encode($cipher->encrypt('42', $tempSecretForDomainVerification));
		}
		catch (SecurityException $securityException)
		{
			$this->addError(new Error("Cipher doesn't happy."));

			return null;
		}

		return [
			'message' => $message,
		];
	}

	public function listAllowedServersAction(): array
	{
		$result = Document\OnlyOffice\Cloud\ServerList::get();
		$this->addErrors($result->getErrors());

		return $result->getData();
	}

	public function baasServiceStatusAction(string $signedData): void
	{
		if (!Document\OnlyOffice\OnlyOfficeHandler::isEnabled(true))
		{
			return;
		}

		$onlyOfficeSecretKey =
			ServiceLocator::getInstance()
				->get('disk.onlyofficeConfiguration')
				->getSecretKey(true)
		;

		$signer = (new Signer())->setKey($onlyOfficeSecretKey);

		try
		{
			$unsignedData = $signer->unsign($signedData);
			$data = Json::decode($unsignedData);
		}
		catch (Throwable)
		{
			$this->addError(new Error('Invalid data'));

			return;
		}

		$serviceCode = $data['serviceCode'] ?? null;
		$isActive = $data['isActive'] ?? null;

		if (!is_string($serviceCode) || !is_bool($isActive))
		{
			$this->addError(new Error('Invalid data'));

			return;
		}

		if ($serviceCode === Disk\Integration\Baas\BaasSessionBoostService::SERVICE_CODE)
		{
			Document\OnlyOffice\Cloud\LimitInfo::invalidateClientLimitCache();

			$newServersType =
				$isActive
					? Disk\Internal\Enum\ServersTypesEnum::Booster
					: Disk\Internal\Enum\ServersTypesEnum::Regular
			;

			$currentServersType = Disk\Configuration::getOnlyOfficeServersType();

			if ($newServersType === $currentServersType)
			{
				return;
			}

			$switchServersTypeCommand = new Disk\Internal\Command\SwitchOnlyOfficeServersTypeCommand(
				newServersType: $newServersType,
				logger: null,
			);

			$switchServersTypeResult = $switchServersTypeCommand->run();

			if (!$switchServersTypeResult->isSuccess())
			{
				$this->addErrors($switchServersTypeResult->getErrors());

				return;
			}

			$sendOnlyOfficeForceReloadEventCommand = new Disk\Internal\Command\SendOnlyOfficeForceReloadEventCommand(
				newServersType: $newServersType,
				logger: null,
			);

			$sendOnlyOfficeForceReloadEventResult = $sendOnlyOfficeForceReloadEventCommand->run();

			if (!$sendOnlyOfficeForceReloadEventResult->isSuccess())
			{
				$this->addErrors($sendOnlyOfficeForceReloadEventResult->getErrors());
			}
		}
	}
}
