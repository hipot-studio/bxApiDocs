<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\BitrixHandler;
use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice\Cloud\AutoConnectSchedule;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnect;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Configuration as DiskConfiguration;
use Bitrix\Disk\Document\Vibeoffice\Configuration as VibeofficeConfiguration;
use Bitrix\Disk\Document\Vibeoffice\Feature;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignaturePolicyRepository;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

class AutoConnectAgent
{
	private const INTERVAL = 3600;
	private const DAILY_INTERVAL = 86400;
	private const REPORT_INTERVAL = 86400;
	private const MAX_ATTEMPTS = 24;

	public function __construct(
		private readonly ?ConnectionService $connection = null,
		private readonly ?ConfirmationService $confirmation = null,
		private readonly ?ConnectionGuard $guard = null,
	)
	{
	}

	public static function runAgent(): string
	{
		$agent = new self();
		try
		{
			$agent->run();
			if ($agent->isCloud() && (CloudAutoConnect::isShortRetryEnvironment(
				ServiceLocator::getInstance()->get(Environment::class)->getPortalEnvironment(),
			) || CloudAutoConnect::isNewPortalAt(time())))
			{
				AutoConnectSchedule::comeBackAt(CloudAutoConnectJournal::read(true)['nextAt'], time());
			}
		}
		catch (\Throwable) { /* Keep the hourly agent registered when local storage is unavailable. */ }
		return self::class . '::runAgent();';
	}

	/**
	 * Agents can run exclusively via cron, which may not process them on a box.
	 * Attempt the connection after sending the response, using the same journal, nextAt and lock.
	 */
	public static function scheduleOnDocumentOpen(): void
	{
		try
		{
			(new self())->scheduleIfDue(static fn (callable $job) => Application::getInstance()->addBackgroundJob($job));
		}
		catch (\Throwable)
		{
			// A scheduling error must not affect opening the document.
		}
	}

	public function scheduleIfDue(callable $schedule): bool
	{
		if (!$this->isDueOnDocumentOpen())
		{
			return false;
		}

		$schedule(function (): void {
			try
			{
				$this->run(documentOpen: true);
			}
			catch (\Throwable)
			{
				// A background attempt never affects the page.
			}
		});

		return true;
	}

	protected function isDueOnDocumentOpen(): bool
	{
		if ($this->isCloud())
		{
			return false;
		}

		return $this->isDue(AutoConnectJournal::read(), time(), documentOpen: true) && $this->mayConnectOnOpen();
	}

	/**
	 * Refusals known without the stored connection: an ineligible portal queues no background job. The stored
	 * registration and keys are read only by the attempt itself, which re-checks everything under the lock.
	 */
	private function mayConnectOnOpen(): bool
	{
		$open = $this->openSettings();

		return $open['box'] && !$open['customServerSelected'] && !$open['localOverride'] && !$open['switchedOff']
			&& CloudDocumentsSelection::allowsAutoConnect($open['viewer']) && !$this->hasClientServer();
	}

	/** @return array{box: bool, customServerSelected: bool, localOverride: bool, switchedOff: bool, viewer: array} */
	protected function openSettings(): array
	{
		$documents = new OnlyOffice\Configuration();

		return [
			'box' => ($this->guard ?? new ConnectionGuard())->checkBoxPortal()->isSuccess(),
			'customServerSelected' => DiskConfiguration::isCustomServerSaved(),
			'localOverride' => (new VibeofficeConfiguration())->hasLocalCredentialOverride()
				|| $documents->getLocalValues('server') !== null || $documents->getLocalValues('secret_key') !== null,
			'switchedOff' => Feature::isSwitchedOffOnPortal(),
			'viewer' => CloudDocumentsSelection::readCached(),
		];
	}

