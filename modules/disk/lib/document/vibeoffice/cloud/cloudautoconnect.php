<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

use Bitrix\Disk\Document\Vibeoffice\Box\ConnectionGuard;
use Bitrix\Disk\Document\Vibeoffice\Box\RegistrationClient;
use Bitrix\Disk\Document\Vibeoffice\Connection\DepartingConfirmations;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Disk\Public\Command\Vibeoffice\SwitchPlatformCommand;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;

class CloudAutoConnect
{
	public const SHORT_RETRY_ENVIRONMENTS = ['etalon', 'stage'];
	public const BUSY_RETRY_MIN = 300;
	public const BUSY_RETRY_MAX = 900;
	public const ADMISSION_RETRY_MIN = 3600;
	public const ADMISSION_RETRY_MAX = 7200;
	public const FIRST_RUN_SHORT_MAX = 3600;
	public const NEW_PORTAL_FIRST_DELAY = 120;
	public const NEW_PORTAL_QUICK_ATTEMPTS = 3;

	private readonly Environment $environment;
	private readonly CloudEligibility $eligibility;
	private readonly DocumentProxyAddress $address;
	private readonly ConnectionGuard $guard;
	private readonly \Closure $clock;
	private readonly \Closure $random;
	private readonly \Closure $createTime;

	public function __construct(
		?Environment $environment = null,
		?CloudEligibility $eligibility = null,
		?DocumentProxyAddress $address = null,
		?ConnectionGuard $guard = null,
		?\Closure $clock = null,
		?\Closure $random = null,
		?\Closure $createTime = null,
	)
	{
		$this->environment = $environment ?? ServiceLocator::getInstance()->get(Environment::class);
		$this->eligibility = $eligibility ?? new CloudEligibility($this->environment);
		$this->address = $address ?? new DocumentProxyAddress();
		$this->guard = $guard ?? new ConnectionGuard();
		$this->clock = $clock ?? static fn(): int => time();
		$this->random = $random ?? static fn(int $min, int $max): int => random_int($min, $max);
		$this->createTime = $createTime ?? static fn(): int => self::readCreateTime();
	}

	public function run(): Result
	{
		$now = ($this->clock)();
		// The agent may run in a long-lived process whose option cache predates an immediate attempt
		// requested by another hit: the retry time is read from the database, not from that cache.
		if (!$this->eligible(CloudAutoConnectJournal::read(true), $now))
		{
			return new Result();
		}

		return $this->guard->withLock(function () use ($now): Result {
			$journal = CloudAutoConnectJournal::read(true);
			if (!$this->eligible($journal, $now))
			{
				return new Result();
			}
			if ($journal['state'] === 'done')
			{
				$domain = strtolower('https://' . $this->environment->getDomain());
				if ($journal['domain'] === null)
				{
					$this->update($journal, ['domain' => $domain]);
				}
				if ($journal['domain'] !== $domain && $journal['mismatchReportedAt'] === null)
				{
					if ($journal['mismatchLoggedAt'] === null)
					{
						$this->logDomainMismatch();
						$this->update($journal, ['mismatchLoggedAt' => $now]);
					}

					return $this->deliverReport($journal, $now, true);
				}

				return $journal['reportedAt'] === null ? $this->deliverReport($journal, $now) : new Result();
			}
			// A portal created within the last day waits only briefly: its creation time is recorded before
			// the first run, whatever order the creation steps and updaters took, and its domain becomes
			// verifiable from outside a little after it is handed over.
			if ($journal['firstDelayAt'] === null && $journal['openRequestedAt'] === null
				&& !in_array($journal['state'], ['applying', 'registered'], true))
			{
				return $this->update($journal, [
					'firstDelayAt' => $now, 'state' => 'waiting', 'lastCode' => 'vibeoffice_first_run_delay',
					'nextAt' => $now + ($this->isNewPortal($now)
						? self::NEW_PORTAL_FIRST_DELAY
						: ($this->random)(0, $this->shortRetry() ? self::FIRST_RUN_SHORT_MAX : 86400)),
				]);
			}
			$host = $this->address->resolve($journal, $now);
			if ($host === null)
			{
				return $this->update($journal, [
					'state' => 'waiting', 'lastCode' => 'vibeoffice_documentproxy_unknown',
					'nextAt' => $now + ($this->shortRetry()
						? ($this->random)(self::ADMISSION_RETRY_MIN, self::ADMISSION_RETRY_MAX)
						: 86400),
				]);
			}

			$restoring = $journal['state'] === 'applying';
			if ($restoring && $this->hasOwnedCredentials($journal['keyId']))
			{
				$this->update($journal, ['state' => 'registered']);
			}
			if ($journal['state'] !== 'registered')
			{
				$domain = 'https://' . strtolower($this->environment->getDomain());
				try
				{
					$registration = $restoring ? $this->restore($host, $domain) : $this->connect($host, $domain);
					if (!$registration->isSuccess() && !$restoring
						&& $this->code($registration) === 'vibeoffice_restore_required')
					{
						$registration = $this->restore($host, $domain);
					}
				}
				catch (\Throwable)
				{
					return $this->failure($journal, 'vibeoffice_platform_unavailable', $now, $restoring);
				}
				if (!$registration->isSuccess())
				{
					return $this->failure($journal, $this->code($registration), $now, $restoring);
				}

				$data = $registration->getData();
				$vibeoffice = $data['vibeoffice'];
				$this->update($journal, [
					'state' => 'applying', 'keyId' => $vibeoffice['keyId'],
					'clientId' => $data['client']['clientId'], 'proxyHost' => $host, 'domain' => $domain,
				]);
				// An interruption here must leave the intent durable for the next run.
				$switched = $this->switchPlatform($vibeoffice);
				if (!$switched->isSuccess() && !$this->hasOwnedCredentials($vibeoffice['keyId']))
				{
					$this->update($journal, ['keyId' => null, 'state' => 'waiting']);
					return $this->failure($journal, $this->code($switched), $now);
				}
				$this->update($journal, ['state' => 'registered']);
			}

			try
			{
				$confirmed = $this->confirm($host, $journal['clientId'], $journal['keyId']);
			}
			catch (\Throwable)
			{
				return $this->failure($journal, 'vibeoffice_platform_unavailable', $now);
			}
			if (!$confirmed->isSuccess())
			{
				return $this->failure($journal, $this->code($confirmed), $now);
			}
			$probe = $confirmed->getData()['vibeoffice']['probe'] ?? [];
			if (($probe['ok'] ?? null) !== true)
			{
				return $this->failure($journal, $probe['reason'] ?? 'probe_failed', $now);
			}
			$this->update($journal, [
				'state' => 'done', 'lastCode' => '', 'nextAt' => null,
				'reportedAt' => null, 'reportAttempts' => 0,
			]);

			return $this->deliverReport($journal, $now);
		});
	}

