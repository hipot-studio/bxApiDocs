<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Tasks\Feature\RegularTaskTypesFeature;
use Bitrix\Tasks\Integration\Bitrix24\Portal;
use Bitrix\Tasks\Promotion\FilesViewPromotion;
use Bitrix\Tasks\Promotion\TasksAi;
use Bitrix\Tasks\V2\Internal\Repository\UserOptionRepositoryInterface;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkFeature;
use Bitrix\Tasks\V2\Internal\Service\OptionDictionary;

class AhaMomentProvider
{
	/** @var array<int, int|null> */
	private array $registrationTimestamps = [];

	public function __construct(
		private readonly UserOptionRepositoryInterface $userOptionRepository,
	)
	{
	}

	public function get(int $userId): array
	{
		$ahaResponsibleMany = !$this->isShown($userId, OptionDictionary::AhaResponsibleMany);
		$ahaTaskSettingsShow = !$this->isShown($userId, OptionDictionary::AhaTaskSettingsMessage);
		$ahaAuditorsCompactShow = !$this->isShown($userId, OptionDictionary::AhaAuditorsInCompactForm);
		$ahaResultFromMessageShow = !$this->isShown($userId, OptionDictionary::AhaResultFromMessage);
		$ahaRequiredResultCreatorShow = !$this->isShown($userId, OptionDictionary::AhaRequiredResultCreator);
		$ahaRequiredResultResponsibleShow = !$this->isShown($userId, OptionDictionary::AhaRequiredResultResponsible);
		$ahaStartTimeTrackingShow = !$this->isShown($userId, OptionDictionary::AhaStartTimeTracking);
		// the option of the user is a static cache of the request, the age of the portal is a query of its own
		$ahaTaskChatShow = !$this->isShown($userId, OptionDictionary::AhaTaskChat)
			&& $this->isOldPortalUser($userId)
		;
		$ahaTasksAiPromoShow = (new TasksAi())->shouldShow($userId);
		$ahaRecurringRemindersWebShow = !$this->isShown($userId, OptionDictionary::AhaRecurringRemindersWeb);
		$ahaRegularTaskTypesShow = Feature::isEnabled(RegularTaskTypesFeature::class)
			&& !$this->isShown($userId, OptionDictionary::AhaRegularTaskTypes);
		$ahaFilesViewShow = (new FilesViewPromotion())->shouldShow($userId);

		return [
			OptionDictionary::AhaResponsibleMany->value => $ahaResponsibleMany,
			OptionDictionary::AhaTaskSettingsMessage->value => $ahaTaskSettingsShow,
			OptionDictionary::AhaAuditorsInCompactForm->value => $ahaAuditorsCompactShow,
			OptionDictionary::AhaResultFromMessage->value => $ahaResultFromMessageShow,
			OptionDictionary::AhaRequiredResultCreator->value => $ahaRequiredResultCreatorShow,
			OptionDictionary::AhaRequiredResultResponsible->value => $ahaRequiredResultResponsibleShow,
			OptionDictionary::AhaStartTimeTracking->value => $ahaStartTimeTrackingShow,
			OptionDictionary::AhaTaskChat->value => $ahaTaskChatShow,
			OptionDictionary::AhaTaskImportantMessages->value => false,
			OptionDictionary::AhaTasksAiPromo->value => $ahaTasksAiPromoShow,
			OptionDictionary::AhaRecurringRemindersWeb->value => $ahaRecurringRemindersWebShow,
			OptionDictionary::AhaRegularTaskTypes->value => $ahaRegularTaskTypesShow,
			OptionDictionary::AhaCheckListItemTask->value => $this->shouldShowCheckListItemTask($userId),
			OptionDictionary::AhaFilesView->value => $ahaFilesViewShow,
		];
	}

	/**
	 * The hint about tasks from checklist items goes to the users who were already on the portal when the feature
	 * was switched on there for the first time. That moment is the release for this portal, so no date is hardcoded
	 * and a portal that never had the feature on shows nothing.
	 */
	private function shouldShowCheckListItemTask(int $userId): bool
	{
		if (!TaskLinkFeature::isOn())
		{
			return false;
		}

		$enabledAt = TaskLinkFeature::getEnabledAtTimestamp();

		return $enabledAt !== null
			&& !$this->isShown($userId, OptionDictionary::AhaCheckListItemTask)
			&& $this->isRegisteredBefore($userId, $enabledAt)
		;
	}

	private function isShown(int $userId, OptionDictionary $optionDictionary): bool
	{
		return $this->userOptionRepository->isSet(
			optionDictionary: $optionDictionary,
			userId: $userId,
		);
	}

	private function isOldPortalUser(int $userId): bool
	{
		if (!Loader::includeModule('intranet'))
		{
			return false;
		}

		$portalCreateDate = $this->getPortalCreationDate();
		$suitablePortalCreationDate = Loader::includeModule('bitrix24')
			? new DateTime('2025-11-26', 'Y-m-d')
			: new DateTime('2026-01-21', 'Y-m-d');

		return ($portalCreateDate?->getTimestamp() <= $suitablePortalCreationDate->getTimestamp())
			&& $this->isRegisteredBefore($userId, $suitablePortalCreationDate->getTimestamp())
		;
	}

	protected function getPortalCreationDate(): ?DateTime
	{
		return (new Portal())->getCreationDateTime();
	}

	/**
	 * A user whose registration date is unknown counts as one who was already there.
	 */
	private function isRegisteredBefore(int $userId, int $timestamp): bool
	{
		$registeredAt = $this->getRegistrationTimestamp($userId);

		return $registeredAt === null || $registeredAt <= $timestamp;
	}

	private function getRegistrationTimestamp(int $userId): ?int
	{
		if (!array_key_exists($userId, $this->registrationTimestamps))
		{
			$row = UserTable::query()
				->setSelect(['DATE_REGISTER'])
				->where('ID', $userId)
				->fetch()
			;

			$dateRegister = is_array($row) ? $row['DATE_REGISTER'] : null;

			$this->registrationTimestamps[$userId] = $dateRegister instanceof DateTime
				? $dateRegister->getTimestamp()
				: null
			;
		}

		return $this->registrationTimestamps[$userId];
	}
}
