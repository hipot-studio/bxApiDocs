<?php

namespace Bitrix\Im\V2\Application;

use Bitrix\Call\Recent;
use Bitrix\Im\V2\Anchor\DI\AnchorContainer;
use Bitrix\Im\V2\Application\Config\PreloadedEntities;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Entity\File\Param\Duration;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Folder\Eligibility\EligibleChatTypeDictionary;
use Bitrix\Im\V2\Folder\FolderLimits;
use Bitrix\Im\V2\Folder\FolderProvider;
use Bitrix\Im\V2\Integration\AI\CopilotNameResolver;
use Bitrix\Im\V2\Integration\AI\EngineManager;
use Bitrix\Im\V2\Integration\AI\GreetingProvider;
use Bitrix\Im\V2\Integration\AI\SuggestProvider;
use Bitrix\Im\V2\Integration\AI\Transcription\TranscribeManager;
use Bitrix\Im\V2\Link\Pin\PinLimits;
use Bitrix\Im\V2\Promotion\Internals\DeviceType;
use Bitrix\Im\V2\Promotion\Service\UIPromotionService;
use Bitrix\Im\V2\Reading\Counter\Entity\UserCounters;
use Bitrix\Im\V2\Reading\Counter\UserCountersCollector;
use Bitrix\ImOpenLines\V2\Status\Status;
use Bitrix\Im\V2\TariffLimit\Limit;
use Bitrix\Intranet\Portal;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Public\Provider\CheckInProvider;

class Config implements \JsonSerializable
{
	use ContextCustomer;

	private const NODE = '#bx-im-external-recent-list';
	private const RU_REGIONS = ['ru', 'by', 'kz', 'uz'];

	private Context $applicationContext;

	public function __construct(?Context $applicationContext = null)
	{
		$this->applicationContext = $applicationContext ?? Context::getCurrent();
	}

	public function jsonSerialize(): array
	{
		$countersCollection = $this->getCounters();
		$counters = $countersCollection->toRestFormat();
		$notificationCounter = $countersCollection->getNotificationCounter();
		$promoList = $this->getPromoList();

		return [
			'node' => self::NODE,
			'preloadedList' => $this->getPreloadedList(),
			'activeCalls' => $this->getActiveCalls(),
			'permissions' => $this->getPermissions(),
			'marketApps' => $this->getMarketApps(),
			'isCurrentUserAdmin' => $this->getCurrentUser()->isAdmin(),
			'loggerConfig' => $this->getLoggerConfig(),
			'counters' => $counters,
			'notificationCounter' => $notificationCounter,
			'settings' => $this->getSettings(),
			'promoList' => $promoList,
			'phoneSettings' => $this->getPhoneSettings(),
			'sessionTime' => $this->getSessionTime(),
			'featureOptions' => $this->getFeatureOptions(),
			'sessionStatusMap' => $this->getSessionStatusMap(),
			'tariffRestrictions' => $this->getTariffRestrictions(),
			'anchors' => $this->getAnchors(),
			'copilot' => $this->getCopilotData(),
			'preloadedEntities' => $this->getPreloadedEntities()->toRestFormat(),
			'serviceHealthUrl' => $this->getServiceHealthUrl(),
			'videoCallsTermsUrl' => $this->getVideoCallsTermsUrl(),
			'aiSettings' => $this->getAiSettings(),
			'folders' => $this->getFolders(),
			'voiceMessage' => $this->getVoiceMessageConfig(),
			'shouldShowCheckInPromo' => $this->shouldShowCheckInPromo($promoList),
			'pinLimits' => $this->getPinLimits(),
		];
	}

	public function getDesktopDownloadLink(): string
	{
		$region = Application::getInstance()->getLicense()->getRegion();

		return match ($region) {
			'ru' => 'https://www.bitrix24.ru/features/downloads/',
			'by' => 'https://www.bitrix24.by/apps/desktop.php',
			'kz' => 'https://www.bitrix24.kz/apps/desktop.php',
			'uz' => 'https://www.bitrix24.uz/apps/desktop.php',
			'uk' => 'https://www.bitrix24.uk/apps/desktop.php',
			'in' => 'https://www.bitrix24.in/apps/desktop.php',
			'eu' => 'https://www.bitrix24.eu/apps/desktop.php',
			'br' => 'https://www.bitrix24.com.br/apps/desktop.php',
			'la' => 'https://www.bitrix24.es/apps/desktop.php',
			'mx' => 'https://www.bitrix24.mx/apps/desktop.php',
			'co' => 'https://www.bitrix24.co/apps/desktop.php',
			'tr' => 'https://www.bitrix24.com.tr/apps/desktop.php',
			'fr' => 'https://www.bitrix24.fr/apps/desktop.php',
			'it' => 'https://www.bitrix24.it/apps/desktop.php',
			'pl' => 'https://www.bitrix24.pl/apps/desktop.php',
			'de' => 'https://www.bitrix24.de/apps/desktop.php',
			default => 'https://www.bitrix24.com/apps/desktop.php',
		};
	}

