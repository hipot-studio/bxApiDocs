<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

use Bitrix\Disk\Internal\Service\Environment;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;

/**
 * Registers a freshly created cloud portal in VibeOffice without the random first-run delay.
 *
 * Only a portal whose autoconnect journal is untouched is accepted, so existing portals
 * are not launched all at once when this code is rolled out.
 */
final class NewPortalAutoConnect
{
	public const WINDOW = 86400;

	private readonly Environment $environment;
	private readonly \Closure $createTime;
	private readonly \Closure $clock;
	private readonly \Closure $nobodyLoggedIn;

	public function __construct(
		?Environment $environment = null,
		?\Closure $createTime = null,
		?\Closure $clock = null,
		?\Closure $nobodyLoggedIn = null,
	)
	{
		$this->environment = $environment ?? ServiceLocator::getInstance()->get(Environment::class);
		$this->createTime = $createTime
			?? static fn(): int => Loader::includeModule('bitrix24') ? (int)\CBitrix24::getCreateTime() : 0;
		$this->clock = $clock ?? static fn(): int => time();
		$this->nobodyLoggedIn = $nobodyLoggedIn ?? static fn(): bool => UserTable::getList([
			'select' => ['ID'],
			'filter' => ['!=LAST_LOGIN' => null],
			'limit' => 1,
		])->fetch() === false;
	}

	public static function requestForNewPortal(): bool
	{
		try
		{
			return (new self())->request();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * Called by the cloud portal creation wizard: the portal is new by definition,
	 * and its creation time may not be recorded yet.
	 */
	public static function requestOnPortalCreation(): bool
	{
		try
		{
			return (new self())->requestOnCreation();
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function request(): bool
	{
		try
		{
			if (!$this->environment->isCloudPortal())
			{
				return false;
			}
			$now = ($this->clock)();
			$created = ($this->createTime)();
			if ($created <= 0)
			{
				// Updates installed while the portal is being created run before the controller records
				// the creation time; such a portal has no logins yet, unlike an old portal without the date.
				if (!($this->nobodyLoggedIn)())
				{
					return false;
				}
			}
			elseif ($now - $created > self::WINDOW)
			{
				return false;
			}

			return $this->requestIfUntouched($now);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function requestOnCreation(): bool
	{
		try
		{
			if (!$this->environment->isCloudPortal())
			{
				return false;
			}

			return $this->requestIfUntouched(($this->clock)());
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function requestIfUntouched(int $now): bool
	{
		$journal = CloudAutoConnectJournal::read(true);
		if (
			$journal['state'] !== 'idle'
			|| $journal['attempts'] !== 0
			|| $journal['firstDelayAt'] !== null
		)
		{
			return false;
		}
		if ($journal['openRequestedAt'] !== null)
		{
			// A repeated run completes the agent move if an earlier one stopped after the journal write.
			AutoConnectSchedule::runSoon($now);

			return true;
		}

		return CloudAutoConnectJournal::requestImmediateAttempt($now);
	}
}
