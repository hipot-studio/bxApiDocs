<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Dictionary\OfficesOnboardingMark;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\OnboardingAdmission;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStage;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStageState;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\PortalStageStorage;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\ShownMarksSession;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\StageOneAudience;
use Bitrix\StaffTrack\Provider\OptionProvider;

class OfficesOnboardingProvider
{
	public const SHOWN_VALUE = 'Y';

	private const GENERAL_AHA_WINDOW = 30 * 86400;

	private OnboardingAdmission $admission;
	private StageOneAudience $audience;
	private OptionProvider $optionProvider;
	private ShownMarksSession $shownMarks;

	public function __construct(
		?OnboardingAdmission $admission = null,
		?StageOneAudience $audience = null,
		?OptionProvider $optionProvider = null,
		?ShownMarksSession $shownMarks = null,
	)
	{
		$this->admission = $admission ?? new OnboardingAdmission();
		$this->audience = $audience ?? new StageOneAudience($this->admission);
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
		$this->shownMarks = $shownMarks ?? new ShownMarksSession();
	}

	public function getFlags(int $userId): OfficesOnboardingFlags
	{
		if (!$this->admission->isPortalAdmitted() || !$this->admission->isUserAdmitted($userId))
		{
			return $this->noFlags();
		}

		$state = $this->readState();

		return match ($state->stage)
		{
			PortalStage::STAGE1 => $this->getStageOneFlags($userId, $state),
			PortalStage::STAGE2 => $this->getStageTwoFlags($userId, $state),
			PortalStage::NONE => $this->noFlags(),
		};
	}

	public function isGeneralAhaPagePossible(int $userId): bool
	{
		return $userId > 0
			&& $this->isGeneralAhaPossible($userId, $this->readState())
			&& $this->admission->isPortalAdmitted()
			&& $this->admission->isUserAdmitted($userId)
		;
	}

	public function isProfilePopupPossible(int $userId): bool
	{
		return $userId > 0
			&& $this->readState()->stage === PortalStage::STAGE2
			&& !$this->isMarkShown($userId, OfficesOnboardingMark::PROFILE_POPUP)
			&& $this->admission->isPortalAdmitted()
			&& $this->admission->isUserAdmitted($userId)
		;
	}

	protected function readState(): PortalStageState
	{
		return (new PortalStageStorage())->read();
	}

	protected function countOffices(): int
	{
		return (new OfficesCountProvider())->getCount();
	}

	protected function now(): int
	{
		return time();
	}

	private function getStageOneFlags(int $userId, PortalStageState $state): OfficesOnboardingFlags
	{
		$stage1Popup = !$this->isMarkShown($userId, OfficesOnboardingMark::STAGE1_POPUP)
			&& $this->countOffices() === 0
			&& $this->audience->isAddressee($userId)
		;

		return new OfficesOnboardingFlags(
			$stage1Popup,
			$state->firstOfficeAt === 0,
			false,
			false,
			false,
			false,
		);
	}

	private function getStageTwoFlags(int $userId, PortalStageState $state): OfficesOnboardingFlags
	{
		$stage1PopupShown = $this->isMarkShown($userId, OfficesOnboardingMark::STAGE1_POPUP);

		return new OfficesOnboardingFlags(
			false,
			false,
			$this->isGeneralAhaPossible($userId, $state),
			!$stage1PopupShown && !$this->isMarkShown($userId, OfficesOnboardingMark::MAP_HINT),
			!$stage1PopupShown && !$this->isMarkShown($userId, OfficesOnboardingMark::TAB_AHA),
			!$this->isMarkShown($userId, OfficesOnboardingMark::PROFILE_POPUP),
		);
	}

	private function isGeneralAhaPossible(int $userId, PortalStageState $state): bool
	{
		return $state->stage === PortalStage::STAGE2
			&& $this->now() - $state->stage2At <= self::GENERAL_AHA_WINDOW
			&& !$this->isMarkShown($userId, OfficesOnboardingMark::GENERAL_AHA)
			&& !$this->isShown($userId, Option::OFFICES_ONBOARDING_OFFICES_VISITED)
			&& !$this->isMarkShown($userId, OfficesOnboardingMark::STAGE1_POPUP)
		;
	}

	private function isMarkShown(int $userId, OfficesOnboardingMark $mark): bool
	{
		return $this->isShown($userId, $mark->toOption());
	}

	private function isShown(int $userId, Option $option): bool
	{
		if ($this->shownMarks->has($userId, $option))
		{
			return true;
		}

		if ($this->optionProvider->getOption($userId, $option)?->getValue() !== self::SHOWN_VALUE)
		{
			return false;
		}

		$this->shownMarks->remember($userId, $option);

		return true;
	}

	private function noFlags(): OfficesOnboardingFlags
	{
		return new OfficesOnboardingFlags(false, false, false, false, false, false);
	}
}