	public function run(bool $documentOpen = false): Result
	{
		if ($this->isCloud()) { return $this->cloud()->run(); }

		return ($this->guard ?? new ConnectionGuard())->withLock(function () use ($documentOpen): Result {
			$journal = AutoConnectJournal::read(fresh: true);
			if (!$this->isDue($journal, time(), $documentOpen)) { return new Result(); }
			// The pre-check of a document open misses some refusals: the next open waits an hour instead of queuing again.
			$refused = function () use ($documentOpen, &$journal): Result {
				if ($documentOpen)
				{
					// The open itself stays recorded: once the refusal is lifted, the hourly run still has the request.
					$state = $journal['state'] === 'idle' && !empty($journal['docsRequested']) ? 'waiting' : $journal['state'];
					AutoConnectJournal::save(array_replace($journal, [
						'state' => $state, 'nextAt' => time() + self::INTERVAL, 'lastAt' => time(),
					]));
				}

				return new Result();
			};
			$selection = $this->viewerSettings();
			$portalSwitch = Feature::getStoredPortalSwitch() ?? CloudDocumentsSelection::getLegacyVibeofficeSwitch();
			if (!CloudDocumentsSelection::allowsAutoConnect($selection) || $portalSwitch === false)
			{
				return $refused();
			}
			if ($documentOpen) { $journal['docsRequested'] = true; }
			try
			{
				$local = $this->localState();
				if (!$local['box'] || $local['customServerSelected'] || $local['localOverride'] || $this->hasClientServer())
				{
					return $refused();
				}
				$stored = $this->storedConnectionState();
				$hasRegistration = $local['hasStoredRegistration'];
				$managed = $stored['managed'];
				$knownDocs = !empty($local['hasRegistrationHint']);
				$missingBinding = $managed === null && trim((string)$stored['server']) === '' && trim((string)$stored['keyId']) === '';
				if (isset($journal['recoveryRegistration']) || ($missingBinding && (!$hasRegistration || isset($journal['registrationDomain']))))
				{
					if ($journal['state'] === 'done' && !$hasRegistration)
					{
						$journal['previouslyConnected'] = true;
					}
					$previouslyEnabled = $portalSwitch ?? (!empty($journal['previouslyConnected'])
						|| (new SignaturePolicyRepository())->getCurrent() !== null);
					if ($previouslyEnabled)
					{
						// Docs may be registered for a new origin. Recover only a host already confirmed by this client.
						$journal['recoveryRegistration'] ??= '';
					}
					elseif (($journal['recoveryRegistration'] ?? null) === '' && $missingBinding && $knownDocs)
					{
						// Older journals classified partial classic Docs credentials as a VibeOffice host.
						unset($journal['recoveryRegistration'], $journal['proxyIndex']);
					}
					elseif (isset($journal['recoveryRegistration']))
					{
						return $refused();
					}
				}
			}
			catch (\Throwable)
			{
				// A failed read cannot establish demand. Keep a real open for the next hourly attempt.
				if ($documentOpen)
				{
					$journal['state'] = 'waiting';
					if (($local['hasStoredRegistration'] ?? null) === false && !isset($journal['registrationDomain'])
						&& $this->validDomain($local['requestDomain'] ?? ''))
					{
						$journal['registrationDomain'] = $local['requestDomain'];
					}
				}
				// The attempt time moves too: an older administrator-fixable code must not let the next open retry at once.
				$journal['nextAt'] = time() + self::INTERVAL;
				$journal['lastAt'] = time();
				AutoConnectJournal::save($journal);

				return (new Result())->addError(new Error(
					'Cannot read the connection.', 'vibeoffice_connection_storage_unavailable',
				));
			}

			if (empty($journal['docsRequested']) && !isset($journal['recoveryRegistration']) && !$hasRegistration && $missingBinding && !$knownDocs
				&& $selection['service'] !== OnlyOffice\OnlyOfficeHandler::getCode())
			{
				return new Result();
			}
			$journal['nextAt'] = time() + self::INTERVAL;
			if ($hasRegistration && $stored['complete'] && ($managed['activated'] ?? false)
				&& ($managed['keyConfirmed'] ?? true) && empty($journal['confirmPending']))
			{
				// Cron and document opens share the hourly storage check on a healthy box. The time of this check
				// also stops document opens from retrying an older administrator-fixable code until the next hour.
				$journal['lastAt'] = time();
				AutoConnectJournal::save($journal);

				return new Result();
			}

			// Reserve the hour before the first request. A second queued open, or an interrupted job, sees the deadline;
			// the attempt time keeps an older administrator-fixable code from bypassing it.
			$journal['state'] = 'waiting';
			$journal['lastAt'] = time();
			$local['domain'] = $managed['domain'] ?? $journal['registrationDomain'] ?? null;
			$previous = $journal['recoveryRegistration'] ?? null;
			$lookup = $previous !== null || !$missingBinding;
			$proxyIndex = $journal['proxyIndex'] ?? 0;
			if (!$hasRegistration)
			{
				$domain = $local['domain'] ?? $local['requestDomain'];
				if (!is_string($domain) || !$this->validDomain($domain))
				{
					// Under cron an unregistered box may have no request host. A later Docs open supplies it.
					return $this->failure($journal, 'vibeoffice_platform_unavailable', false);
				}
				$journal['registrationDomain'] = $domain;
				if ($lookup) { $journal['proxyIndex'] = $proxyIndex + 1; }
				$local['domain'] = $domain;
				if ($stored['complete']) { $journal['confirmPending'] = true; }
			}
			AutoConnectJournal::save($journal);
			try
			{
				if (!$hasRegistration)
				{
					$verify = $lookup ? fn (array $candidate, bool $needsBinding = false): Result =>
						$this->verifyCandidate($candidate, $domain, $previous, $stored, $needsBinding) : null;
					$registered = $this->restoreRegistration($domain, $verify, $proxyIndex, $journal['docsSearch'] ?? []);
					unset($journal['docsSearch']);
					if (isset($registered->getData()['docsSearch']))
					{
						$journal['docsSearch'] = $registered->getData()['docsSearch'];
					}
					if (!$registered->isSuccess())
					{
						$code = $this->code($registered);
						$unverified = $verify !== null && $code === 'vibeoffice_restore_required';
						if ($unverified || (!$documentOpen && ($journal['recoveryRegistration'] ?? null) === ''))
						{
							// An unverified cron address can be corrected in the site settings before the next retry.
							unset($journal['registrationDomain']);
						}
						$searchPending = isset($journal['docsSearch']) && $code === 'vibeoffice_restore_required';
						return $this->failure($journal, $code, !$unverified && !$searchPending);
					}
					unset($journal['proxyIndex']);
					if (isset($journal['recoveryRegistration'], $registered->getData()['registrationIdentity']))
					{
						$journal['recoveryRegistration'] = $registered->getData()['registrationIdentity'];
						AutoConnectJournal::save($journal);
					}
				}
				$remote = $this->remoteState();
			}
			catch (\Throwable) { return $this->failure($journal, 'vibeoffice_platform_unavailable', false); }
			if (!$remote->isSuccess()) { return $this->failure($journal, $this->code($remote), false); }
			$data = $remote->getData();
			if (($data['pendingCredentials'] ?? null) !== null)
			{
				$journal['pendingSeenAt'] = time();
				AutoConnectJournal::save($journal);
				return new Result();
			}
			if (!$data['admitted'] || !$data['platformAvailable'])
			{
				$journal['lastAt'] = time();
				AutoConnectJournal::save($journal);
				return new Result();
			}
			$domain = $this->domain($local, $data);
			if (!$this->validDomain($domain))
			{
				return $this->failure($journal, 'domain_unavailable');
			}
			if (isset($data['domain']) && isset($local['domain'])
				&& $this->domain([], $data) !== $this->domain([], ['domain' => $local['domain']]))
			{
				return $this->failure($journal, 'vibeoffice_domain_confirmation_required');
			}
			if (isset($journal['recoveryRegistration']))
			{
				$previous = $journal['recoveryRegistration'];
				if (!$this->matchesRecoveryHost($data, $domain, $previous))
				{
					return $this->failure($journal, 'vibeoffice_restore_required', false);
				}
				if ($previous === '')
				{
					// Retrying an interrupted issue is safe only for the same verified Docs registration.
					$journal['recoveryRegistration'] = $data['registrationIdentity'];
					AutoConnectJournal::save($journal);
				}
			}
			try
			{
				if ($data['hostState'] === 'confirmed' && !$stored['complete'])
				{
					$verifiedBinding = null;
					if ($managed === null)
					{
						$policy = (new SignaturePolicyRepository())->getCurrent();
						if ($policy !== null)
						{
							$verified = $this->verifyHost($data, $domain, $journal['recoveryRegistration'] ?? null,
								$stored, $policy);
							if (!$verified->isSuccess()) { return $this->failure($journal, $this->code($verified)); }
							$verifiedBinding = $verified->getData();
						}
					}
					$restored = $this->restore($domain, true, $verifiedBinding);
					if (!$restored->isSuccess()) { return $this->failure($journal, $this->code($restored)); }
				}
				elseif (in_array($data['hostState'], ['none', 'issued'], true)
					&& !($stored['complete'] && !empty($journal['confirmPending'])))
				{
					$connected = $this->connect($domain);
					if (!$connected->isSuccess() && $this->code($connected) === 'vibeoffice_restore_required')
					{
						$connected = $this->restore($domain, !$stored['complete']);
					}
					if (!$connected->isSuccess()) { return $this->failure($journal, $this->code($connected)); }
				}
				// The key can already be confirmed locally when the end-to-end probe fails.
				if (empty($journal['confirmPending']))
				{
					$journal['confirmPending'] = true;
					AutoConnectJournal::save($journal);
				}
				$confirmed = $this->confirm($selection['service'] === BitrixHandler::getCode());
				if (!$confirmed->isSuccess()) { return $this->failure($journal, $this->code($confirmed)); }
				$probe = $confirmed->getData()['probe'] ?? [];
				if (($probe['ok'] ?? false) !== true || !($this->localState()['activated'] ?? false))
				{
					return $this->failure($journal, $probe['reason'] ?? 'probe_failed');
				}
			}
			catch (\Throwable) { return $this->failure($journal, 'vibeoffice_platform_unavailable'); }
			unset($journal['registrationDomain'], $journal['confirmPending'], $journal['recoveryRegistration'],
				$journal['proxyIndex'], $journal['docsSearch'], $journal['docsRequested']);
			$journal = array_replace($journal, ['state' => 'done', 'attempts' => min(24, $journal['attempts'] + 1),
				'lastCode' => '', 'lastAt' => time(), 'nextAt' => time() + self::INTERVAL]);
			$this->finish($journal, 'done');
			return new Result();
		});
	}

