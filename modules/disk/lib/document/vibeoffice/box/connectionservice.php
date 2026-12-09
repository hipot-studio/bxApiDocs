<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Closure;
use Throwable;

final class ConnectionService
{
	private readonly Vibeoffice\Configuration $configuration;
	private readonly OnlyOffice\Configuration $documents;
	private readonly ConnectionGuard $guard;

	public function __construct(
		?Vibeoffice\Configuration $configuration = null,
		?OnlyOffice\Configuration $documents = null,
		?ConnectionGuard $guard = null,
		private readonly ?Closure $clientFactory = null,
	)
	{
		$this->configuration = $configuration ?? new Vibeoffice\Configuration();
		$this->documents = $documents ?? new OnlyOffice\Configuration();
		$this->guard = $guard ?? new ConnectionGuard(configuration: $this->configuration);
	}

	/**
	 * @param string|null $domain Portal address for the agent: under cron the request has no scheme and port.
	 */
	public function connect(
		string $serviceUrl, string $languageId, string $initiator = 'admin', ?string $domain = null,
		?callable $stillSelected = null,
	): Result
	{
		return $this->guard->withLock(function () use ($serviceUrl, $languageId, $initiator, $domain, $stillSelected): Result {
			if ($initiator === 'admin') { AutoConnectJournal::reset(); }
			return $this->register($serviceUrl, $languageId, false, false, '', $initiator, $domain, $stillSelected);
		});
	}

	public function restore(
		string $serviceUrl,
		string $languageId,
		bool $discardPrevious,
		string $confirmedDomain = '',
		string $initiator = 'admin',
		?string $agentDomain = null,
		?callable $stillSelected = null,
	): Result
	{
		return $this->guard->withLock(fn (): Result => $this->register(
			$serviceUrl, $languageId, true, $discardPrevious, $confirmedDomain, $initiator, $agentDomain, $stillSelected,
		));
	}

	/** @param null|array{policyBindingId:?string,domain:string,hostId:string,platformId:string,keyId:string,registrationIdentity:string} $verifiedBinding */
	public function restoreIfIncomplete(string $domain, callable $stillSelected, ?array $verifiedBinding = null): Result
	{
		return $this->guard->withLock(fn (): Result => $this->register(
			'', LANGUAGE_ID, true, false, '', 'agent', $domain, $stillSelected, onlyIfIncomplete: true, verifiedBinding: $verifiedBinding,
		));
	}

