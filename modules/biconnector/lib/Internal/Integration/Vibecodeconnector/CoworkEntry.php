<?php

namespace Bitrix\BIConnector\Internal\Integration\Vibecodeconnector;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Provider\VibecodeUrlProvider;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;

/**
 * Entry to Cowork for the presets of the AI agents section: whether the user can open it and where it opens.
 *
 * Cowork takes no starting prompt from other modules, so the section gives the user the prompt of a preset to paste.
 */
class CoworkEntry
{
	/** The module is not installed, or gives no address to open: the section shows no Cowork. */
	public const STATE_MISSING = 'missing';
	/** The module is installed, but Cowork is not connected on the portal or not allowed for the user. */
	public const STATE_DISCONNECTED = 'disconnected';
	public const STATE_READY = 'ready';

	private const LOGGER_ID = 'biconnector.aiagents.cowork_entry';

	/**
	 * @return array{state: string, url: string}
	 */
	public function resolve(int $userId): array
	{
		if ($userId <= 0 || !$this->hasModule())
		{
			return ['state' => self::STATE_MISSING, 'url' => ''];
		}

		// Without an address the section has nowhere to lead: Cowork stays hidden, but a failure is logged.
		try
		{
			$url = $this->getDashboardUrl($userId);
		}
		catch (\Throwable $throwable)
		{
			$this->log('BI AI agents: the address of Cowork was not read', $userId, $throwable);

			return ['state' => self::STATE_MISSING, 'url' => ''];
		}

		if ($url === '')
		{
			return ['state' => self::STATE_MISSING, 'url' => ''];
		}

		// A failed check of the access is not a missing module: the user is led to connect Cowork.
		try
		{
			$isReady = $this->isAvailableForUser($userId);
		}
		catch (\Throwable $throwable)
		{
			$this->log('BI AI agents: the access to Cowork was not checked', $userId, $throwable);
			$isReady = false;
		}

		return ['state' => $isReady ? self::STATE_READY : self::STATE_DISCONNECTED, 'url' => $url];
	}

	protected function hasModule(): bool
	{
		return Loader::includeModule('vibecodeconnector');
	}

	protected function getDashboardUrl(int $userId): string
	{
		return (new VibecodeUrlProvider())->getDashboardUrl($userId);
	}

	protected function isAvailableForUser(int $userId): bool
	{
		return (new AvailabilityService())->isAvailableForUser($userId);
	}

	protected function log(string $message, int $userId, \Throwable $throwable): void
	{
		try
		{
			(new LoggerFactory())
				->createDefault()
				?->warning($message, [
					'loggerId' => self::LOGGER_ID,
					'userId' => $userId,
					'exception' => $throwable,
				])
			;
		}
		catch (\Throwable)
		{
		}
	}
}