	public function getInternetCheckLink(): string
	{
		$region = Application::getInstance()->getLicense()->getRegion();

		return
			in_array($region, self::RU_REGIONS, true)
				? '//www.1c-bitrix.ru/200.ok'
				: '//www.bitrixsoft.com/200.ok'
			;
	}

	protected function getServiceHealthUrl(): string
	{
		$license = Application::getInstance()->getLicense();

		$baseUrl = $license->isCis()
			? 'https://status.bitrix24.ru/json_status.php?reg='
			: 'https://status.bitrix24.com/json_status.php?reg='
		;

		return $baseUrl . $license->getRegion();
	}

	protected function getVideoCallsTermsUrl(): string
	{
		$license = Application::getInstance()->getLicense();

		return match ($license->getRegion()) {
			'ru' => 'https://www.bitrix24.ru/about/terms_of_use_videocalls.php',
			'kz' => 'https://www.bitrix24.kz/about/terms_of_use_videocalls.php',
			'by' => 'https://www.bitrix24.by/about/terms-of-use-videocalls.php',
			default => $license->isCis()
				? 'https://www.bitrix24.kz/about/terms_of_use_videocalls.php'
				: 'https://www.bitrix24.com/terms/terms-of-use-videocalls.php',
		};
	}

	protected function getPreloadedList(): array
	{
		return \Bitrix\Im\Recent::getList($this->getContext()->getUserId(), [
			'SKIP_NOTIFICATION' => 'Y',
			'SKIP_OPENLINES' => 'Y',
			'JSON' => 'Y',
			'GET_ORIGINAL_TEXT' => 'Y',
			'SHORT_INFO' => 'Y',
			'WITH_COUNTERS' => 'N',
		]) ?: [];
	}

	protected function getActiveCalls(): array
	{
		if (!Loader::includeModule('call'))
		{
			return [];
		}

		return Recent::getActiveCalls();
	}

	protected function getPermissions(): array
	{
		$permissionManager = new \Bitrix\Im\V2\Permission(true);

		return [
			'byChatType' => $permissionManager->getByChatTypes(),
			'byUserType' => $permissionManager->getByUserTypes(),
			'actionGroups' => $permissionManager->getActionGroupDefinitions(),
			'actionGroupsDefaults' => $permissionManager->getDefaultPermissionForGroupActions()
		];
	}

	protected function getMarketApps(): array
	{
		return (new \Bitrix\Im\V2\Marketplace\Application())->toRestFormat();
	}

	protected function getCurrentUser(): User
	{
		return User::getCurrent();
	}

	protected function getLoggerConfig(): array
	{
		return \Bitrix\Im\Settings::getLoggerConfig();
	}

	protected function getCounters(): UserCounters
	{
		return ServiceLocator::getInstance()->get(UserCountersCollector::class)->get($this->getContext()->getUserId());
	}

	protected function getSettings(): array
	{
		$settings = (new \Bitrix\Im\V2\Settings\UserConfiguration($this->getContext()->getUserId()))->getGeneralSettings();
		$settings['notifications'] = (new \Bitrix\Im\V2\Settings\UserConfiguration($this->getContext()->getUserId()))->getNotifySettings();

		return $settings;
	}

	protected function getPromoList(): array
	{
		$promoService = ServiceLocator::getInstance()->get('Im.Services.Promotion');
		$promoType = $this->applicationContext->isDesktop() ? DeviceType::DESKTOP : DeviceType::BROWSER;

		return $promoService->getActive($promoType)->toRestFormat();
	}

	protected function getPhoneSettings(): array
	{
		return \CIMMessenger::getPhoneSettings();
	}

	protected function getSessionTime(): int
	{
		return (new \Bitrix\Im\V2\UpdateState())->getInterval() ?? 0;
	}

	protected function getFeatureOptions(): Features
	{
		return Features::get();
	}

	protected function getSessionStatusMap(): array
	{
		if (!\Bitrix\Main\Loader::includeModule('imopenlines'))
		{
			return [];
		}

		return Status::getMap();
	}

	protected function getTariffRestrictions(): array
	{
		return Limit::getInstance()->getRestrictions();
	}

	protected function getAnchors(): array
	{
		$anchorProvider = AnchorContainer::getInstance()
			->getAnchorProvider()
			->setContext($this->getContext());

		return $anchorProvider->getUserAnchors();
	}