	/** @param null|callable(array{serverHost: string, clientId: string}, bool): Result $verifyClient */
	public function restoreRegistration(
		string $domain, callable $stillSelected, ?callable $verifyClient = null, int $proxyIndex = 0, array $docsSearch = [],
	): Result
	{
		return $this->guard->withLock(function () use ($domain, $stillSelected, $verifyClient, $proxyIndex, $docsSearch): Result {
			$box = $this->guard->checkBoxPortal();
			if (!$box->isSuccess())
			{
				return $box;
			}
			if ($this->configuration->hasLocalCredentialOverride() || $this->configuration->hasStoredSiteConnection()
				|| $this->hasFileDocumentServer())
			{
				return $this->error('vibeoffice_local_override');
			}
			$hints = $this->documents->getStoredCloudRegistrationHints();
			if ($hints['complete'])
			{
				return new Result();
			}
			$stored = $this->getStoredConnectionState();
			$storedDomain = trim((string)($stored['managed']['domain'] ?? ''));
			if (!self::isHttpsDomain($domain) || ($storedDomain !== '' && $storedDomain !== $domain))
			{
				return $this->error('vibeoffice_domain_confirmation_required');
			}
			if ($verifyClient === null && !$this->configuration->hasNoStoredConnection())
			{
				return $this->error('vibeoffice_restore_required');
			}
			$servers = OnlyOffice\Cloud\ServerList::get(httpsOnly: true)->getData()['servers'] ?? [];
			$proxies = [];
			foreach ($servers as $server)
			{
				$proxy = $server['proxy'] ?? null;
				if (!is_string($proxy)) { continue; }
				$origin = self::httpsOrigin(str_contains($proxy, '://') ? $proxy : 'https://' . $proxy);
				if ($origin !== null) { $proxies[$origin] = $origin; }
			}
			if ($proxies === []) { return $this->error('vibeoffice_documentproxy_unavailable'); }
			$previousOrigin = self::httpsOrigin($hints['serverHost'] ?? '');
			if ($hints['serverHost'] !== null)
			{
				if ($previousOrigin === null || !isset($proxies[$previousOrigin]))
				{
					return $this->error('vibeoffice_restore_required');
				}
				$proxies = [$previousOrigin => $previousOrigin];
			}
			$proxy = array_values($proxies)[max(0, $proxyIndex) % count($proxies)];
			if (!$stillSelected()) { return $this->error('vibeoffice_editor_changed'); }
			$result = $verifyClient === null
				? $this->discoverDocsRegistration($domain, array_values($proxies), $hints, $docsSearch, $stillSelected)
				: $this->client($proxy)->findRegisteredClient(LANGUAGE_ID, $domain);
			if (!$result->isSuccess())
			{
				if ($verifyClient !== null && $result->getErrors()[0]->getCode() !== 'domain_verification')
				{
					return $this->error('vibeoffice_documentproxy_unavailable');
				}
				return $result;
			}
			$data = $result->getData();
			$proof = null;
			if ($verifyClient !== null)
			{
				if (!$data['found'] || self::httpsOrigin($data['client']['serverHost']) !== $proxy
					|| ($hints['clientId'] !== null && $hints['clientId'] !== $data['client']['clientId']))
				{
					return $this->error('vibeoffice_restore_required');
				}
				// Without local Docs identity, a matching domain can occur on more than one regional proxy.
				$needsBinding = count($proxies) > 1 && $hints['clientId'] === null && $previousOrigin !== $proxy;
				$verified = $verifyClient(['serverHost' => $data['client']['serverHost'], 'clientId' => $data['client']['clientId']], $needsBinding);
				if (!$verified->isSuccess()) { return $this->error('vibeoffice_restore_required'); }
				$proof = $verified->getData();
			}
			elseif (!self::isHttpsOrigin($data['client']['serverHost']))
			{
				return $this->error('vibeoffice_http_not_allowed');
			}

			return CloudDocumentsSelection::withLock(function () use ($data, $stored, $stillSelected, $domain, $proof, $hints): Result {
				if (!$stillSelected() || $this->documents->getStoredCloudRegistrationHints() !== $hints
					|| !$this->isSameConnection($stored, $this->getStoredConnectionState()))
				{
					return $this->error('vibeoffice_editor_changed');
				}
				$connection = \Bitrix\Main\Application::getConnection();
				$connection->startTransaction();
				try
				{
					$ready = new Result();
					if ($this->configuration->hasStoredSiteConnection())
					{
						$ready = $this->error('vibeoffice_local_override');
					}
					elseif ($proof !== null)
					{
						$ready = $this->checkVerifiedBinding($proof, $domain, $data['client'], $stored['keyId']);
					}
					if ($ready->isSuccess())
					{
						$this->documents->storeCloudRegistration($data['client']);
						\Bitrix\Main\Config\Option::set('disk', 'disk_onlyoffice_server', $data['documentServer']['host']);
					}
					$connection->commitTransaction();
					if ($proof !== null && $ready->isSuccess())
					{
						$ready->setData(['registrationIdentity' => hash('sha256', $data['client']['serverHost'] . "\0" . $data['client']['clientId'])]);
					}
					return $ready;
				}
				catch (Throwable $exception)
				{
					$connection->rollbackTransaction();
					throw $exception;
				}
				finally
				{
					\Bitrix\Main\Application::getInstance()->getManagedCache()->clean('b_option:disk', 'b_option');
				}
			}, 5);
		});
	}

