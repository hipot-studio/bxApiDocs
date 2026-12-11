<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Mobile\Internal\Dismiss\Command\DismissCommand;
use Bitrix\Mobile\Internal\Dismiss\Command\DismissCommandHandler;
use Bitrix\Mobile\Internal\Dismiss\Provider\DismissProvider;
use Bitrix\Mobile\Internal\Entity\Marketing\Banner\BannerDefinition;
use Bitrix\Mobile\Internal\Service\Marketing\Manifest\ManifestCatalog;
use Bitrix\Mobile\Internal\Service\Marketing\SelectionLog;

/**
 * What the handlers of the commands about one banner share: the banner is looked up in the catalog, since
 * a code the client sends is trusted only when a manifest declares it, and a refusal for the day closes the
 * dismissal code of the banner until the next day of the portal. Every dependency is taken when first
 * needed, so a command turned away early reads nothing.
 */
abstract class AbstractBannerCodeHandler
{
	private const CLOSE_ATTEMPTS = 3;

	private ?ManifestCatalog $catalog;
	private ?DismissProvider $dismissed;
	private ?DismissCommandHandler $dismiss;
	private ?BannerDay $day;
	private ?SelectionLog $log;

	public function __construct(
		?ManifestCatalog $catalog = null,
		?DismissProvider $dismissed = null,
		?DismissCommandHandler $dismiss = null,
		?BannerDay $day = null,
		?SelectionLog $log = null,
	)
	{
		$this->catalog = $catalog;
		$this->dismissed = $dismissed;
		$this->dismiss = $dismiss;
		$this->day = $day;
		$this->log = $log;
	}

	public function findBanner(string $code): ?BannerDefinition
	{
		return $this->getCatalog()->getBanner($code);
	}

	/**
	 * @return array{day: string, nextDayAt: int}
	 */
	public function getDayInfo(): array
	{
		return $this->getDay()->info();
	}

	/**
	 * Closes the dismissal code of the banner until the next day of the portal. A code closed for good is
	 * left as it is: a refusal for the day never shortens a refusal for good. The term is written
	 * only at the revision the list was read at, so a refusal for good written between the read and the write
	 * makes the write miss, and the list is read again.
	 *
	 * @throws SystemException when the closure is not written
	 */
	protected function closeUntilNextDay(int $userId, BannerDefinition $banner, DateTime $now): void
	{
		$code = $banner->getDismissCode();
		$until = $this->getDay()->nextDayAt($now);
		for ($attempt = 1; $attempt <= self::CLOSE_ATTEMPTS; $attempt++)
		{
			$state = $this->getDismissed()->getDismissedState($userId);
			if (in_array($code, $state['codes'], true) && !isset($state['until'][$code]))
			{
				return;
			}

			$result = (new DismissCommand(
				$userId,
				$code,
				$this->getDismiss(),
				until: $until,
				expectedRevision: $state['revision'],
			))->run();
			if ($result->isSuccess())
			{
				return;
			}

			if ($result->getErrorCollection()->getErrorByCode(DismissCommand::ERROR_REVISION_MISMATCH) === null)
			{
				throw new SystemException(implode('; ', $result->getErrorMessages()));
			}
		}

		throw new SystemException('The list of dismissed codes kept moving on while closing the banner code.');
	}

	protected function getDay(): BannerDay
	{
		return $this->day ??= new BannerDay();
	}

	protected function getLog(): SelectionLog
	{
		return $this->log ??= new SelectionLog();
	}

	protected function getCatalog(): ManifestCatalog
	{
		return $this->catalog ??= ManifestCatalog::fromConfiguration();
	}

	private function getDismissed(): DismissProvider
	{
		return $this->dismissed ??= ServiceLocator::getInstance()->get(DismissProvider::class);
	}

	private function getDismiss(): DismissCommandHandler
	{
		return $this->dismiss ??= ServiceLocator::getInstance()->get(DismissCommandHandler::class);
	}
}