	private function isNewPortal(int $now): bool
	{
		return self::createdWithinWindow(($this->createTime)(), $now);
	}

	/**
	 * Whether the portal was created within the last day, by the creation time in the database:
	 * such a portal is retried soon after its first failures on every environment.
	 */
	public static function isNewPortalAt(int $now): bool
	{
		return self::createdWithinWindow(self::readCreateTime(), $now);
	}

	private static function createdWithinWindow(int $created, int $now): bool
	{
		return $created > 0 && $now - $created <= NewPortalAutoConnect::WINDOW;
	}

	// The controller records the creation time seconds before the first run, and a long-lived agent process
	// may hold the main module options cached from before that: the value is read from the database.
	private static function readCreateTime(): int
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return (int)Application::getConnection()->queryScalar((new SqlExpression(
				'SELECT VALUE FROM b_option WHERE MODULE_ID = ?s AND NAME = ?s',
				'main',
				'~controller_date_create',
			))->compile());
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function eligible(array $journal, int $now): bool
	{
		return ($journal['nextAt'] === null || $journal['nextAt'] <= $now
				|| $this->staleUnknownAddressWait($journal, $now) || self::inactiveR7Wait($journal))
			&& $this->eligibility->isLocallyEligible($journal)
			&& $this->eligibility->isRequested($journal)
		;
	}

	// Earlier versions put a portal without recent R7 use off for a day at a time. Registration no longer
	// depends on R7 use, so such a wait is not kept on any environment.
	private static function inactiveR7Wait(array $journal): bool
	{
		return $journal['lastCode'] === 'vibeoffice_r7_inactive';
	}

	// Earlier versions waited a day after an unknown documentproxy address; etalon and stage now retry within hours,
	// so a longer wait left in the journal by such a version is not kept.
	private function staleUnknownAddressWait(array $journal, int $now): bool
	{
		return $journal['lastCode'] === 'vibeoffice_documentproxy_unknown'
			&& $journal['nextAt'] - $now > self::ADMISSION_RETRY_MAX
			&& $this->shortRetry()
		;
	}

	private function hasOwnedCredentials(?string $keyId): bool
	{
		$options = DepartingConfirmations::readPrimaryOptions();
		foreach (['server', 'key_id', 'api_secret', 'webhook_secret'] as $key)
		{
			if (empty($options['disk_vibeoffice_' . $key]))
			{
				return false;
			}
		}

		return $keyId !== null && $options['disk_vibeoffice_key_id'] === $keyId;
	}

	private function update(array &$journal, array $changes): Result
	{
		$cache = $journal['proxyCache'];
		$result = CloudAutoConnectJournal::update(static fn(array $fresh): array =>
			array_replace($fresh, ['proxyCache' => $cache], $changes), $this->guard);
		if ($result->isSuccess())
		{
			$journal = $result->getData()['journal'];
		}

		return $result;
	}

