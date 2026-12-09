<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\BitrixHandler;
use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Disk\Public\Command\ChangeDefaultViewerServiceCommand;
use Bitrix\Main\Application;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Closure;
use Throwable;

final class ConfirmationService
{
	public function __construct(
		private readonly ?ConnectionGuard $guard = null,
		private readonly ?Vibeoffice\Configuration $configuration = null,
		private readonly ?OnlyOffice\Configuration $onlyOfficeConfiguration = null,
		private readonly ?Closure $httpClientFactory = null,
	)
	{
	}

	/** Confirms the stored key and completes the first activation, if it is still pending. */
	public function check(string $initiator = 'admin', bool $keepViewer = false): Result
	{
		$guard = $this->guard ?? new ConnectionGuard(configuration: $this->configuration);

		return $guard->withLock(function () use ($guard, $initiator, $keepViewer): Result {
			try
			{
				return $this->checkLocked($guard, $initiator, $keepViewer);
			}
			catch (Throwable)
			{
				return $this->activationFailed();
			}
		});
	}

	private function checkLocked(ConnectionGuard $guard, string $initiator, bool $keepViewer): Result
	{
		$box = $guard->checkBoxPortal();
		if (!$box->isSuccess())
		{
			return $box;
		}
		$override = $guard->checkNoLocalOverride();
		if (!$override->isSuccess())
		{
			return $override;
		}
		$configuration = $this->configuration ?? new Vibeoffice\Configuration();
		$stored = $configuration->getStoredConnectionState();
		$managed = $stored['managed'];
		if ($managed === null)
		{
			return (new Result())->addError(new Error(
				'Connect Vibeoffice before checking the connection.', 'vibeoffice_not_connected',
			));
		}
		$documents = $this->onlyOfficeConfiguration ?? new OnlyOffice\Configuration();
		$registration = $documents->getStoredCloudRegistrationData($initiator === 'agent');
		$needsEditorAddress = !is_string($managed['documentServerHost'] ?? null)
			|| trim($managed['documentServerHost']) === '';
		if ($registration === null || !$stored['complete']
			|| !is_string($managed['hostId'] ?? null) || trim($managed['hostId']) === ''
			|| ($needsEditorAddress && ($initiator !== 'agent' || ($managed['activated'] ?? false))))
		{
			return $this->restoreRequired();
		}

		$policies = new Vibeoffice\Webhook\SignaturePolicyRepository();
		$policy = $policies->getCurrent();
		if ($policy !== null && ($needsEditorAddress || (int)$policy['RECEIVE_MIN'] === 2)
			&& $policy['HOST_ID'] !== $managed['hostId'])
		{
			return $this->restoreRequired();
		}

		$client = new RegistrationClient($registration['serverHost'], $this->httpClientFactory);
		$editorAddress = null;
		if ($needsEditorAddress)
		{
			$domain = $managed['domain'] ?? null;
			if (!is_string($domain) || !ConnectionService::isHttpsDomain($domain)
				|| !ConnectionService::isHttpsOrigin($registration['serverHost']))
			{
				return $this->restoreRequired();
			}
			$editorAddress = $this->classicDocsAddressForRecovery($configuration, $documents);
			if ($editorAddress === null)
			{
				return $this->restoreRequired();
			}
			$lookup = $client->findRegisteredClient(LANGUAGE_ID, $domain);
			if (!$lookup->isSuccess())
			{
				return (new Result())->addErrors($lookup->getErrors());
			}
			$found = $lookup->getData();
			if (!$found['found'] || $found['client'] !== $registration || $found['documentServer']['host'] !== $editorAddress)
			{
				return $this->restoreRequired();
			}
		}

		$keyId = $stored['keyId'];
		$confirmation = $client->confirm($registration['clientId'], $keyId, $initiator);
		if (!$confirmation->isSuccess())
		{
			return (new Result())->addErrors($confirmation->getErrors());
		}
		$vibeoffice = $confirmation->getData()['vibeoffice'];
		if ($vibeoffice['hostId'] !== ($managed['hostId'] ?? null) || $vibeoffice['keyId'] !== $keyId)
		{
			return (new Result())->addError(new Error(
				'The document service returned an unexpected connection.', 'vibeoffice_documentproxy_unavailable',
			));
		}
		$probe = $vibeoffice['probe'];
		if ($editorAddress === null)
		{
			$configuration->saveManagedState(['keyConfirmed' => true]);
		}

		if ($probe['ok'])
		{
			$failure = null;
			if ($initiator === 'agent')
			{
				$apply = function (array $selection) use (
					$configuration, $managed, $keepViewer, $editorAddress, $registration, $documents, $stored, $policies, $policy,
				): ?Result {
					$builtIn = $selection['service'] === BitrixHandler::getCode();
					if (!CloudDocumentsSelection::allowsAutoConnect($selection) || ($builtIn && !$keepViewer))
					{
						return (new Result())->addError(new Error(
							'The administrator selected another document editor.', 'vibeoffice_editor_changed',
						));
					}
					if ($editorAddress !== null)
					{
						if ($configuration->getStoredConnectionState() !== $stored
							|| $documents->getStoredCloudRegistrationData(true) !== $registration
							|| $this->classicDocsAddressForRecovery($configuration, $documents) !== $editorAddress
							|| ($policies->getCurrent()['BINDING_ID'] ?? null) !== ($policy['BINDING_ID'] ?? null))
						{
							return $this->restoreRequired();
						}
					}
					if (($managed['activated'] ?? false) && $selection['enabled'] === 'Y')
					{
						return null;
					}
					return $this->activate($configuration, $managed, $builtIn, $editorAddress);
				};
				$selection = CloudDocumentsSelection::read();
				if ($keepViewer && $selection['service'] === BitrixHandler::getCode())
				{
					// The built-in viewer stays selected: nothing to serialize with an administrator's choice.
					$failure = $apply($selection);
				}
				else
				{
					// The editor choice is saved without the connection lock. Under the selection lock an automatic
					// attempt re-reads it and switches the portal in one step, so another choice is never overridden.
					try
					{
						$failure = CloudDocumentsSelection::withLock(
							static fn (): ?Result => $apply(CloudDocumentsSelection::read()), 5,
						);
					}
					catch (SystemException)
					{
						$failure = (new Result())->addError(new Error(
							'The document editor selection is being changed. Try again.', 'vibeoffice_operation_in_progress',
						));
					}
				}
			}
			elseif (!($managed['activated'] ?? false) && !Configuration::isCustomServerSaved())
			{
				$failure = $this->activate($configuration, $managed);
			}
			if ($failure !== null)
			{
				return $failure;
			}
		}

		return (new Result())->setData(['probe' => $probe]);
	}