	/**
	 * Probe one origin per hourly attempt. Only consecutive explicit misses for distinct origins in
	 * this lookup can establish uniqueness or authorize registration. A failed request breaks the run.
	 */
	private function discoverDocsRegistration(
		string $domain, array $proxies, array $hints, array $search, callable $stillSelected,
	): Result
	{
		$scope = hash('sha256', serialize([$domain, $proxies, $hints]));
		$count = count($proxies);
		$index = 0;
		$misses = 0;
		if (($search['scope'] ?? null) === $scope && ($search['next'] ?? -1) >= 0 && $search['next'] < $count
			&& ($search['misses'] ?? -1) >= 0 && $search['misses'] <= $count)
		{
			$index = $search['next'];
			$misses = $search['misses'];
		}
		$hasHint = $hints['clientId'] !== null || $hints['serverHost'] !== null || $hints['secretIdentity'] !== null;
		if ($misses === $count && !$hasHint)
		{
			if (!$stillSelected() || $this->documents->getStoredCloudRegistrationHints() !== $hints
				|| !$this->configuration->hasNoStoredConnection() || (new Vibeoffice\Webhook\SignaturePolicyRepository())->getCurrent() !== null)
			{
				return $this->error('vibeoffice_restore_required');
			}
			$result = $this->client($proxies[0])->registerDocuments(LANGUAGE_ID, $domain);
			if ($result->isSuccess() && self::httpsOrigin($result->getData()['client']['serverHost']) !== $proxies[0])
			{
				return $this->error('vibeoffice_restore_required');
			}
			return $result;
		}

		$proxy = $proxies[$index];
		$result = $this->client($proxy)->findRegisteredClient(LANGUAGE_ID, $domain);
		$next = ['scope' => $scope, 'next' => ($index + 1) % $count, 'misses' => 0];
		if (!$result->isSuccess())
		{
			if ($result->getErrors()[0]->getCode() !== 'domain_verification')
			{
				$result = $this->error('vibeoffice_documentproxy_unavailable');
			}
			return $result->setData(['docsSearch' => $next]);
		}
		$data = $result->getData();
		$foreign = $data['found'] && $hints['clientId'] !== null && $hints['clientId'] !== $data['client']['clientId'];
		if (!$data['found'] || $foreign)
		{
			// A client with another known ID is not this box's registration, so it counts as a miss for uniqueness.
			$next['misses'] = min($count, $misses + 1);
		}
		else
		{
			$client = $data['client'];
			$matches = self::httpsOrigin($client['serverHost']) === $proxy
				&& ($hints['clientId'] === null || $hints['clientId'] === $client['clientId'])
				&& ($hints['secretIdentity'] === null || hash('sha256', $client['secretKey']) === $hints['secretIdentity']);
			if ($matches && ($hints['secretIdentity'] !== null || $misses >= $count - 1))
			{
				return $result;
			}
		}
		return $this->error('vibeoffice_restore_required')->setData(['docsSearch' => $next]);
	}

	/**
	 * An own document server configured in disk-documents.php takes precedence over the saved options: a cloud
	 * registration would replace the secret it signs documents with. The agent leaves such a box alone.
	 */
	private function hasFileDocumentServer(): bool
	{
		return $this->documents->getLocalValues('server') !== null || $this->documents->getLocalValues('secret_key') !== null;
	}

	public static function isHttpsOrigin(string $url): bool
	{
		return self::httpsOrigin($url) !== null;
	}

	/** The portal domain may be an IDN: its syntax is checked by the ASCII host, the original string is kept for the lookup. */
	public static function isHttpsDomain(string $url): bool
	{
		if (self::isHttpsOrigin($url))
		{
			return true;
		}
		if (!preg_match('~\Ahttps://([^/:?#@\s]+)((?::[0-9]{1,5})?/?)\z~uD', $url, $parts) || !preg_match('/[^\x00-\x7f]/', $parts[1]))
		{
			return false;
		}
		$host = \CBXPunycode::ToASCII($parts[1], $errors);

		return is_string($host) && $host !== '' && self::isHttpsOrigin('https://' . $host . $parts[2]);
	}

	private static function httpsOrigin(string $url): ?string
	{
		if (!preg_match('~\Ahttps://([a-z0-9.-]+)(?::([0-9]{1,5}))?/?\z~iD', $url, $parts))
		{
			return null;
		}
		$port = isset($parts[2]) ? (int)$parts[2] : 443;
		if ($port < 1 || $port > 65535) { return null; }

		return 'https://' . strtolower($parts[1]) . ($port === 443 ? '' : ':' . $port);
	}

