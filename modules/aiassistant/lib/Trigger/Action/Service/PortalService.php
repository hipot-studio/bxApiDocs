<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Action\Service;

use Bitrix\AiAssistant\Trigger\Action\Repository\UserRepository;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Intranet\UI\LeftMenu\Preset\Manager;

class PortalService extends BaseService
{
	protected string $portalPresetCode;
	protected DateTime $portalStart;

	public function __construct(
		protected UserRepository $userRepository
	)
	{
	}

	public function getDatePortalStart(): ?DateTime
	{
		if (empty($this->portalStart))
		{
			$this->portalStart = $this->userRepository->getFirstRegister();
		}

		return $this->portalStart;
	}

	public function getPortalPresetCode(): string
	{
		if (!Loader::includeModule('intranet'))
		{
			return '';
		}

		if (!isset($this->portalPresetCode))
		{
			$this->portalPresetCode = Manager::getPreset()->getCode();
		}

		return $this->portalPresetCode;
	}

	public function isPortalStartedWithinLast(int $days): bool
	{
		$thresholdDate = (new \DateTimeImmutable())->sub(new \DateInterval("P{$days}D"));
		$portalStartDate = $this->getDatePortalStart();

		return $portalStartDate?->getTimestamp() > $thresholdDate->getTimestamp();
	}
}
