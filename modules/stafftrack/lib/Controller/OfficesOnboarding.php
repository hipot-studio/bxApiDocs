<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller;

use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\StaffTrack\Controller\Trait\IntranetUserTrait;
use Bitrix\StaffTrack\Dictionary\OfficesOnboardingMark;
use Bitrix\StaffTrack\Infrastructure\ActionFilters\OfficeUnavailableFilter;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\EnsureStarted;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\MarkOfficesVisited;
use Bitrix\StaffTrack\Public\Command\OfficesOnboarding\MarkShown;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;

class OfficesOnboarding extends Controller
{
	use IntranetUserTrait;

	public const BAD_ARGUMENT = 'STAFFTRACK_OFFICES_ONBOARDING_BAD_ARGUMENT';
	public const ACCESS_DENIED = 'STAFFTRACK_OFFICES_ONBOARDING_ACCESS_DENIED';

	private const SURFACE_PAGE = 'page';
	private const SURFACE_APP = 'app';
	private const SURFACE_OFFICES = 'offices';
	private const SURFACES = [self::SURFACE_PAGE, self::SURFACE_APP, self::SURFACE_OFFICES];

	private int $userId;

	protected function getDefaultPreFilters(): array
	{
		return [
			...parent::getDefaultPreFilters(),
			new OfficeUnavailableFilter(),
		];
	}

	protected function init(): void
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	/**
	 * @return array<string, bool>|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function getStateAction(string $surface = self::SURFACE_PAGE): ?array
	{
		if (!$this->isCallerIntranetUser())
		{
			return null;
		}

		if (!in_array($surface, self::SURFACES, true))
		{
			$this->addError(new Error('Unknown surface', self::BAD_ARGUMENT));

			return null;
		}

		(new EnsureStarted())->execute();

		if ($surface === self::SURFACE_OFFICES)
		{
			(new MarkOfficesVisited())->execute($this->userId);
		}

		return (new OfficesOnboardingProvider())->getFlags($this->userId)->toArray();
	}

	/**
	 * @return array{marked: bool}|null
	 */
	#[HttpMethod([ActionFilter\HttpMethod::METHOD_POST])]
	public function markShownAction(string $mark): ?array
	{
		if (!$this->isCallerIntranetUser())
		{
			return null;
		}

		$shownMark = OfficesOnboardingMark::tryFrom($mark);
		if ($shownMark === null)
		{
			$this->addError(new Error('Unknown mark', self::BAD_ARGUMENT));

			return null;
		}

		$result = (new MarkShown())->execute($this->userId, $shownMark);

		return ['marked' => (bool)($result->getData()['marked'] ?? false)];
	}

	private function isCallerIntranetUser(): bool
	{
		if ($this->isIntranetUser($this->userId))
		{
			return true;
		}

		$this->addError(new Error('Access denied', self::ACCESS_DENIED));

		return false;
	}
}
