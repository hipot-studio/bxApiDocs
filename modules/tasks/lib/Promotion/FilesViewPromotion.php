<?php

namespace Bitrix\Tasks\Promotion;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Tasks\Integration\Bitrix24\Portal;

class FilesViewPromotion extends AbstractPromotion
{
	public function getPromotionType(): PromotionType
	{
		return PromotionType::TASKS_FILES_VIEW;
	}

	public function shouldShow(int $userId): bool
	{
		if ($this->isViewed($userId) || $this->isNotSuitable($userId))
		{
			return false;
		}

		if (!$this->isIntranetInstalled() || !$this->isSuitableRegion())
		{
			return false;
		}

		$suitableTimestamp = $this->getMinimumSuitablePortalCreationDate()->getTimestamp();

		$portalCreationDate = $this->getPortalCreationDate();
		if ($portalCreationDate !== null && $portalCreationDate->getTimestamp() >= $suitableTimestamp)
		{
			return false;
		}

		$userDateRegister = $this->getUserDateRegister($userId);
		if ($userDateRegister !== null && $userDateRegister->getTimestamp() > $suitableTimestamp)
		{
			$this->markNotSuitable($userId);

			return false;
		}

		return true;
	}

	protected function getUserDateRegister(int $userId): ?DateTime
	{
		$row = UserTable::query()
			->setSelect(['DATE_REGISTER'])
			->where('ID', $userId)
			->fetch()
		;

		return $row ? $row['DATE_REGISTER'] : null;
	}

	private function getMinimumSuitablePortalCreationDate(): DateTime
	{
		return Loader::includeModule('bitrix24')
			? new DateTime('2026-06-23', 'Y-m-d')
			: new DateTime('2026-08-18', 'Y-m-d')
		;
	}

	protected function isSuitableRegion(): bool
	{
		$region = Application::getInstance()->getLicense()->getRegion();

		return $region !== 'cn';
	}

	protected function isIntranetInstalled(): bool
	{
		return Loader::includeModule('intranet');
	}

	protected function getPortalCreationDate(): ?DateTime
	{
		return (new Portal())->getCreationDateTime();
	}

	protected function isNotSuitable(int $userId): bool
	{
		$option = \CUserOptions::GetOption('tasks', $this->getNotSuitableOptionName(), false, $userId);

		return $option === true;
	}

	protected function markNotSuitable(int $userId): bool
	{
		return
			\CUserOptions::SetOption(
				'tasks',
				$this->getNotSuitableOptionName(),
				true,
				false,
				$userId
			);
	}

	protected function getNotSuitableOptionName(): string
	{
		return 'promo_' . $this->getPromotionType()->value . '_not_suitable';
	}
}