	private function failure(array $journal, string $code, int $now, bool $keepApplying = false): Result
	{
		if (preg_match('/\A[a-z0-9_]{1,120}\z/D', $code) !== 1)
		{
			$code = 'vibeoffice_platform_unavailable';
		}
		$admissionDisabled = in_array($code, [
			'vibeoffice_cloud_zone_disabled', 'vibeoffice_cloud_environment_disabled',
		], true);
		// Etalon and stage portals are a small set opened by an operator: a busy minute or a not yet opened
		// environment must not hold them back for hours. Production keeps the long delays until its opening.
		$shortRetry = $this->shortRetry();
		$busy = $shortRetry && $code === 'vibeoffice_retry_later';
		$attempts = $journal['attempts'] + ($admissionDisabled || $busy ? 0 : 1);
		// The first minutes of a new portal bring passing refusals (its domain is not reachable yet, the platform
		// is not ready to confirm fresh credentials): a few quick retries, then the backoff from its first hour.
		$newPortal = $this->isNewPortal($now);
		$quick = !$admissionDisabled && !$busy && $attempts <= self::NEW_PORTAL_QUICK_ATTEMPTS && $newPortal;
		$state = $keepApplying ? 'applying' : ($journal['state'] === 'registered' ? 'registered' : 'waiting');
		$delay = match (true)
		{
			$busy, $quick => ($this->random)(self::BUSY_RETRY_MIN, self::BUSY_RETRY_MAX),
			$admissionDisabled && $shortRetry => ($this->random)(self::ADMISSION_RETRY_MIN, self::ADMISSION_RETRY_MAX),
			$admissionDisabled => 86400,
			default => CloudBackoff::delay(
				$newPortal ? $attempts - self::NEW_PORTAL_QUICK_ATTEMPTS : $attempts, $this->random,
			),
		};
		$this->update($journal, [
			'state' => $state, 'lastCode' => $code, 'lastAt' => $now, 'attempts' => $attempts,
			'nextAt' => $now + $delay,
		]);

		return (new Result())->addError(new Error('Automatic cloud connection did not complete.', $code));
	}

	public static function isShortRetryEnvironment(string $portalEnvironment): bool
	{
		return in_array($portalEnvironment, self::SHORT_RETRY_ENVIRONMENTS, true);
	}

	private function shortRetry(): bool
	{
		return self::isShortRetryEnvironment($this->environment->getPortalEnvironment());
	}

	private function deliverReport(array $journal, int $now, bool $domainChanged = false): Result
	{
		try
		{
			$result = $this->report(
				$journal['proxyHost'], $journal['clientId'], 'done', $domainChanged ? 'domain_changed' : '',
				$journal['attempts'],
			);
			if ($result->isSuccess())
			{
				$changes = ['reportedAt' => $now, 'nextAt' => null];
				if ($domainChanged)
				{
					$changes['mismatchReportedAt'] = $now;
				}

				return $this->update($journal, $changes);
			}
		}
		catch (\Throwable)
		{
			// Reporting retries independently of the completed registration.
		}
		$attempts = $journal['reportAttempts'] + 1;

		return $this->update($journal, [
			'reportAttempts' => $attempts, 'nextAt' => $now + CloudBackoff::delay($attempts, $this->random),
		]);
	}

	private function code(Result $result): string
	{
		return (string)(($result->getErrors()[0] ?? null)?->getCode() ?? 'vibeoffice_platform_unavailable');
	}

	protected function logDomainMismatch(): void
	{
		LoggerProvider::get('disk.vibeoffice.maintenance')->warning('vibeoffice maintenance', [
			'operation' => 'cloud_autoconnect',
			'result' => 'error',
			'code' => 'cloud_domain_mismatch',
		]);
	}

	protected function connect(string $host, string $domain): Result
	{
		return (new RegistrationClient($host))->cloudConnect(defined('LANGUAGE_ID') ? LANGUAGE_ID : 'en', $domain);
	}

	protected function restore(string $host, string $domain): Result
	{
		return (new RegistrationClient($host))->cloudRestore(defined('LANGUAGE_ID') ? LANGUAGE_ID : 'en', $domain);
	}

	protected function confirm(string $host, string $clientId, string $keyId): Result
	{
		return (new RegistrationClient($host))->confirm($clientId, $keyId, 'agent');
	}

	protected function report(string $host, string $clientId, string $stage, string $code, int $attempts): Result
	{
		return (new RegistrationClient($host))->reportAutoconnect(
			$clientId, $stage, $code, $attempts, ModuleManager::getVersion('disk'),
		);
	}

	protected function switchPlatform(array $vibeoffice): Result
	{
		return (new SwitchPlatformCommand(
			$vibeoffice['server'], $vibeoffice['keyId'], $vibeoffice['apiSecret'], $vibeoffice['webhookSecret'],
		))->run();
	}
}
