<?php

if (!defined("B_PROLOG_INCLUDED") || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Loader;
use Bitrix\Intranet\MainPage\Publisher;
use Bitrix\Intranet\MainPage;
use Bitrix\Intranet;
use Bitrix\Main\UI\Spotlight;
use Bitrix\Main\UserTable;
use Bitrix\Security\Mfa\Otp;
use Bitrix\Intranet\Settings\Widget\Requisite;
use Bitrix\Main\Engine\Response\AjaxJson;
use Bitrix\Bitrix24;
use Bitrix\Bitrix24\Public\Entity\Holding\AffiliateProfiledCollection;
use Bitrix\Intranet\Internal\Entity\SettingsWidget\HoldingWidgetState;

class IntranetSettingsWidgetComponent extends CBitrixComponent implements \Bitrix\Main\Engine\Contract\Controllerable
{
	//region Holding
	private bool $isBitrix24 = false;
	private bool $isHolding = false;
	private bool $isBound = false;
	private bool $canBeHolding = false;
	private bool $canBeAffiliate = false;
	private ?AffiliateProfiledCollection $affiliates = null;
	//endregion

	private bool $showWidget = false;

	private Intranet\CurrentUser $user;

	private bool $isRequisiteAvailable = false;

	private static array $cachedResult = [];
	private static int $number = 0;
	/** @var array<string, HoldingWidgetState> */
	private static array $cachedAffiliates = [];

	public function configureActions(): array
	{
		return [];
	}

	public function __construct($component = null)
	{
		parent::__construct($component);
		self::$number++;
	}

	protected function getUser(): Intranet\CurrentUser
	{
		$this->user ??= Intranet\CurrentUser::get();

		return $this->user;
	}

	protected function getOtpData(): array
	{
		$data = ['IS_ACTIVE' => 'N'];

		if (Loader::includeModule('security') && Otp::isOtpEnabled())
		{
			$data['IS_ACTIVE'] = Otp::isMandatoryUsing() ? 'Y' : 'N';

			if ($data['IS_ACTIVE'] === 'Y' && $this->isBitrix24)
			{
				$otpRights = Otp::getMandatoryRights();
				$adminGroup = 'G1';
				$employeeGroup = 'G' . \CBitrix24::getEmployeeGroupId();

				if (!in_array($adminGroup, $otpRights, true) || !in_array($employeeGroup, $otpRights, true))
				{
					$data['IS_ACTIVE'] = 'N';
				}
			}
		}

		return $data;
	}

	protected function getAffiliate(): ?Bitrix24\Holding\AffiliateProfiled
	{
		foreach ($this->affiliates ?? [] as $affiliate)
		{
			if ($affiliate->isCurrent())
			{
				return $affiliate;
			}
		}

		return null;
	}

	protected function getAffiliateData(): ?array
	{
		$affiliate = $this->getAffiliate();

		if ($affiliate === null)
		{
			return null;
		}

		return [
			'name' => $affiliate->getName(),
			'url' => $affiliate->getUrl(),
			'profileId' => $affiliate->getProfileId(),
			'profileName' => $affiliate->getProfileName(),
			'profilePhoto' => $affiliate->getProfilePhoto(),
			'profileTheme' => $affiliate->getProfileTheme(),
			'isHolding' => $affiliate->isHolding(),
		];
	}

	protected function canShowWidget(): bool
	{
		if ($this->getUser()->isAdmin())
		{
			return true;
		}

		return
			$this->isBitrix24
			&& $this->getUser()->getId() > 0
			&& !in_array($this->getUser()->getExternalAuthId(), UserTable::getExternalUserTypes(), true)
			&& (new Intranet\User($this->getUser()->getId()))->isIntranet()
		;
	}

	protected function getCurrentPortal(): object
	{
		return Bitrix24\Holding\CurrentPortal::getInstance();
	}

	protected function getAffiliateProfiledList(Intranet\CurrentUser $user): ?AffiliateProfiledCollection
	{
		return Bitrix24\Holding\AffiliateProfiled::getCollection($user);
	}

	protected function initAffiliates(bool $refreshList = true): void
	{
		$cacheKey = $this->getUser()->getId() . ':' . ($refreshList ? 'full' : 'light');
		if (!isset(self::$cachedAffiliates[$cacheKey]))
		{
			$affiliates = new AffiliateProfiledCollection();
			$isHolding = false;

			$currentPortal = $this->getCurrentPortal();
			$isBound = $currentPortal->isBound();

			if ($isBound)
			{
				$user = $this->getUser();
				$isHolding = $currentPortal->isHolding();

				foreach ($this->getAffiliateProfiledList($user) ?? [] as $affiliate)
				{
					if ($affiliate->isAvailable() || ($user->isAdmin() && ($isHolding || $affiliate->isHolding())))
					{
						$affiliates->add($affiliate);
					}
				}
			}
			elseif ($refreshList && $currentPortal->canBeBound())
			{
				$isHolding = $currentPortal->canBeHolding();
			}

			self::$cachedAffiliates[$cacheKey] = new HoldingWidgetState(
				$isHolding, $affiliates, $currentPortal->canBeHolding(), $currentPortal->canBeAffiliate(),
				$isBound,
			);
		}

		$state = self::$cachedAffiliates[$cacheKey];
		$this->isHolding = $state->isHolding;
		$this->isBound = $state->isBound;
		$this->affiliates = $state->affiliates;
		$this->canBeHolding = $state->canBeHolding;
		$this->canBeAffiliate = $state->canBeAffiliate;
	}

	public function getDataAction(): Bitrix\Main\Response
	{
		if (!$this->showWidget)
		{
			return AjaxJson::createDenied();
		}

		return AjaxJson::createSuccess([
			'theme' => Intranet\Integration\Templates\Bitrix24\ThemePicker::getInstance()->getCurrentTheme(),
			'otp' => $this->getOtpData(),
			'holding' => $this->arParams['HOLDING'],
		]);
	}

	public function getRequisitesAction(): Bitrix\Main\Response
	{
		if (Loader::includeModule('crm') && $this->getUser()->isAdmin())
		{
			return AjaxJson::createSuccess([
				'requisite' => Requisite::getInstance()->getRequisitesData(),
			]);
		}

		return AjaxJson::createDenied();
	}

	public function createRequisiteLandingAction(): Bitrix\Main\Response
	{
		if (Loader::includeModule('crm') && $this->getUser()->isAdmin())
		{
			if ($requisites = Requisite::getInstance()->getRequisites())
			{
				$requisites->connectLanding();

				return AjaxJson::createSuccess([
					'isConnected' => $requisites->isLandingConnected(),
					'isPublic' => $requisites->isLandingPublic(),
					'publicUrl' => $requisites->getLandingPublicUrl(),
					'editUrl' => $requisites->getLandingEditUrl(),
				]);
			}
		}

		return AjaxJson::createDenied();
	}

	public function getAdditionalArguments(): array
	{
		if (!$this->showWidget)
		{
			return [];
		}

		$result['SETTINGS_PATH'] = Intranet\Portal::getInstance()->getSettings()->getSettingsUrl();
		$result['IS_FREE_LICENSE'] = false;
		$result['MARKET_URL'] = Intranet\Binding\Marketplace::getMainDirectory();
		$result['THEME'] = Intranet\Integration\Templates\Bitrix24\ThemePicker::getInstance()->getCurrentTheme();
		$result['OTP'] = $this->getOtpData();
		$result['HOLDING'] = null;
		$result['MAIN_PAGE'] = [
			'isAvailable' => self::$cachedResult['IS_WIDGET_MENU_ITEM_SHOW'],
			'settingsPath' =>
				(new Intranet\Site\FirstPage\MainFirstPage())->getSettingsPath()
				. '&analyticContext=widget_settings_settings_mainpage'
			,
		];

		if ($this->isRequisiteAvailable)
		{
			$result['REQUISITE'] = Requisite::getInstance()->getRequisitesData();
		}

		if ($this->isBitrix24)
		{
			$this->initAffiliates();

			$result['IS_RENAMEABLE'] = Bitrix24\Domain::getCurrent()->isRenameable() && $this->getUser()->isAdmin();
			$result['IS_FREE_LICENSE'] = \CBitrix24::isFreeLicense();
			$result['HOLDING'] = [
				'isHolding' => $this->isHolding,
				'isBound' => $this->isBound,
				'affiliate' => $this->getAffiliateData(),
				'canBeHolding' => $this->canBeHolding,
				'canBeAffiliate' => $this->canBeAffiliate,
			];
		}

		return $result;
	}

	public function getWidgetComponentAction()
	{
		return new \Bitrix\Main\Engine\Response\Component(
			'bitrix:intranet.settings.widget',
			'.main'
		);
	}

	public function executeComponent(): void
	{
		if (empty(self::$cachedResult))
		{
			if (Loader::includeModule('bitrix24'))
			{
				$this->isBitrix24 = true;
				$this->initAffiliates(false);
			}

			if (Loader::includeModule('crm') && $this->getUser()->isAdmin())
			{
				$this->isRequisiteAvailable = true;
			}

			$this->showWidget = $this->canShowWidget();
			self::$cachedResult['SHOW_WIDGET'] = $this->showWidget;

			if ($this->showWidget)
			{
				self::$cachedResult['IS_ADMIN'] = $this->getUser()->isAdmin();
				self::$cachedResult['IS_REQUISITE'] = $this->isRequisiteAvailable;
				self::$cachedResult['IS_BITRIX24'] = $this->isBitrix24;
				self::$cachedResult['SPOTLIGHT'] = false;
				self::$cachedResult['SPOTLIGHT_AFTER_CREATE'] = false;
				$mainPageAccess = new MainPage\Access();
				self::$cachedResult['IS_WIDGET_MENU_ITEM_SHOW'] = $mainPageAccess->canViewAsAdmin();
				$spotlight = new Spotlight('intranet-main-page');
				$spotlightAfterFirstCreate = new Spotlight('intranet-main-page-after-create');

				if ($mainPageAccess->canEdit())
				{
					if ($spotlight->isAvailable())
					{
						self::$cachedResult['SPOTLIGHT'] = true;
					}
					$integration = Intranet\Integration\Landing\Vibe\MainPage::getInstance();
					if (
						isset($integration)
						&& $integration->getVibe()->isReady()
						&& $spotlightAfterFirstCreate->isAvailable()
						&& Loader::includeModule('landing')
						&& !((new Publisher)->isPublished())
					)
					{
						self::$cachedResult['SPOTLIGHT_AFTER_CREATE'] = true;
					}
				}
			}
		}

		$this->arResult = self::$cachedResult;
		$this->arResult['NUMBER'] = self::$number;

		if ($this->arResult['SHOW_WIDGET'])
		{
			$this->includeComponentTemplate();
		}
	}
}
