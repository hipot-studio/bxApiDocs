<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Public\Provider\AiLimits;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsAvailability;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\AiLimitsReader;
use Bitrix\Vibecodeconnector\Internal\Service\AiLimits\ViewProjector;
use Bitrix\Vibecodeconnector\Public\Dto\AiLimits\AiLimitsView;

final class AiLimitsViewProvider
{
	public function __construct(private ?AiLimitsReader $reader = null)
	{
	}

	/** The caller supplies the authenticated actor, never an arbitrary request user id. */
	public function forCurrentUser(int $actorId, bool $refresh = false): AiLimitsView
	{
		return $this->load('personal', $actorId, $refresh);
	}

	/** Trusted server-side read. The caller must authorize the target; never expose a request user id directly. */
	public function forUser(int $userId): AiLimitsView
	{
		return $this->load('personal', $userId);
	}

	public function forCompany(int $actorId, bool $refresh = false): AiLimitsView
	{
		return $this->load('company', $actorId, $refresh);
	}

	private function load(string $scope, int $actorId, bool $refresh = false): AiLimitsView
	{
		if ($actorId <= 0 || !AiLimitsAvailability::isEnabled($scope, $actorId))
		{
			return new AiLimitsView($scope, 'unavailable');
		}

		try
		{
			$reader = $this->reader ??= ServiceLocator::getInstance()->get(AiLimitsReader::class);
			$snapshot = $scope === 'personal'
				? $reader->getUserSnapshot($actorId, $refresh)
				: ($refresh ? $reader->refreshPortalSnapshot() : $reader->getPortalSnapshot())
			;

			$fields = (new ViewProjector())->project($scope, $snapshot);
			$refreshStatus = $snapshot['refreshStatus'] ?? null;
			if ($refresh && in_array($refreshStatus, ['success', 'error'], true))
			{
				$fields['refreshStatus'] = $refreshStatus;
			}

			return AiLimitsView::fromProjection($fields);
		}
		catch (\Throwable)
		{
			return new AiLimitsView($scope, 'unavailable');
		}
	}
}
