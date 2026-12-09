<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task;

use Bitrix\Tasks\Deadline\Entity\DeadlineUserOption;
use Bitrix\Tasks\Deadline\Internals\Repository\DeadlineUserOptionRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Entity\State\StateFlags;
use Bitrix\Tasks\V2\Internal\Entity\Task\State;
use Bitrix\Tasks\V2\Internal\Service\OptionDictionary;
use Bitrix\Tasks\V2\Internal\Service\State\StateFlagsService;
use Bitrix\Tasks\V2\Internal\Service\TariffService;

class StateService
{
	private const DEFAULT_MATCHES_WORK_TIME = true;

	public function __construct(
		private readonly DefaultDeadlineService $defaultDeadlineService,
		private readonly DeadlineUserOptionRepositoryInterface $deadlineUserOptionRepository,
		private readonly StateFlagsService $stateFlagsService,
		private readonly TariffService $tariffService,
	)
	{

	}

	public function set(State $state, int $userId): ?array
	{
		$deadlineUserOption = null;
		$savedMatchesWorkTime = $state->matchesWorkTime ?? $this->getSavedMatchesWorkTime($userId);

		$flags = new StateFlags(
			needsControl: $state->needsControl,
			// the option is rewritten whole, so the resolved mode goes out with every flag the request carries
			matchesWorkTime: $this->hasAnyFlag($state) ? $savedMatchesWorkTime : null,
			defaultRequireResult: $state->defaultRequireResult,
			allowsTimeTracking: $state->allowsTimeTracking,
		);

		$this->stateFlagsService->set($flags, OptionDictionary::StateFlags, $userId);

		if ($state->defaultDeadline !== null)
		{
			$state->defaultDeadline->userId = $userId;
			$state->defaultDeadline->matchWorkTime = $this->applyTariffRestriction($savedMatchesWorkTime);

			$deadlineUserOption = $this->defaultDeadlineService->set(
				$state->defaultDeadline,
				fn(int $savedUserId): DeadlineUserOption => $this->get($savedUserId)->defaultDeadline,
			);
		}

		return $deadlineUserOption;
	}

	public function get(int $userId): ?State
	{
		$deadlineUserOption = $this->deadlineUserOptionRepository->getByUserId($userId);
		$flags = $this->stateFlagsService->get(OptionDictionary::StateFlags, $userId);

		$savedMatchesWorkTime = $flags->matchesWorkTime ?? self::DEFAULT_MATCHES_WORK_TIME;
		$deadlineUserOption->matchWorkTime = $this->applyTariffRestriction($savedMatchesWorkTime);

		return State::mapFromArray([
			'defaultDeadline' => $deadlineUserOption,
			'userId' => $userId,
			'matchesWorkTime' => $savedMatchesWorkTime,
			'needsControl' => $flags->needsControl,
			'defaultRequireResult' => $flags->defaultRequireResult,
			'allowsTimeTracking' => $flags->allowsTimeTracking,
		]);
	}

	public function getMatchesWorkTime(int $userId): bool
	{
		return $this->applyTariffRestriction($this->getSavedMatchesWorkTime($userId));
	}

	private function getSavedMatchesWorkTime(int $userId): bool
	{
		$flags = $this->stateFlagsService->get(OptionDictionary::StateFlags, $userId);

		return $flags->matchesWorkTime ?? self::DEFAULT_MATCHES_WORK_TIME;
	}

	// The tariff gates the calculation, not the storage: a downgrade must not overwrite the saved choice.
	private function applyTariffRestriction(bool $matchesWorkTime): bool
	{
		return $matchesWorkTime && $this->tariffService->isEnabled($this->tariffService->getSkipWeekendsFeatureId());
	}

	private function hasAnyFlag(State $state): bool
	{
		return array_filter($state->getFlags(), static fn(?bool $flag): bool => $flag !== null) !== [];
	}
}