	private function validDomain(string $domain): bool
	{
		$parts = parse_url($domain);
		return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
			&& !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true)
			&& !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])
			&& in_array($parts['path'] ?? '', ['', '/'], true);
	}

	protected function isCloud(): bool
	{
		return ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal();
	}

	protected function cloud(): CloudAutoConnect
	{
		return new CloudAutoConnect();
	}

	private function stillSelected(bool $checkRegistration = false): bool
	{
		$journal = AutoConnectJournal::read(true);
		if ($journal['state'] === 'disabled' || !CloudDocumentsSelection::allowsAutoConnect($this->viewerSettings()))
		{
			return false;
		}
		$switch = Feature::getStoredPortalSwitch() ?? CloudDocumentsSelection::getLegacyVibeofficeSwitch();
		if (!isset($journal['recoveryRegistration']))
		{
			return $switch !== false;
		}
		if ($switch === false) { return false; }
		if ($switch === null && empty($journal['previouslyConnected']) && (new SignaturePolicyRepository())->getCurrent() === null)
		{
			// A partial Docs identity also establishes prior use when the old VibeOffice switch is gone.
			$hints = (new OnlyOffice\Configuration())->getStoredCloudRegistrationHints();
			if ($hints['clientId'] === null && !ConnectionService::isHttpsOrigin($hints['serverHost'] ?? ''))
			{
				return false;
			}
		}
		if ($checkRegistration && $journal['recoveryRegistration'] !== '')
		{
			$registration = (new OnlyOffice\Configuration())->getStoredCloudRegistrationData(true);
			return $registration !== null && self::registrationIdentity($registration) === $journal['recoveryRegistration'];
		}
		return true;
	}

	private static function registrationIdentity(array $registration): string
	{
		return hash('sha256', $registration['serverHost'] . "\0" . $registration['clientId']);
	}

	/**
	 * The agent runs under cron, where the request has neither the scheme nor the port of the portal. The address is
	 * taken from the managed connection, then from the documentproxy client registered by an administrator over
	 * HTTP(S), and only then from the request. An http:// client keeps the host only: its port is not the HTTPS one.
	 */
	private function domain(array $local, array $remote): string
	{
		if (is_string($local['domain'] ?? null) && $local['domain'] !== '') { return $local['domain']; }
		$registered = is_string($remote['domain'] ?? null) ? new Uri($remote['domain']) : null;
		if ($registered !== null && $registered->getHost() !== '' && in_array($registered->getScheme(), ['http', 'https'], true))
		{
			$port = $registered->getScheme() === 'https' && !in_array((int)$registered->getPort(), [0, 443], true)
				? ':' . (int)$registered->getPort() : '';
			return 'https://' . strtolower($registered->getHost()) . $port;
		}
		return $local['requestDomain'] ?? '';
	}

	public static function isFinalCode(string $code): bool
	{
		return in_array($code, ['vibeoffice_custom_server_selected', 'vibeoffice_host_change_requires_admin'], true);
	}

	public static function isAdminFixableCode(string $code): bool
	{
		return in_array($code, ['tariff_restriction', 'demo_restriction', 'vibeoffice_tariff_restriction',
			'vibeoffice_domain_confirmation_required', 'vibeoffice_http_not_allowed',
			'vibeoffice_protocol_unsupported', 'domain_changed', 'domain_unavailable'], true)
			|| str_starts_with($code, 'vibeoffice_domain_verification');
	}

	/** A done journal keeps the hourly check of the stored connection; failed and disabled wait for the administrator. */
	private function isDue(array $journal, int $now, bool $documentOpen): bool
	{
		if (in_array($journal['state'], ['disabled', 'failed'], true)
			|| ($journal['state'] === 'done' && ($journal['lastAt'] ?? 0) + self::INTERVAL > $now))
		{
			return false;
		}

		return $journal['nextAt'] === null || $journal['nextAt'] <= $now
			|| ($documentOpen && self::isAdminFixableCode($journal['lastCode'])
				&& $journal['lastAt'] !== null && $journal['lastAt'] <= $now - self::INTERVAL);
	}

	private function failure(array $journal, string $code, bool $counted = true): Result
	{
		if (!preg_match('/\A[a-z0-9_]{1,120}\z/D', $code)) { $code = 'vibeoffice_platform_unavailable'; }
		$final = self::isFinalCode($code);
		$adminFixable = self::isAdminFixableCode($code);
		$countAttempt = $final || $adminFixable || ($counted && $code !== 'vibeoffice_not_admitted');
		$attempts = $countAttempt ? min(self::MAX_ATTEMPTS, $journal['attempts'] + 1) : $journal['attempts'];
		$now = time();
		$journal = array_replace($journal, [
			'state' => $final ? 'failed' : 'waiting',
			'attempts' => $attempts,
			'lastCode' => $code,
			'lastAt' => $now,
			'nextAt' => $final ? null : $now + ($adminFixable ? self::DAILY_INTERVAL : self::INTERVAL),
		]);
		if ($final)
		{
			$this->finish($journal, 'failed');
		}
		else
		{
			AutoConnectJournal::save($journal);
			$reportedAt = $journal['reportedAt'];
			if (($adminFixable || ($countAttempt && $attempts >= self::MAX_ATTEMPTS))
				&& ($reportedAt === null || $now - $reportedAt >= self::REPORT_INTERVAL))
			{
				// The proxy shows the administrator stub only for a reported "failed".
				try
				{
					if ($this->report('failed', $code, $attempts)->isSuccess())
					{
						$journal['reportedAt'] = time();
						AutoConnectJournal::save($journal);
					}
				}
				catch (\Throwable) { /* Remote reporting does not change the outcome. */ }
			}
		}
		return (new Result())->addError(new Error('Automatic connection did not complete.', $code));
	}

	private function finish(array $journal, string $stage): void
	{
		// Persist terminal state before best-effort reporting; failed reports never start another connection.
		AutoConnectJournal::save($journal);
		try
		{
			if ($this->report($stage, $journal['lastCode'], $journal['attempts'])->isSuccess())
			{
				$journal['reportedAt'] = time();
				AutoConnectJournal::save($journal);
			}
		}
		catch (\Throwable) { /* Remote reporting does not change the terminal outcome. */ }
	}

	private function code(Result $result): string { return (string)($result->getErrors()[0]?->getCode() ?? 'vibeoffice_platform_unavailable'); }
	protected function storedConnectionState(): array
	{
		return ($this->connection ?? new ConnectionService())->getStoredConnectionState();
	}

	protected function localState(): array { return ($this->connection ?? new ConnectionService())->getState('agent'); }
	protected function hasClientServer(): bool { return Driver::getInstance()->getDocumentHandlersManager()->isClientServerSelected(); }

	private function matchesRecoveryHost(array $state, string $domain, string $previous, bool $knownKey = false): bool
	{
		$identity = $state['registrationIdentity'] ?? '';
		return $identity !== '' && !empty($state['keyId']) && $this->validDomain($state['domain'] ?? '')
			&& $this->domain([], $state) === $this->domain([], ['domain' => $domain])
			&& ($previous === '' || $previous === $identity)
			&& ($state['hostState'] === 'confirmed' || (($previous !== '' || $knownKey) && $state['hostState'] === 'issued'));
	}

	private function verifyCandidate(array $candidate, string $domain, ?string $previous, array $stored, bool $needsBinding): Result
	{
		$policy = (new SignaturePolicyRepository())->getCurrent();
		if ($needsBinding && empty($previous) && empty($stored['keyId']) && empty($stored['managed']['hostId']) && $policy === null)
		{
			return (new Result())->addError(new Error('The previous host could not be identified.', 'vibeoffice_restore_required'));
		}
		$remote = $this->requestRemoteState($candidate);
		if (!$remote->isSuccess()) { return $remote; }
		return $this->verifyHost($remote->getData(), $domain, $previous, $stored, $policy);
	}

	private function verifyHost(array $state, string $domain, ?string $previous, array $stored, ?array $policy): Result
	{
		$knownKey = trim((string)$stored['keyId']);
		$refused = (new Result())->addError(new Error('The previous host could not be verified.', 'vibeoffice_restore_required'));
		if (!$this->matchesRecoveryHost($state, $domain, $previous ?? '', $knownKey !== '')
			|| ($knownKey !== '' && $knownKey !== $state['keyId']))
		{
			return $refused;
		}
		$hostId = $stored['managed']['hostId'] ?? null;
		// Legacy platforms may not support signature status. A matching existing key identifies the client.
		if ($policy === null && ($hostId === null || $knownKey !== ''))
		{
			return new Result();
		}
		$signature = $this->requestSignatureStatus($state['registration'], $state['keyId']);
		if (!$signature->isSuccess()) { return $signature; }
		$status = $signature->getData()['webhookSignature'];
		if (($hostId !== null && $status['host_id'] !== $hostId)
			|| ($policy !== null && ($status['host_id'] !== $policy['HOST_ID']
				|| $status['platform_instance_id'] !== $policy['PLATFORM_ID'])))
		{
			return $refused;
		}
		return (new Result())->setData([
			'domain' => $domain, 'hostId' => $status['host_id'], 'platformId' => $status['platform_instance_id'],
			'keyId' => $state['keyId'], 'registrationIdentity' => $state['registrationIdentity'],
			'policyBindingId' => $policy['BINDING_ID'] ?? null,
		]);
	}

	protected function requestSignatureStatus(array $registration, string $keyId): Result
	{
		return (new RegistrationClient($registration['serverHost']))->webhookSignatureStatus($registration['clientId'], $keyId);
	}

	protected function restoreRegistration(string $domain, ?callable $verifyClient = null, int $proxyIndex = 0, array $docsSearch = []): Result
	{
		$stillSelected = function () use ($verifyClient): bool {
			if (!$this->stillSelected()) { return false; }
			if ($verifyClient !== null || $this->viewerSettings()['service'] === OnlyOffice\OnlyOfficeHandler::getCode()
				|| !empty(AutoConnectJournal::read(true)['docsRequested']))
			{
				return true;
			}
			return !empty($this->localState()['hasRegistrationHint']);
		};
		return ($this->connection ?? new ConnectionService())->restoreRegistration(
			$domain, $stillSelected, $verifyClient, $proxyIndex, $docsSearch,
		);
	}

	protected function connect(string $domain): Result
	{
		return ($this->connection ?? new ConnectionService())->connect('', LANGUAGE_ID, 'agent', $domain, fn (): bool => $this->stillSelected(true));
	}

	protected function restore(string $domain, bool $onlyIfIncomplete = true, ?array $verifiedBinding = null): Result
	{
		$connection = $this->connection ?? new ConnectionService();
		return $onlyIfIncomplete
			? $connection->restoreIfIncomplete($domain, fn (): bool => $this->stillSelected(true), $verifiedBinding)
			: $connection->restore('', LANGUAGE_ID, false, '', 'agent', $domain, fn (): bool => $this->stillSelected(true))
		;
	}
	protected function confirm(bool $keepViewer = false): Result
	{
		return ($this->confirmation ?? new ConfirmationService())->check('agent', $keepViewer);
	}

	/** The editor choice is saved without the connection lock: read it past the option cache of this process. */
	protected function viewerSettings(): array
	{
		return CloudDocumentsSelection::read();
	}

	protected function remoteState(): Result
	{
		$registration = (new OnlyOffice\Configuration())->getStoredCloudRegistrationData(true);
		if ($registration === null) { return (new Result())->addError(new Error('Registration is unavailable.', 'vibeoffice_platform_unavailable')); }
		return $this->requestRemoteState($registration);
	}

	protected function requestRemoteState(array $registration): Result
	{
		$result = (new RegistrationClient($registration['serverHost']))->connectionState($registration['clientId'], ModuleManager::getVersion('disk'));
		if ($result->isSuccess())
		{
			$data = $result->getData();
			$data['registrationIdentity'] = self::registrationIdentity($registration);
			$data['registration'] = ['serverHost' => $registration['serverHost'], 'clientId' => $registration['clientId']];
			$result->setData($data);
		}
		return $result;
	}

	protected function report(string $stage, string $code, int $attempts): Result
	{
		// Re-read after connect: an old http:// registration can have become a new https:// client.
		$registration = (new OnlyOffice\Configuration())->getStoredCloudRegistrationData(true);
		if ($registration === null) { return (new Result())->addError(new Error('Registration is unavailable.', 'vibeoffice_platform_unavailable')); }
		$reportCode = match ($code) {
			'tariff_restriction', 'demo_restriction' => 'vibeoffice_tariff_restriction',
			'storage_unavailable' => 'vibeoffice_platform_unavailable',
			default => $code,
		};
		return (new RegistrationClient($registration['serverHost']))->reportAutoconnect(
			$registration['clientId'], $stage, $reportCode, $attempts, ModuleManager::getVersion('disk'),
		);
	}
}
