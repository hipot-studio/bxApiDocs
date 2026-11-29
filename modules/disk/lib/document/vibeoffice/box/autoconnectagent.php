<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Box;

use Bitrix\Disk\Document\OnlyOffice;
use Bitrix\Disk\Document\Vibeoffice\Cloud\AutoConnectSchedule;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnect;
use Bitrix\Disk\Document\Vibeoffice\Cloud\CloudAutoConnectJournal;
use Bitrix\Disk\Document\Vibeoffice\Feature;
use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

class AutoConnectAgent
{
	private const INTERVAL = 3600;
	private const LONG_INTERVAL = 86400;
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

	public function run(): Result
	{
		if ($this->isCloud()) { return $this->cloud()->run(); }
		if (!$this->eligible($this->localState(), AutoConnectJournal::read())) { return new Result(); }
		return ($this->guard ?? new ConnectionGuard())->withLock(function (): Result {
			$local = $this->localState();
			$journal = AutoConnectJournal::read(fresh: true);
			if (!$this->eligible($local, $journal) || ($journal['nextAt'] ?? 0) > time()) { return new Result(); }
			// Before the registration starts, an unreachable or older documentproxy is not a connection attempt:
			// a box that got disk earlier than documentproxy keeps waiting instead of burning its attempts.
			try { $remote = $this->remoteState(); }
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
				$journal['state'] = 'waiting';
				$journal['lastAt'] = time();
				$journal['nextAt'] = time() + self::INTERVAL;
				AutoConnectJournal::save($journal);
				return new Result();
			}
			$domain = $this->domain($local, $data);
			$uri = new Uri($domain);
			if ($uri->getHost() === '' || in_array(strtolower($uri->getHost()), ['localhost', '127.0.0.1'], true)
				|| $uri->getScheme() !== 'https')
			{
				return $this->failure($journal, 'domain_unavailable');
			}
			try
			{
				if (in_array($data['hostState'], ['none', 'issued'], true))
				{
					$connected = $this->connect($domain);
					if (!$connected->isSuccess() && $this->code($connected) === 'vibeoffice_restore_required')
					{
						// The proxy already knows this box: recover it in the same run; the run still counts as one attempt.
						$connected = $this->restore($domain);
					}
					if (!$connected->isSuccess()) { return $this->failure($journal, $this->code($connected)); }
				}
				$confirmed = $this->confirm();
				if (!$confirmed->isSuccess()) { return $this->failure($journal, $this->code($confirmed)); }
				$probe = $confirmed->getData()['probe'] ?? [];
				if (($probe['ok'] ?? false) !== true || !($this->localState()['activated'] ?? false))
				{
					return $this->failure($journal, $probe['reason'] ?? 'probe_failed');
				}
			}
			catch (\Throwable) { return $this->failure($journal, 'vibeoffice_platform_unavailable'); }
			$journal = array_replace($journal, ['state' => 'done', 'attempts' => min(24, $journal['attempts'] + 1),
				'lastCode' => '', 'lastAt' => time(), 'nextAt' => null]);
			$this->finish($journal, 'done');
			return new Result();
		});
	}

	protected function isCloud(): bool
	{
		return ServiceLocator::getInstance()->get(Environment::class)->isCloudPortal();
	}

	protected function cloud(): CloudAutoConnect
	{
		return new CloudAutoConnect();
	}

	private function eligible(array $local, array $journal): bool
	{
		return CloudDocumentsSelection::isCloudDocuments($this->viewerSettings()) && ($local['box'] ?? false) && !($local['customServerSelected'] ?? true)
			&& !($local['localOverride'] ?? true) && ($local['hasStoredRegistration'] ?? false)
			&& !($local['activated'] ?? true) && !$this->hasClientServer()
			&& !in_array($journal['state'], ['done', 'failed', 'disabled'], true)
			// Switching VibeOffice off holds the connection lock too, so a journal reset that raced with it
			// cannot make the agent switch VibeOffice back on. A manual connection does not go through the agent.
			&& !$this->isSwitchedOffOnPortal();
	}

	protected function isSwitchedOffOnPortal(): bool
	{
		return Feature::isSwitchedOffOnPortal();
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

	public static function isPermanentCode(string $code): bool
	{
		return in_array($code, ['tariff_restriction', 'demo_restriction', 'vibeoffice_tariff_restriction',
			'vibeoffice_domain_confirmation_required', 'vibeoffice_http_not_allowed',
			'vibeoffice_protocol_unsupported', 'vibeoffice_custom_server_selected', 'domain_changed', 'domain_unavailable',
			'vibeoffice_host_change_requires_admin'], true)
			|| str_starts_with($code, 'vibeoffice_domain_verification');
	}

	private function failure(array $journal, string $code, bool $counted = true): Result
	{
		if (!preg_match('/\A[a-z0-9_]{1,120}\z/D', $code)) { $code = 'vibeoffice_platform_unavailable'; }
		$permanent = self::isPermanentCode($code);
		$waiting = $code === 'vibeoffice_not_admitted' || (!$counted && !$permanent);
		$attempts = $waiting ? $journal['attempts'] : min(self::MAX_ATTEMPTS, $journal['attempts'] + 1);
		// Temporary errors never fail the journal: hourly for MAX_ATTEMPTS counted attempts, daily afterwards.
		$journal = array_replace($journal, ['state' => !$waiting && $permanent ? 'failed' : 'waiting',
			'attempts' => $attempts, 'lastCode' => $code, 'lastAt' => time(),
			'nextAt' => time() + (!$waiting && $attempts >= self::MAX_ATTEMPTS ? self::LONG_INTERVAL : self::INTERVAL)]);
		if ($journal['state'] === 'failed') { $journal['nextAt'] = null; $this->finish($journal, 'failed'); }
		else
		{
			AutoConnectJournal::save($journal);
			if ($counted && !$waiting && $attempts >= self::MAX_ATTEMPTS)
			{
				// The journal stays "waiting", but the proxy shows the administrator stub only for a reported "failed":
				// tell it about a long-lasting temporary error after the hourly attempts are used up, then daily.
				try { $this->report('failed', $code, $attempts); }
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
	protected function localState(): array { return ($this->connection ?? new ConnectionService())->getState('agent'); }
	protected function hasClientServer(): bool { return Driver::getInstance()->getDocumentHandlersManager()->isClientServerSelected(); }
	protected function connect(string $domain): Result { return ($this->connection ?? new ConnectionService())->connect('', LANGUAGE_ID, 'agent', $domain); }
	protected function restore(string $domain): Result { return ($this->connection ?? new ConnectionService())->restore('', LANGUAGE_ID, false, '', 'agent', $domain); }
	protected function confirm(): Result { return ($this->confirmation ?? new ConfirmationService())->check('agent'); }

	/** The editor choice is saved without the connection lock: read it past the option cache of this process. */
	protected function viewerSettings(): array
	{
		return CloudDocumentsSelection::read();
	}

	protected function remoteState(): Result
	{
		$registration = (new OnlyOffice\Configuration())->getStoredCloudRegistrationData();
		if ($registration === null) { return (new Result())->addError(new Error('Registration is unavailable.', 'vibeoffice_platform_unavailable')); }
		return (new RegistrationClient($registration['serverHost']))->connectionState($registration['clientId'], ModuleManager::getVersion('disk'));
	}

	protected function report(string $stage, string $code, int $attempts): Result
	{
		// Re-read after connect: an old http:// registration can have become a new https:// client.
		$registration = (new OnlyOffice\Configuration())->getStoredCloudRegistrationData();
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
