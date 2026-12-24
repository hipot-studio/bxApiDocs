<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Dictionary\DeliveriesOnboardingMark;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\DeliveriesUnavailableFilter;
use Bitrix\StaffTrack\Public\Command\Delivery\Onboarding\CloseWizard;
use Bitrix\StaffTrack\Public\Command\Delivery\Onboarding\MarkShown;

/**
 * The onboarding of the deliveries section: stafftrack.Delivery.Onboarding.*. The defaults of the base controller
 * (Authentication, Csrf) stay, the section filter is appended to them, and both actions are bound to POST.
 */
class Onboarding extends Controller
{
	public const BAD_ARGUMENT = 'STAFFTRACK_DELIVERY_ONBOARDING_BAD_ARGUMENT';

	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new DeliveriesUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * A mark that is already there is answered with `marked: false`, as a success: the client repeats the marks it
	 * has no answer for and takes either answer for a confirmation.
	 *
	 * @param string $mark {@see DeliveriesOnboardingMark}
	 * @return array{marked: bool}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function markShownAction(string $mark): ?array
	{
		$shownMark = DeliveriesOnboardingMark::tryFrom($mark);
		if ($shownMark === null)
		{
			$this->addError(new Error('Unknown mark', self::BAD_ARGUMENT));

			return null;
		}

		$result = (new MarkShown($this->userId))->execute($shownMark);

		return ['marked' => (bool)($result->getData()['marked'] ?? false)];
	}

	/**
	 * @return array{closed: bool}
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function closeWizardAction(): array
	{
		$result = (new CloseWizard($this->userId))->execute();

		return ['closed' => (bool)($result->getData()['closed'] ?? false)];
	}
}
