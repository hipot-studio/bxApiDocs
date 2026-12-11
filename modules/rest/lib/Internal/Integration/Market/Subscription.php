<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Market;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\Market\Subscription\Trial;
use Bitrix\Rest\Internal\Entity\CurrentUser;
use Throwable;

class Subscription
{
	private bool $isModuleIncluded;

	public function __construct()
	{
		try
		{
			$this->isModuleIncluded = $this->includeMarketModule();
		}
		catch (Throwable)
		{
			$this->isModuleIncluded = false;
		}
	}

	public function activateDemo(): Result
	{
		$result = new Result();

		if (!$this->isDemoAvailable())
		{
			return $result->addError(
				new Error('Subscription is not available'),
			);
		}

		$res = $this->activateTrial();

		if (isset($res['error']))
		{
			$error = new Error(
				is_string($res['error']) ? $res['error'] : 'Unknown error',
				isset($res['error_code']) && (is_string($res['error_code']) || is_int($res['error_code']))
					? $res['error_code']
					: null,
			);

			return $result->addError($error);
		}

		if (($res['result'] ?? null) !== true)
		{
			return $result->addError(
				new Error('Trial activation did not succeed', 'TRIAL_ACTIVATION_FAILED'),
			);
		}

		return $result->setData($res);
	}

	private function isDemoAvailable(): bool
	{
		if (!$this->isTrialStateAvailable())
		{
			return false;
		}

		try
		{
			return $this->isDemoAllowedForCurrentUser();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	public function isTrialStateAvailable(): bool
	{
		if (!$this->isModuleIncluded)
		{
			return false;
		}

		try
		{
			return $this->isTrialAvailable();
		}
		catch (Throwable)
		{
			return false;
		}
	}

	protected function includeMarketModule(): bool
	{
		return Loader::includeModule('market');
	}

	protected function isTrialAvailable(): bool
	{
		return Trial::isAvailable();
	}

	protected function activateTrial(): array
	{
		return Trial::activate();
	}

	protected function isDemoAllowedForCurrentUser(): bool
	{
		$currentUserId = $this->getCurrentUserId();
		if ($currentUserId <= 0)
		{
			return false;
		}

		$externalAuthId = $this->getCurrentUserExternalAuthId($currentUserId);
		if ($externalAuthId === null || in_array($externalAuthId, UserTable::getExternalUserTypes(), true))
		{
			return false;
		}

		if ($this->isBitrix24Portal())
		{
			return $this->isIntranetUser();
		}

		return !$this->isExtranetInstalled() || $this->isLegacyIntranetUser();
	}

	protected function getCurrentUserId(): int
	{
		return (int)(CurrentUser::getInstance()->getId() ?? 0);
	}

	protected function getCurrentUserExternalAuthId(int $userId): ?string
	{
		$user = UserTable::query()
			->setSelect(['EXTERNAL_AUTH_ID'])
			->where('ID', $userId)
			->fetch()
		;

		return is_array($user) ? (string)($user['EXTERNAL_AUTH_ID'] ?? '') : null;
	}

	protected function isBitrix24Portal(): bool
	{
		return ModuleManager::isModuleInstalled('bitrix24');
	}

	protected function isExtranetInstalled(): bool
	{
		return ModuleManager::isModuleInstalled('extranet');
	}

	protected function isIntranetUser(): bool
	{
		return Loader::includeModule('intranet') && \Bitrix\Intranet\Util::isIntranetUser();
	}

	protected function isLegacyIntranetUser(): bool
	{
		return Loader::includeModule('extranet') && \CExtranet::IsIntranetUser();
	}
}