	protected function getCopilotData(): array
	{
		return [
			'availableEngines' => (new EngineManager())->getAvailableEnginesForRest(),
			'botName' => CopilotNameResolver::getInstance()->getName(),
			'suggests' => SuggestProvider::getList(),
			'greetings' => GreetingProvider::getList(),
			'greetingWeekHolidays' => GreetingProvider::getWeekHolidays(),
			'agentName' => CopilotNameResolver::getInstance()->getLegacyAgentName(),
			'displayAgentName' => CopilotNameResolver::getInstance()->getAgentName(),
			'modelName' => CopilotNameResolver::getInstance()->getModelName(),
			'fileUploadPolicy' => CopilotChat::getFileUploadPolicyPublicData(),
		];
	}

	protected function getPreloadedEntities(): PreloadedEntities
	{
		return new PreloadedEntities();
	}

	protected function getAiSettings(): array
	{
		return [
			'maxTranscribableFileSize' => TranscribeManager::MAX_TRANSCRIBABLE_FILE_SIZE,
		];
	}

	/**
	 * Folder namespace of the web startup data. The limits are constants, while the allowed types
	 * are computed by {@see EligibleChatTypeDictionary} and differ from portal to portal; both are served
	 * regardless of the web folders flag, only the list hangs on it.
	 *
	 * @return array{list: array<int, array>, limits: array<string, int>, allowedTypes: string[]}
	 */
	protected function getFolders(): array
	{
		return [
			'list' => $this->getFolderList(),
			'limits' => $this->getFolderLimits(),
			'allowedTypes' => EligibleChatTypeDictionary::forWeb(),
		];
	}

	/**
	 * Preloaded folder list for web startup — same provider/order as im.v2.Folder.list (via FolderCache, no extra SQL).
	 *
	 * @return array<int, array>
	 */
	protected function getFolderList(): array
	{
		if (!Features::get()->isChatFoldersWebAvailable)
		{
			return [];
		}

		$userId = (int)$this->getCurrentUser()->getId();
		if ($userId <= 0)
		{
			return [];
		}

		$folderProvider = ServiceLocator::getInstance()->get(FolderProvider::class);

		return $folderProvider->getByUser($userId)->onlyAvailable($userId)->toRestFormat();
	}

	/**
	 * @return array{maxFolders: int, maxChatsPerFolder: int, maxTitleLength: int, maxPinnedChats: int}
	 */
	protected function getFolderLimits(): array
	{
		return [
			'maxFolders' => FolderLimits::MAX_FOLDERS_PER_USER,
			'maxChatsPerFolder' => FolderLimits::MAX_CHATS_PER_FOLDER,
			'maxTitleLength' => FolderLimits::MAX_TITLE_LENGTH,
			'maxPinnedChats' => FolderLimits::MAX_PINNED_CHATS,
		];
	}

	/**
	 * @return array{maxDurationSeconds: int, isServerConversionAvailable: bool}
	 */
	protected function getVoiceMessageConfig(): array
	{
		return [
			'maxDurationSeconds' => Duration::getMaxSeconds(),
			'isServerConversionAvailable' => Features::isVoiceMessageServerConversionAvailable(),
		];
	}

	/**
	 * Whether the one-time hint at the paperclip is still worth showing: the check-in is available, the
	 * hint has not been watched yet and the person has checked in before (BRIEF, R-11). This is not the
	 * history of check-ins on its own - the mobile HAS_CHECK_IN_HISTORY keeps that meaning (HISTORY-01).
	 *
	 * Asked once at startup instead of on every opened chat, and this runs on every page of the portal,
	 * so the gates stand in order of price: the promo list is the one already assembled above, and the
	 * history is read only while the answer can still change what the reader sees.
	 *
	 * @param array $promoList Result of getPromoList().
	 */
	protected function shouldShowCheckInPromo(array $promoList): bool
	{
		if (!$this->isCheckInAvailable())
		{
			return false;
		}

		if (!in_array(UIPromotionService::CHECK_IN_PROMO_ID, array_column($promoList, 'id'), true))
		{
			return false;
		}

		return $this->hasCheckInHistory();
	}

	protected function isCheckInAvailable(): bool
	{
		return Features::get()->isCheckInAvailable;
	}

	/**
	 * The check-in module stays optional: a portal without it - or with a version of it that predates
	 * the question - gets false.
	 */
	protected function hasCheckInHistory(): bool
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return false;
		}

		return method_exists(CheckInProvider::class, 'hasCheckIns')
			&& (new CheckInProvider())->hasCheckIns($this->getContext()->getUserId())
		;
	}

	/**
	 * @return array{maxPinsPerChat: int, maxPersonalPinsPerChat: int}
	 */
	protected function getPinLimits(): array
	{
		return PinLimits::getClientLimits();
	}

	public function getPortalSettingsUrl(): string
	{
		if (!Loader::includeModule('intranet'))
		{
			return '';
		}

		return Portal::getInstance()->getSettings()->getSettingsUrl();
	}
}