	public function rotate(): Result
	{
		return $this->guard->withLock(function (): Result {
			$box = $this->guard->checkBoxPortal();
			if (!$box->isSuccess())
			{
				return $box;
			}
			$override = $this->guard->checkNoLocalOverride();
			if (!$override->isSuccess())
			{
				return $override;
			}
			$managed = $this->configuration->getManagedState();
			if ($managed === null)
			{
				return $this->error('vibeoffice_not_connected');
			}
			$registration = $this->documents->getStoredCloudRegistrationData();
			if ($registration === null || !$this->configuration->hasReadableCredentials())
			{
				return $this->error('vibeoffice_restore_required');
			}
			$server = (string)$this->configuration->getServer();
			$currentIdentity = Vibeoffice\OpenRecoveryBinding::calculateConnectionIdentity(
				$server, $this->configuration->getKeyId(),
			);
			try
			{
				$policy = (new Vibeoffice\Webhook\SignaturePolicyRepository())->getCurrent();
				if ($policy !== null && (int)$policy['RECEIVE_MIN'] === 2
					&& $policy['HOST_ID'] !== ($managed['hostId'] ?? null))
				{
					return $this->error('vibeoffice_restore_required');
				}
				if (isset($policy['OPEN_RECOVERY_BINDING'])
					&& ($policy['OPEN_RECOVERY_BINDING']['connectionIdentity'] ?? null) !== $currentIdentity)
				{
					return $this->error('vibeoffice_restore_required');
				}
			}
			catch (Throwable)
			{
				return $this->error('vibeoffice_restore_required');
			}
			$result = $this->client($registration['serverHost'])->rotate(
				$registration['clientId'], $this->configuration->getKeyId(),
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
			$vibeoffice = $result->getData()['vibeoffice'];
			if (!isset($vibeoffice['apiSecret']))
			{
				return $this->error('vibeoffice_restore_required');
			}
			if (($managed['hostId'] ?? null) !== $vibeoffice['hostId'])
			{
				return $this->error('vibeoffice_restore_required');
			}
			if (rtrim($server, '/') !== rtrim($vibeoffice['server'], '/'))
			{
				return $this->error('vibeoffice_restore_required');
			}
			$rotatedIdentity = Vibeoffice\OpenRecoveryBinding::calculateConnectionIdentity(
				$vibeoffice['server'], $vibeoffice['keyId'],
			);
			$publicationError = null;
			$publish = function () use ($vibeoffice, &$publicationError): array {
				$snapshot = $this->configuration->replaceManagedCredentials([
					'server' => $vibeoffice['server'],
					'keyId' => $vibeoffice['keyId'],
					'apiSecret' => $vibeoffice['apiSecret'],
				], true, ['keyConfirmed' => false], preserveWebhookSecret: true,
					onWrittenError: static function (Throwable $exception) use (&$publicationError): void {
						$publicationError = $exception;
					},
				);

				return $this->publicationKeys($snapshot);
			};
			try
			{
				$publishedPolicy = (new Vibeoffice\Webhook\SignaturePolicyRepository())->rotateCredentials(
					$vibeoffice['hostId'], $currentIdentity, $rotatedIdentity, $publish,
				);
			}
			catch (Throwable)
			{
				return $this->error('vibeoffice_restore_required');
			}
			if ($publicationError !== null)
			{
				if ($publishedPolicy === null)
				{
					throw $publicationError;
				}

				return $this->error('vibeoffice_restore_required');
			}

			return $this->stateResult();
		});
	}

	public function getState(string $initiator = 'admin'): array
	{
		$managed = $initiator === 'agent' ? $this->getStoredConnectionState()['managed'] : $this->configuration->getManagedState();

		$docs = $initiator === 'agent' ? $this->documents->getStoredCloudRegistrationHints() : null;

		return [
			'box' => $this->guard->checkBoxPortal()->isSuccess(),
			'managed' => $managed !== null,
			'hostId' => $managed['hostId'] ?? null,
			'domain' => $managed['domain'] ?? null,
			'requestDomain' => RegistrationClient::requestDomain($initiator),
			'keyState' => $managed === null ? 'none' : (!empty($managed['keyConfirmed']) ? 'confirmed' : 'issued'),
			'activated' => (bool)($managed['activated'] ?? false),
			'enabled' => Vibeoffice\Feature::isEnabledOnPortal(),
			'customServerSelected' => Configuration::isCustomServerSaved(),
			'localOverride' => $this->configuration->hasLocalCredentialOverride()
				|| ($initiator === 'agent' && ($this->configuration->hasStoredSiteConnection() || $this->hasFileDocumentServer())),
			'hasStoredRegistration' => $docs['complete'] ?? ($this->documents->getStoredCloudRegistrationData() !== null),
			'previousUntil' => $managed['previousUntil'] ?? null,
		] + ($docs === null ? [] : ['hasRegistrationHint' => $docs['clientId'] !== null || $docs['secretIdentity'] !== null || self::isHttpsOrigin($docs['serverHost'] ?? '')]);
	}

	/** Returns a primary snapshot or propagates a read failure to the agent. */
	public function getStoredConnectionState(): array
	{
		return $this->configuration->getStoredConnectionState();
	}

	private function register(
		string $serviceUrl,
		string $languageId,
		bool $restore,
		bool $discardPrevious,
		string $confirmedDomain,
		string $initiator = 'admin',
		?string $agentDomain = null,
		?callable $stillSelected = null,
		bool $onlyIfIncomplete = false,
		?array $verifiedBinding = null,
	): Result
	{
		$box = $this->guard->checkBoxPortal();
		if (!$box->isSuccess())
		{
			return $box;
		}
		if (Configuration::isCustomServerSaved())
		{
			return $this->error('vibeoffice_custom_server_selected');
		}
		$local = $this->guard->checkNoLocalOverride();
		if (!$local->isSuccess())
		{
			return $local;
		}
		$automatic = $initiator === 'agent';
		try
		{
			$stored = $this->getStoredConnectionState();
			$readable = $stored['complete'];
			if ($onlyIfIncomplete && $readable)
			{
				return new Result();
			}
			$reinstallRestore = $restore && !$readable && $this->configuration->hasNoStoredConnection(
				ignoreGlobalLegacyCredentials: $verifiedBinding !== null && $stored['managed'] === null,
			);
			$repository = new Vibeoffice\Webhook\SignaturePolicyRepository();
			$policy = $repository->getCurrent();
		}
		catch (Throwable $exception)
		{
			return $this->failureOf($exception);
		}
		$managed = $stored['managed'];
		$domain = $initiator === 'agent' && $agentDomain !== null ? $agentDomain : RegistrationClient::requestDomain($initiator);
		$storedDomain = (string)($managed['domain'] ?? '');
		$storedHost = (string)($managed['hostId'] ?? '');
		// A status write over an empty read could leave only flags. Without a stored domain there is nothing to change:
		// the documentproxy checks the Docs client binding before it issues keys, as for a box without any record.
		$recoverKnownBinding = $restore && $automatic && !$readable && $managed !== null
			&& ($policy !== null || trim($storedDomain) === '');
		$domainChanged = $managed !== null && $storedDomain !== $domain && !($recoverKnownBinding && trim($storedDomain) === '');
		if (!$restore && ($domainChanged || ($managed !== null && !$readable)))
		{
			return $this->error('vibeoffice_restore_required');
		}
		if ($restore && $domainChanged && $confirmedDomain !== $domain)
		{
			return $this->error('vibeoffice_domain_confirmation_required', [
				'requestDomain' => $domain, 'domain' => $managed['domain'] ?? null,
			]);
		}
		$quietChecked = false;
		if ($this->guard->isTenantSwitch($managed, $readable, $domain))
		{
			$quiet = $this->guard->checkQuiet();
			if (!$quiet->isSuccess())
			{
				return $quiet;
			}
			$quietChecked = true;
		}
		$currentIdentity = $stored['identity'];
		if ($automatic && $policy !== null && trim($storedHost) !== '' && $policy['HOST_ID'] !== $storedHost)
		{
			return $this->error('vibeoffice_host_change_requires_admin');
		}
		if ($stillSelected !== null)
		{
			if (!$stillSelected())
			{
				return $this->error('vibeoffice_editor_changed');
			}
			$now = $this->getStoredConnectionState();
			if ($onlyIfIncomplete && $now['complete'])
			{
				return new Result();
			}
			if (!$this->isSameConnection($stored, $now))
			{
				return $this->error('vibeoffice_restore_required');
			}
		}
		if ($automatic && $this->configuration->hasStoredSiteConnection())
		{
			return $this->error('vibeoffice_local_override');
		}
		$registration = $this->documents->getStoredCloudRegistrationData($automatic);
		$requestUrl = $registration['serverHost'] ?? $serviceUrl;
		if ($automatic && !self::isHttpsOrigin($requestUrl))
		{
			return $this->error('vibeoffice_http_not_allowed');
		}
		if ($verifiedBinding !== null)
		{
			if ($verifiedBinding === [] || $policy === null)
			{
				return $this->error('vibeoffice_restore_required');
			}
			$verified = $this->checkVerifiedBinding($verifiedBinding, $domain, $registration, $stored['keyId']);
			if (!$verified->isSuccess()) { return $verified; }
		}
		$expectedBinding = null;
		if ($automatic && ($restore || $policy !== null || $managed !== null
			|| trim((string)$stored['server']) !== '' || trim((string)$stored['keyId']) !== ''))
		{
			if (empty($registration['clientId']))
			{
				return $this->error('vibeoffice_restore_required');
			}
			$hostId = $policy['HOST_ID'] ?? trim($storedHost);
			$expectedBinding = array_filter([
				'clientId' => $registration['clientId'], 'hostId' => $hostId,
				'platformId' => $policy['PLATFORM_ID'] ?? null, 'server' => trim((string)$stored['server']),
				'keyId' => $hostId === '' ? trim((string)$stored['keyId']) : null,
			], static fn ($value) => $value !== null && $value !== '');
		}
		$client = $this->client($requestUrl);
		$result = $restore
			? $client->restore($languageId, $initiator, $domain, $expectedBinding)
			: $client->connect($languageId, $readable ? $stored['keyId'] : null, $initiator, $domain, $expectedBinding)
		;
		if (!$result->isSuccess())
		{
			return $result;
		}
		$data = $result->getData();
		$vibeoffice = $data['vibeoffice'];
		if ($automatic && ($repository->getCurrent()['BINDING_ID'] ?? null) !== ($policy['BINDING_ID'] ?? null))
		{
			return $this->error('vibeoffice_restore_required');
		}
		$tenantChanged = $managed !== null && $storedHost !== $vibeoffice['hostId']
			&& !($recoverKnownBinding && trim($storedHost) === '');
		$hostChanged = $tenantChanged || ($policy !== null && $policy['HOST_ID'] !== $vibeoffice['hostId']);
		// An automatic restore never switches the host: only an administrator confirms that. Nothing is stored yet.
		if ($hostChanged && $automatic)
		{
			return $this->error('vibeoffice_host_change_requires_admin');
		}
		if ($automatic && !$readable)
		{
			$server = trim((string)$stored['server']);
			if (($server !== '' && rtrim($server, '/') !== rtrim($vibeoffice['server'], '/'))
				|| ($policy !== null && ($vibeoffice['webhookSignature']['platform_instance_id'] ?? null) !== $policy['PLATFORM_ID']))
			{
				return $this->error('vibeoffice_restore_required');
			}
		}
		$requiresQuiet = $readable || isset($vibeoffice['webhookSignature']) || $policy !== null;
		if ($hostChanged && $requiresQuiet && !$quietChecked)
		{
			$quiet = $this->guard->checkQuiet();
			if (!$quiet->isSuccess())
			{
				return $quiet;
			}
			$quietChecked = true;
		}
		if (!isset($vibeoffice['apiSecret']) && !isset($vibeoffice['webhookSecret']))
		{
			if ($restore || !$readable || $managed === null
				|| ($managed['hostId'] ?? null) !== $vibeoffice['hostId']
				|| $stored['keyId'] !== $vibeoffice['keyId'])
			{
				return $this->error('vibeoffice_restore_required');
			}

			$binding = $this->bindWebhookSignature($vibeoffice);
			if (!$binding->isSuccess())
			{
				return $binding;
			}

			return $this->stateResult();
		}
		if (!isset($vibeoffice['apiSecret'], $vibeoffice['webhookSecret'], $data['client'], $data['documentServer']))
		{
			return $this->error('vibeoffice_documentproxy_unavailable');
		}
		if ($verifiedBinding !== null && !$this->matchesVerifiedClient($verifiedBinding, $data['client']))
		{
			return $this->error('vibeoffice_restore_required');
		}
		$repairRecoveryBinding = false;
		if ($policy !== null && $policy['HOST_ID'] === $vibeoffice['hostId']
			&& isset($policy['OPEN_RECOVERY_BINDING'])
			&& $policy['OPEN_RECOVERY_BINDING']['connectionIdentity'] !== $currentIdentity)
		{
			$status = $vibeoffice['webhookSignature'] ?? null;
			if (!$restore || $status === null || $status['host_id'] !== $policy['HOST_ID']
				|| $status['platform_instance_id'] !== $policy['PLATFORM_ID'])
			{
				return $this->error('vibeoffice_restore_required');
			}
			// The returned host and platform match the saved policy. Missing metadata can be restored,
			// while a different saved domain, host or server has already been refused.
			if (!$quietChecked && !$reinstallRestore && !$recoverKnownBinding)
			{
				$quiet = $this->guard->checkQuiet();
				if (!$quiet->isSuccess())
				{
					return $quiet;
				}
				$quietChecked = true;
			}
			$repairRecoveryBinding = true;
		}
		$confirmedSwitch = $restore && $tenantChanged && $quietChecked;
		if ($tenantChanged && in_array($vibeoffice['webhookSecret'], [
			$this->configuration->getWebhookSecret(), $this->configuration->getPreviousWebhookSecret(),
		], true))
		{
			return $this->error('vibeoffice_restore_required');
		}
		$publish = function () use (
			$data, $vibeoffice, $readable, $discardPrevious, $domain, $managed, $stored, $automatic, $verifiedBinding,
			$registration,
		): array {
			// An administrator who saved another Docs registration during the request wins over the late reply.
			if (!$this->isSameConnection($stored, $this->configuration->getStoredConnectionState(true))
				|| ($automatic && !self::sameDocsClient($registration, $this->documents->getStoredCloudRegistrationData(true)))
				|| ($automatic && $this->configuration->hasStoredSiteConnection())
				|| ($verifiedBinding !== null && !$this->matchesVerifiedClient($verifiedBinding, $this->documents->getStoredCloudRegistrationData(true))))
			{
				throw new \RuntimeException('The connection changed during registration.');
			}
			$this->documents->storeCloudRegistration($data['client']);
			$snapshot = $this->configuration->replaceManagedCredentials([
				'server' => $vibeoffice['server'],
				'keyId' => $vibeoffice['keyId'],
				'apiSecret' => $vibeoffice['apiSecret'],
				'webhookSecret' => $vibeoffice['webhookSecret'],
			], $readable && !$discardPrevious, [
				'hostId' => $vibeoffice['hostId'],
				'domain' => $domain,
				'keyConfirmed' => false,
				'activated' => (bool)($managed['activated'] ?? false),
				'documentServerHost' => $data['documentServer']['host'],
			]);

			return $this->publicationKeys($snapshot);
		};
		$bind = fn (): Result => $this->bindWebhookSignature(
			$vibeoffice, $confirmedSwitch, $publish, $quietChecked, $repairRecoveryBinding,
			$automatic ? ($policy['BINDING_ID'] ?? '') : null,
		);
		$binding = $stillSelected === null ? $bind() : CloudDocumentsSelection::withLock(
			fn (): Result => $stillSelected() ? $bind() : $this->error('vibeoffice_editor_changed'), 5,
		);
		if (!$binding->isSuccess())
		{
			return $binding;
		}

		return $this->stateResult();
	}

	private static function sameDocsClient(?array $requested, ?array $current): bool
	{
		return ($requested['serverHost'] ?? null) === ($current['serverHost'] ?? null)
			&& ($requested['clientId'] ?? null) === ($current['clientId'] ?? null);
	}

	private function checkVerifiedBinding(array $proof, string $domain, ?array $client, ?string $storedKeyId): Result
	{
		try
		{
			$policy = (new Vibeoffice\Webhook\SignaturePolicyRepository())->getCurrent();
		}
		catch (Throwable $exception)
		{
			return $this->failureOf($exception);
		}
		if (($proof['policyBindingId'] ?? null) !== ($policy['BINDING_ID'] ?? null))
		{
			return $this->error('vibeoffice_restore_required');
		}
		// An empty proof means the candidate was verified without a local policy.
		if ($proof !== [] && (($proof['domain'] ?? null) !== $domain || empty($proof['keyId'])
			|| (trim((string)$storedKeyId) !== '' && $storedKeyId !== $proof['keyId'])
			|| ($policy !== null && (($proof['hostId'] ?? null) !== $policy['HOST_ID']
				|| ($proof['platformId'] ?? null) !== $policy['PLATFORM_ID']))
			|| !$this->matchesVerifiedClient($proof, $client)))
		{
			return $this->error('vibeoffice_restore_required');
		}
		return new Result();
	}

	private function matchesVerifiedClient(array $proof, ?array $client): bool
	{
		return $client !== null && ($proof['registrationIdentity'] ?? null)
			=== hash('sha256', $client['serverHost'] . "\0" . $client['clientId']);
	}

	private function isSameConnection(array $before, array $now): bool
	{
		return $now['identity'] === $before['identity'] && $now['complete'] === $before['complete']
			&& ($now['managed']['hostId'] ?? null) === ($before['managed']['hostId'] ?? null)
			&& ($now['managed']['domain'] ?? null) === ($before['managed']['domain'] ?? null);
	}

	private function bindWebhookSignature(
		array $vibeoffice, bool $confirmedSwitch = false,
		?callable $publishCredentials = null, bool $quietChecked = false, bool $repairRecoveryBinding = false,
		?string $expectedBindingId = null,
	): Result
	{
		$status = $vibeoffice['webhookSignature'] ?? null;
		try
		{
			$repository = new Vibeoffice\Webhook\SignaturePolicyRepository();
			$current = $repository->getCurrent();
			if ($current !== null)
			{
				if ($status === null)
				{
					$repository->refreshLegacy($vibeoffice['hostId'], $publishCredentials);

					return new Result();
				}
				if ($status !== null && (($current['HOST_ID'] === $status['host_id']
					&& $current['PLATFORM_ID'] !== $status['platform_instance_id'])
					|| ($current['HOST_ID'] !== $status['host_id'] && !$confirmedSwitch)))
				{
					return $this->error('vibeoffice_restore_required');
				}
				if ($status !== null && $current['HOST_ID'] !== $status['host_id'] && !$quietChecked)
				{
					$quiet = $this->guard->checkQuiet();
					if (!$quiet->isSuccess())
					{
						return $quiet;
					}
				}
			}
			if ($status !== null)
			{
				$repository->bind($status, $publishCredentials, $repairRecoveryBinding, $expectedBindingId);
			}
		}
		catch (Throwable $exception)
		{
			return $this->failureOf($exception);
		}

		if ($status === null && $publishCredentials !== null)
		{
			$publishCredentials();
		}

		return new Result();
	}

	private function publicationKeys(array $snapshot): array
	{
		return [
			'current' => $snapshot['credentials']['webhookSecret'],
			'previous' => $snapshot['previous']['webhookSecret'] ?? null,
			'previousUntil' => $snapshot['previous']['expiresAt'] ?? 0,
		];
	}

	private function client(string $serviceUrl): RegistrationClient
	{
		return $this->clientFactory === null
			? new RegistrationClient($serviceUrl)
			: ($this->clientFactory)($serviceUrl)
		;
	}

	private function stateResult(): Result
	{
		return (new Result())->setData(['state' => $this->getState()]);
	}

	/**
	 * A failure of the database (a lock wait, a deadlock, a lost connection) is temporary and is not a refusal to
	 * restore: it gets a code of its own, and the agent retries it hourly. Anything else stays a refusal.
	 */
	private function failureOf(Throwable $exception): Result
	{
		return $this->error($exception instanceof \Bitrix\Main\DB\Exception
			? 'vibeoffice_connection_storage_unavailable' : 'vibeoffice_restore_required');
	}

	private function error(string $code, array $customData = []): Result
	{
		return (new Result())->addError(new Error('The Vibeoffice operation cannot be completed.', $code, $customData));
	}
}
