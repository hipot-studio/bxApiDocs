<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Infrastructure\Controllers\CheckIn;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Dictionary\OfficesOnboardingMark;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\EnsureStarted;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\MarkOfficesVisited;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\MarkShown;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingFlags;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\Attribute\IntranetOnly;
use Bitrix\StaffTrackMobile\Infrastructure\Controllers\Base;
use Bitrix\StaffTrackMobile\Public\Providers\CheckIn\OfficesTabProvider;

final class OfficesOnboarding extends Base
{
	public const BAD_ARGUMENT = 'STAFFTRACK_OFFICES_ONBOARDING_BAD_ARGUMENT';

	private const SURFACE_PAGE = 'page';
	private const SURFACE_APP = 'app';
	private const SURFACE_OFFICES = 'offices';
	private const SURFACES = [self::SURFACE_PAGE, self::SURFACE_APP, self::SURFACE_OFFICES];

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.OfficesOnboarding.getState
	 * @return array<string, bool>|null
	 */
	#[CloseSession]
	#[IntranetOnly]
	public function getStateAction(string $surface = self::SURFACE_APP): ?array
	{
		if (!in_array($surface, self::SURFACES, true))
		{
			$this->addError(new Error('Unknown surface', self::BAD_ARGUMENT));

			return null;
		}

		if (!$this->isOfficesAvailable())
		{
			return (new OfficesOnboardingFlags(false, false, false, false, false, false))->toArray();
		}

		$userId = $this->getUserId();

		(new EnsureStarted())->execute();

		if ($surface === self::SURFACE_OFFICES)
		{
			(new MarkOfficesVisited())->execute($userId);
		}

		return (new OfficesOnboardingProvider())->getFlags($userId)->toArray();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.OfficesOnboarding.markShown
	 * @return array{marked: bool}|null
	 */
	#[CloseSession]
	#[IntranetOnly]
	public function markShownAction(string $mark): ?array
	{
		$shownMark = OfficesOnboardingMark::tryFrom($mark);
		if ($shownMark === null)
		{
			$this->addError(new Error('Unknown mark', self::BAD_ARGUMENT));

			return null;
		}

		if (!$this->isOfficesAvailable())
		{
			return ['marked' => false];
		}

		$result = (new MarkShown())->execute($this->getUserId(), $shownMark);

		return ['marked' => (bool)($result->getData()['marked'] ?? false)];
	}

	private function isOfficesAvailable(): bool
	{
		return $this->isOfficesAccessible() && (new OfficesTabProvider())->isAvailable();
	}

	private function isOfficesAccessible(): bool
	{
		$provider = new OfficesAvailabilityProvider();
		// @phpstan-ignore function.alreadyNarrowedType (an older stafftrack has no such method)
		if (!method_exists($provider, 'isAccessible'))
		{
			return $provider->isAvailable();
		}

		return $provider->isAccessible();
	}

	private function getUserId(): int
	{
		return (int)$this->getCurrentUser()?->getId();
	}
}
