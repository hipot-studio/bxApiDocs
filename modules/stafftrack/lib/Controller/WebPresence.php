<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\WebPresenceRejection;
use Bitrix\StaffTrack\Public\Command\Office\AcceptWebPresenceSignal;
use Bitrix\StaffTrack\Public\Command\Office\GrantWebPresenceConsent;
use Bitrix\StaffTrack\Public\Command\Office\PostponeWebPresenceConsent;
use Bitrix\StaffTrack\Public\Command\Office\RegisterAutoStartWindow;
use Bitrix\StaffTrack\Public\Command\Office\RevokeWebPresenceConsent;
use Bitrix\StaffTrack\Public\Command\Office\RunAutoStart;
use Bitrix\StaffTrack\Public\Provider\OfficeOnlyStartProvider;
use Bitrix\StaffTrack\Public\Provider\WebPresenceStateProvider;

class WebPresence extends Controller
{
	private int $userId;

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function getStateAction(): array
	{
		return $this->getState();
	}

	/** @return array{officeOnlyStart: bool} */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function getOfficeOnlyStartAction(): array
	{
		return [
			'officeOnlyStart' => $this->createOfficeOnlyStartProvider()->isEffective($this->userId),
		];
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function grantConsentAction(): ?array
	{
		$result = (new GrantWebPresenceConsent($this->userId))->execute();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getState();
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function revokeConsentAction(): ?array
	{
		$result = (new RevokeWebPresenceConsent($this->userId))->execute();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getState();
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function postponeAction(): ?array
	{
		$result = (new PostponeWebPresenceConsent($this->userId))->execute();

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getState();
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function signalAction(float $latitude, float $longitude, float $accuracy): array
	{
		$result = (new AcceptWebPresenceSignal($this->userId))
			->execute($latitude, $longitude, $accuracy, null, $this->getClientAddress())
		;

		return $this->getSignalAnswer($result->getData()['rejection'] ?? null);
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function networkSignalAction(): array
	{
		$result = (new AcceptWebPresenceSignal($this->userId))->executeByNetwork($this->getClientAddress());

		return $this->getSignalAnswer($result->getData()['rejection'] ?? null);
	}

	/**
	 * The place of the computer before the start of the day: the day can start in any qualifying office zone.
	 *
	 * @param string $windowStart Y for the check at the start of the window of the automatic start
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function autoStartAction(
		float $latitude,
		float $longitude,
		float $accuracy,
		string $windowStart = 'N',
	): array
	{
		$result = $this->createAutoStart($this->userId)
			->execute($latitude, $longitude, $accuracy, false, $windowStart === 'Y')
		;

		return $this->getAutoStartAnswer($result);
	}

	/**
	 * Whether the computer is in a qualifying office zone now, without a start: the limit of the checks is the one
	 * of the automatic start.
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function checkOfficeAction(float $latitude, float $longitude, float $accuracy): array
	{
		$result = $this->createAutoStart($this->userId)->execute($latitude, $longitude, $accuracy, true);

		return $this->getAutoStartAnswer($result);
	}

	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function registerAutoStartWindowAction(string $window, string $outcome, ?int $recordId = null): ?array
	{
		$result = (new RegisterAutoStartWindow($this->userId))->execute($window, $outcome, $recordId);

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getState();
	}

	protected function createOfficeOnlyStartProvider(): OfficeOnlyStartProvider
	{
		return new OfficeOnlyStartProvider();
	}

	protected function createAutoStart(int $userId): RunAutoStart
	{
		return new RunAutoStart($userId);
	}

	/**
	 * @return array{outcome: string, retryAfter: int, deferred: bool, recordId: ?int, startedAt: ?int, state: array}
	 */
	private function getAutoStartAnswer(Result $result): array
	{
		$data = $result->getData();

		return [
			'outcome' => (string)($data['outcome'] ?? RunAutoStart::OUTCOME_SKIPPED),
			'retryAfter' => (int)($data['retryAfter'] ?? 0),
			'deferred' => ($data['deferred'] ?? false) === true,
			'recordId' => isset($data['recordId']) ? (int)$data['recordId'] : null,
			'startedAt' => isset($data['startedAt']) ? (int)$data['startedAt'] : null,
			'state' => $this->getState(),
		];
	}

	private function getSignalAnswer(?WebPresenceRejection $rejection): array
	{
		return [
			...$this->getState(),
			'workDayClosed' => $rejection === WebPresenceRejection::OUTSIDE_WORK_DAY,
			'accuracyRejected' => $rejection === WebPresenceRejection::ACCURACY,
			'accepted' => WebPresenceRejection::isPlaceRecorded($rejection),
		];
	}

	private function getClientAddress(): string
	{
		return (string)$this->getRequest()->getRemoteAddress();
	}

	private function getState(): array
	{
		return (new WebPresenceStateProvider())->getState($this->userId)->toArray();
	}
}
