<?php

namespace Bitrix\Intranet\License;

use Bitrix\Main\Application;
use Bitrix\Main\License;
use Bitrix\Main\ModuleManager;

class ExpirationNotifier
{
	private bool $isCIS;
	private License $license;

	public function __construct()
	{
		$this->license = Application::getInstance()->getLicense();
		$this->isCIS = in_array($this->license->getRegion(), ['ru', 'by', 'kz']);
	}

	public function shouldNotifyAboutAlmostExpiration(?ExpirationDate $expiration = null): bool
	{
		$expiration ??= $this->createExpiration();

		return $expiration->isWithinDaysBefore(max($this->getNotifySchedule()));
	}

	public function getNotifySchedule(): array
	{
		if ($this->isEnterpriseLicense())
		{
			if ($this->isCIS)
			{
				return [1, 15, 30, 60];
			}

			return [1, 15, 30];
		}

		if ($this->isCIS)
		{
			return [1, 15, 30];
		}

		return [1, 15];
	}

	protected function createExpiration(): ExpirationDate
	{
		return new ExpirationDate($this->license->getExpireDate());
	}

	private function isEnterpriseLicense(): bool
	{
		return ModuleManager::isModuleInstalled('cluster');
	}
}