	/** The saved classic Docs URL and the administrator's choices can change during the lookup or probe. */
	private function classicDocsAddressForRecovery(Vibeoffice\Configuration $configuration, OnlyOffice\Configuration $documents): ?string
	{
		if ($configuration->hasStoredSiteConnection() || $documents->getLocalValues('server') !== null
			|| !CloudDocumentsSelection::allowsAutoConnect(CloudDocumentsSelection::read())
			|| (Vibeoffice\Feature::getStoredPortalSwitch() ?? CloudDocumentsSelection::getLegacyVibeofficeSwitch()) === false
			|| AutoConnectJournal::read(true)['state'] === 'disabled')
		{
			return null;
		}
		// ConnectionGuard holds master-only mode across this uncached read and the final check.
		$address = Application::getConnection()->queryScalar(
			"SELECT VALUE FROM b_option WHERE MODULE_ID = 'disk' AND NAME = 'disk_onlyoffice_server'",
		);
		if (!is_string($address) || filter_var($address, FILTER_VALIDATE_URL) === false)
		{
			return null;
		}
		$parts = parse_url($address);
		return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && isset($parts['host'])
			&& !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
			? $address : null;
	}

	private function restoreRequired(): Result
	{
		return (new Result())->addError(new Error(
			'Restore the Vibeoffice connection before checking it.', 'vibeoffice_restore_required',
		));
	}

	/** Switches the portal to the cloud editor; returns the failure or null on success. */
	private function activate(
		Vibeoffice\Configuration $configuration, array $managed, bool $keepViewer = false, ?string $recoveredAddress = null,
	): ?Result
	{
		if (!$keepViewer)
		{
			$selection = (new ChangeDefaultViewerServiceCommand(OnlyOffice\OnlyOfficeHandler::getCode()))->run();
			if (!$selection->isSuccess())
			{
				return $this->activationFailed();
			}
		}
		Option::set('disk', 'documents_enabled', 'Y');
		Configuration::resetEnabledDocuments();
		if ($recoveredAddress === null)
		{
			Option::set('disk', 'disk_onlyoffice_server', $managed['documentServerHost']);
		}
		try
		{
			$configuration->enableOnPortal();
		}
		catch (ConfigurationException)
		{
			return $this->activationFailed();
		}
		// Persist the completion marker last so an interrupted activation can be repeated.
		$state = ['activated' => true];
		if ($recoveredAddress !== null)
		{
			$state += ['documentServerHost' => $recoveredAddress, 'keyConfirmed' => true];
		}
		$configuration->saveManagedState($state);

		return null;
	}

	private function activationFailed(): Result
	{
		return (new Result())->addError(new Error(
			'Vibeoffice activation could not be completed. Check the connection again.', 'vibeoffice_activation_failed',
		));
	}
}
