<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Service\AiLimits;

use Bitrix\Vibecodeconnector\Internal\Access\AiLimitsAccess;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsAvailability;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\ResetAvailability;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsView;
use Bitrix\Vibecodeconnector\Public\Provider\AiLimits\AiLimitsViewProvider;

class AiLimitsResetAvailabilityService
{
	public function __construct(
		private readonly AiLimitsAccess $access = new AiLimitsAccess(),
		private readonly AiLimitsViewProvider $viewProvider = new AiLimitsViewProvider(),
	)
	{
	}

	protected function isEmployee(int $userId): bool
	{
		return $this->access->isEligibleEmployee($userId);
	}

	protected function view(int $userId): AiLimitsView
	{
		return $this->viewProvider->forUser($userId);
	}

	/**
	 * Read-only API for trusted queues and scheduled jobs; userId comes from the owned server record.
	 * The caller authorizes access to that record. This method neither changes the session nor grants reset rights.
	 */
	public function canResetPersonal(int $userId): bool
	{
		try
		{
			if ($userId <= 0 || !AiLimitsAvailability::isEnabled('personal', $userId) || !$this->isEmployee($userId))
			{
				return false;
			}

			$view = $this->view($userId);

			return $view->scope === 'personal'
				&& (new ResetAvailability())->canReset($view->availability, $view->reset);
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
