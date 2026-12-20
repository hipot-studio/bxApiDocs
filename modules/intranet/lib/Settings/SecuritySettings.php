<?php

namespace Bitrix\Intranet\Settings;

use Bitrix\Bitrix24\Feature;
use Bitrix\Bitrix24\IpAccess\Rights;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Internal\Enum\Otp\PromoteMode;
use Bitrix\Intranet\Internal\Integration\Security\OtpSettings;
use Bitrix\Intranet\Internal\Integration\Security\PersonalOtp;
use Bitrix\Intranet\Internal\Integration\Vibecodeconnector\PermissionSource as VibecodePermissionSource;
use Bitrix\Intranet\Internal\Repository\MandatoryOtpAuditRepository;
use Bitrix\Intranet\Internal\Service\Otp\MandatoryOtpPolicy;
use Bitrix\Intranet\Internal\Service\Otp\MandatoryPeriodProvider;
use Bitrix\Intranet\Internal\Service\Otp\MessengerConfirmationAvailabilityPolicy;
use Bitrix\Intranet\Internal\Service\Otp\MobilePush;
use Bitrix\Intranet\Internal\Service\Otp\OtpEmailFromService;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Intranet\Service\MobileAppSettings;
use Bitrix\Intranet\Settings\Controls\Section;
use Bitrix\Intranet\Settings\Controls\Selector;
use Bitrix\Intranet\Settings\Controls\Switcher;
use Bitrix\Intranet\Settings\Controls\Text;
use Bitrix\Intranet\Settings\Search\SearchEngine;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;
use Bitrix\Security;
use Bitrix\Intranet\Integration;

class SecuritySettings extends AbstractSettings
{
	public const TYPE = 'security';
	private const OTP_EMAIL_FROM_FIELD = 'SECURITY_OTP_EMAIL_FROM';
	private const OTP_EMAIL_FROM_VISIBILITY_OPTION = 'allow_show_change_2fa_email_send';

	private bool $isCloud;
	private array $deviceHistoryDays;
	private MobileAppSettings $mobileAppService;
	private OtpSettings $otpSettings;
	private ?User $user;
	private ?PersonalOtp $personalOtp;
	private Integration\Rest\AccessPolicy $integrationAccessPolicy;
	private VibecodePermissionSource $vibecodePermissionSource;
	private MandatoryOtpPolicy $mandatoryOtpPolicy;
	private MandatoryPeriodProvider $mandatoryPeriodProvider;
	private MandatoryOtpAuditRepository $mandatoryOtpAuditRepository;
	private UserRepository $userRepository;

	public function __construct(array $data = [])
	{
		parent::__construct($data);

		$this->isCloud = IsModuleInstalled('bitrix24');
		$this->deviceHistoryDays = [
			30 => '30',
			60 => '60',
			90 => '90',
			120 => '120',
			150 => '150',
			180 => '180',
		];

		if (!$this->isCloud)
		{
			$this->deviceHistoryDays[0] = Loc::getMessage('INTRANET_SETTINGS_SECURITY_UNLIMITED_DAYS');
		}
		$this->mobileAppService = ServiceLocator::getInstance()->get('intranet.option.mobile_app');
		$this->otpSettings = new OtpSettings();
		$this->userRepository = new UserRepository();
		$this->user = $this->userRepository->getUserById((int)CurrentUser::get()->getId());
		$this->personalOtp = ($this->user && $this->otpSettings->isAvailable()) ? new PersonalOtp($this->user) : null;
		$this->integrationAccessPolicy = new Integration\Rest\AccessPolicy();
		$this->vibecodePermissionSource = new VibecodePermissionSource();
		$this->mandatoryOtpPolicy = new MandatoryOtpPolicy();
		$this->mandatoryPeriodProvider = new MandatoryPeriodProvider($this->otpSettings);
		$this->mandatoryOtpAuditRepository = new MandatoryOtpAuditRepository();
	}

	public function validate(): ErrorCollection
	{
		$errors = new ErrorCollection();

		if (!Loader::includeModule('security'))
		{
			$errors->setError(new Error(Loc::getMessage('INTRANET_SETTINGS_SECURITY_MODULE_ERROR')));
		}

		if (
			array_key_exists('SECURITY_OTP_DAYS', $this->data)
			&& $this->mandatoryOtpPolicy->isMandatorySettingShownOnPortal()
			&& !$this->mandatoryPeriodProvider->isAllowedRawPeriod($this->data['SECURITY_OTP_DAYS'])
		)
		{
			$errors->setError(new Error(
				Loc::getMessage('INTRANET_SETTINGS_SECURITY_WRONG_OTP_DAYS_ERROR'),
				0,
				[
					'page' => $this->getType(),
					'field' => 'SECURITY_OTP_DAYS',
				]),
			);
		}

		if (
			$this->isOtpEmailFromSettingAvailable()
			&& array_key_exists(self::OTP_EMAIL_FROM_FIELD, $this->data)
			&& !$this->isOtpEmailFromValid($this->data[self::OTP_EMAIL_FROM_FIELD])
		)
		{
			$errors->setError(new Error(
				Loc::getMessage('INTRANET_SETTINGS_SECURITY_OTP_EMAIL_FROM_ERROR'),
				0,
				[
					'page' => $this->getType(),
					'field' => self::OTP_EMAIL_FROM_FIELD,
				],
			));
		}

		foreach ($this->data as $inputName => $ipStringList)
		{
			if (preg_match('/^SECURITY_IP_ACCESS_.+_IP$/', $inputName))
			{
				if ($ipStringList)
				{
					$ipList = explode(',', $ipStringList);

					foreach ($ipList as $ip)
					{
						$ip = trim($ip);

						if (mb_strpos($ip, '-') !== false)
						{
							$ipRange = explode('-', $ip);

							if (!filter_var($ipRange[0], FILTER_VALIDATE_IP) || !filter_var($ipRange[1], FILTER_VALIDATE_IP))
							{
								$errors->setError(new Error(
									Loc::getMessage('INTRANET_SETTINGS_SECURITY_WRONG_IP_ERROR'),
									0,
									[
										'page' => $this->getType(),
										'field' => $inputName,
									]),
								);

								break;
							}
						}
						else
						{
							if (!filter_var($ip, FILTER_VALIDATE_IP))
							{
								$errors->setError(new Error(
										Loc::getMessage('INTRANET_SETTINGS_SECURITY_WRONG_IP_ERROR'),
										0,
										[
											'page' => $this->getType(),
											'field' => $inputName,
										]),
								);

								break;
							}
						}
					}
				}
			}
		}

		return $errors;
	}

	public function save(): Result
	{
		$result = new Result();
		$ipAccessRightsResult = $this->saveIpAccessRights();
		if (!$ipAccessRightsResult->isSuccess())
		{
			foreach ($ipAccessRightsResult->getErrors() as $error)
			{
				$result->addError(new Error(
					$error->getMessage(),
					$error->getCode(),
					[
						'page' => $this->getType(),
						'field' => 'SECURITY_IP_ACCESS_1_IP',
					],
				));
			}
		}

		$this->saveIndependentSettings();

		return $result;
	}

	protected function saveIndependentSettings(): void
	{
		$this->saveOtpSettings();
		$this->saveDeviceHistorySettings();
		$this->saveDataLeakProtectionSettings();
		$this->saveRestIntegrationSettings();
		$this->saveVibecodePermissionSource();
	}

	public function get(): SettingsInterface
	{
		$data = [];

		$otpData = $this->getOtpSettings();

		if (!empty($otpData) && $this->personalOtp)
		{
			$mobilePushOtp = MobilePush::createByDefault();
			$data['SECURITY_PUSH_OTP_PROVIDER_DEFAULT'] = $mobilePushOtp->isDefault() || $this->personalOtp->isPushType();
			$data['SECURITY_OTP_ENABLED'] = $otpData['SECURITY_OTP_ENABLED'];
			$data['SECURITY_IS_USER_OTP_ACTIVE'] = $otpData['SECURITY_IS_USER_OTP_ACTIVE'];

			if (!$data['SECURITY_PUSH_OTP_PROVIDER_DEFAULT'])
			{
				$data['SEND_OTP_PUSH'] = Option::get('intranet', 'send_otp_push', 'N') === 'Y';
			}

			$data['SECURITY_OTP_PATH'] = $otpData['SECURITY_OTP_PATH'];
			if (!$mobilePushOtp->isDefault())
			{
				if ($mobilePushOtp->getPromoteMode()->isGreaterOrEqual(PromoteMode::Medium))
				{
					$data['SECURITY_OTP_NEED_PUSH_OTP_BANNER'] = true;
				}
				elseif ($mobilePushOtp->getPromoteMode() === PromoteMode::Low && (new OtpSettings())->isMandatoryUsing())
				{
					$data['SECURITY_OTP_NEED_PUSH_OTP_BANNER'] = $this->personalOtp->isPushType();
				}
			}
			$data['SECURITY_PUSH_OTP_PROVIDE_HIGH'] = $mobilePushOtp->getPromoteMode() === PromoteMode::High;

			if ($this->mandatoryOtpPolicy->isMandatorySettingShownOnPortal())
			{
				$data['SECURITY_OTP'] = $otpData['SECURITY_OTP'];
				$data['SECURITY_OTP_DAYS'] = [
					'CURRENT' => true,
					'ITEMS' => $this->mandatoryPeriodProvider->getList(),
				];

				if (!$data['SECURITY_OTP'])
				{
					$disabledBy = $this->getMandatoryOtpDisabledBy();

					if ($disabledBy !== null)
					{
						$data['SECURITY_OTP_DISABLED_BY'] = $disabledBy;
					}
				}
			}
		}

		$data['IS_BITRIX_24'] = $this->isCloud;
		$data['IP_ACCESS_RIGHTS_LABEL'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DEVISE_HISTORY_CLEANUP_DAYS');
		$data['IP_ACCESS_RIGHTS_ENABLED'] = ($data['IS_BITRIX_24'] && Feature::isFeatureEnabled('ip_access_rights'));

		if ($data['IP_ACCESS_RIGHTS_ENABLED'])
		{
			$data['IP_ACCESS_RIGHTS'] = $this->getIpAccessRights(Rights::getInstance());
		}

		$data['DEVICE_HISTORY_SETTINGS'] = $this->getDeviceHistorySettings();

		if (!$this->isCloud)
		{
			$data['EVENT_LOG'] = '/services/event_list.php';
		}
		elseif (
			\Bitrix\Main\Loader::includeModule('bitrix24')
			&& (\CBitrix24::IsLicensePaid() || \CBitrix24::IsNfrLicense() || \CBitrix24::IsDemoLicense())
		) {
			$data['EVENT_LOG'] = '/settings/configs/event_log.php';
		}

		if ($otpData['SECURITY_OTP_ENABLED'] ?? false)
		{
			$data['sectionOtp'] = new Section(
				'settings-security-section-otp',
				Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_OTP'),
				'ui-icon-set --o-key',
			);

			$data['fieldSecurityOtp'] = new Switcher(
				'settigns-security-field-otp',
				'SECURITY_OTP',
				Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_SECURITY_OTP_MSGVER_1'),
				$otpData['SECURITY_OTP'] ? 'Y' : 'N',
			);

			$data['fieldAllowSkipDeviceConnect'] = new Switcher(
				'settings-security-field-allow-skip-device-connect',
				'ALLOW_SKIP_DEVICE_CONNECT',
				Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_ALLOW_SKIP_DEVICE_CONNECT'),
				Option::get('intranet', 'allow_skip_device_connect', 'Y'),
			);

			$data['fieldMessengerConfirmation'] = new Switcher(
				'settings-security-field-messenger-confirmation',
				'SECURITY_MESSENGER_CONFIRMATION_ENABLED',
				Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_MESSENGER_CONFIRMATION'),
				(new MessengerConfirmationAvailabilityPolicy())->isEnabled() ? 'Y' : 'N',
			);

			$data['fieldAdminOtpBotNotifications'] = new Switcher(
				'settings-security-field-admin-otp-bot-notifications',
				'ADMIN_OTP_BOT_NOTIFICATIONS',
				Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_ADMIN_OTP_BOT_NOTIFICATIONS'),
				Option::get('intranet', 'admin_otp_bot_notifications', 'Y'),
			);

			if ($this->isOtpEmailFromSettingAvailable())
			{
				$data['fieldSecurityOtpEmailFrom'] = new Text(
					'settings-security-field-otp-email-from',
					self::OTP_EMAIL_FROM_FIELD,
					Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_SECURITY_OTP_EMAIL_FROM'),
					Option::get('intranet', OtpEmailFromService::OPTION_NAME, ''),
				);
			}
		}


		$data['sectionHistory'] = new Section(
			'settings-security-section-history',
			Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_DEVICES_HISTORY'),
			'ui-icon-set --o-clock-back',
			!(isset($otpData['SECURITY_OTP_ENABLED']) && $otpData['SECURITY_OTP_ENABLED']),
			$data['DEVICE_HISTORY_SETTINGS']->isEnable(),
			bannerCode: 'limit_office_login_history',
		);

		$data['sectionEventLog'] = new Section(
			'settings-security-section-event_log',
			Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_EVENT_LOG'),
			'ui-icon-set --o-task-list',
			false,
			isset($data['EVENT_LOG']),
			bannerCode: 'limit_office_login_log',
		);

		if ($this->isCloud)
		{
			$data['sectionAccessIp'] = new Section(
				'settings-security-section-access_ip',
				Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_ACCESS_IP'),
				'ui-icon-set --ip-address',
				false,
				$data['IP_ACCESS_RIGHTS_ENABLED'],
				bannerCode: 'limit_admin_ip',
			);
			$data['sectionBlackList'] = new Section(
				'settings-security-section-black_list',
				Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_BLACK_LIST'),
				'ui-icon-set --o-circle-cross',
				false,
				canCollapse: false,
			);
		}

		$data['sectionDataLeakProtection'] = new Section(
			'settings-security-section-data-leak-protection',
			Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_DATA_LEAK_PROTECTION'),
			'ui-icon-set --o-shield-checked',
			false,
		);

		if ($this->mobileAppService->isReady())
		{
			$data['switcherDisableCopy'] = new Switcher(
				id: 'settings-employee-field-allow_register',
				name: 'disable_copy_text',
				label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DISABLE_COPY_MSGVER_1'),
				value: $this->mobileAppService->isCopyTextDisabled() ? 'Y' : 'N',
				hints: [
					'on' => Loc::getMessage('INTRANET_SETTINGS_FIELD_HINT_DISABLE_COPY_MSGVER_1'),
				],
				helpDesk: 'redirect=detail&code=25559182',
			);

			$data['selectorDisableCopy'] = new Selector(
				id: 'settings-employee-field-allow_register_rights',
				name: 'disable_copy_text_rights[]',
				label: Loc::getMessage('INTRANET_SETTINGS_SECTION_SECURITY_DESCRIPTION_USER_SELECT'),
				items: $this->mobileAppService->getCopyTextRightsList(),
			);

			$data['switcherDisableScreenshot'] = new Switcher(
				id: 'settings-employee-field-allow_screenshot',
				name: 'disable_copy_screenshot',
				label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DISABLE_SCREENSHOT_MSGVER_1'),
				value: $this->mobileAppService->isTakeScreenshotDisabled() ? 'Y' : 'N',
				hints: [
					'on' => Loc::getMessage('INTRANET_SETTINGS_FIELD_HINT_DISABLE_SCREENSHOT_MSGVER_1'),
				],
				helpDesk: 'redirect=detail&code=25559182',
			);

			$data['selectorDisableScreenshot'] = new Selector(
				id: 'settings-employee-field-allow_rights',
				name: 'disable_copy_screenshot_rights[]',
				label: Loc::getMessage('INTRANET_SETTINGS_SECTION_SECURITY_DESCRIPTION_USER_SELECT'),
				items: $this->mobileAppService->getTakeScreenshotRightsList(),
			);
		}

		if (ModuleManager::isModuleInstalled('im'))
		{
			if (Option::get('im', 'auto_delete_messages_activated', 'N') === 'Y')
			{
				$data['isAutoDeleteMessagesEnabled'] = new Switcher(
					id: 'settings-communication-field-isAutoDeleteMessagesEnabled',
					name: 'isAutoDeleteMessagesEnabled',
					label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_ALLOW_AUTO_DELETE_TO_BE_ENABLED'),
					value: Option::get('im', 'isAutoDeleteMessagesEnabled', 'Y'),
					hints: [
						'on' => Loc::getMessage('INTRANET_SETTINGS_FIELD_HINT_ALLOW_AUTO_DELETE_TO_BE_ENABLED'),
					],
					helpDesk: 'redirect=detail&code=24402288',
				);
			}
		}

		if ($this->integrationAccessPolicy->isIncomingWebhookAccessPolicyEnabled())
		{
			$data['sectionRestIntegration'] = new Section(
				'settings-security-section-rest-integration',
				Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_REST_INTEGRATION'),
				'ui-icon-set --apps',
				false,
			);

			$accessCodes = $this->integrationAccessPolicy->getIncomingWebhookCreatorGroupList();

			$data['selectorIncomingWebhookCreateOwn'] = new Selector(
				id: 'settings-security-field-incoming-webhook-create-own',
				name: 'rest_incoming_webhook_create_own_rights[]',
				label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_CREATE_ACCESS_INHOOK'),
				items: $accessCodes,
			);

			if ($this->integrationAccessPolicy->isLocalAppAccessPolicyEnabled())
			{
				$data['selectorLocalAppCreate'] = new Selector(
					id: 'settings-security-field-local-app-create',
					name: 'rest_local_app_create_rights[]',
					label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_LOCAL_APP_CREATE_MSGVER_1'),
					items: $this->integrationAccessPolicy->getLocalAppCreatorGroupList(),
				);

				$data['selectorPersonalAppCreate'] = new Selector(
					id: 'settings-security-field-personal-app-create',
					name: 'rest_personal_app_create_rights[]',
					label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_PERSONAL_APP_CREATE_MSGVER_1'),
					items: $this->integrationAccessPolicy->getPersonalAppCreatorGroupList(),
				);
			}
		}

		if ($this->vibecodePermissionSource->isAvailable())
		{
			$data['sectionVibecodePermissionSource'] = new Section(
				'settings-security-section-vibecode-permission-source',
				Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_VIBECODE_PERMISSION_SOURCE'),
				'ui-icon-set --apps',
				false,
			);

			$data['switcherVibecodePermissionSource'] = new Switcher(
				id: 'settings-security-field-vibecode-permission-source',
				name: 'vibecode_permission_source',
				label: Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_VIBECODE_PERMISSION_SOURCE'),
				value: $this->vibecodePermissionSource->isVibecodeSource() ? 'Y' : 'N',
				hints: [
					'on' => Loc::getMessage('INTRANET_SETTINGS_FIELD_HINT_VIBECODE_PERMISSION_SOURCE'),
				],
			);
		}

		return new static($data);
	}

	private function getOtpSettings(): array
	{
		$result = [];

		if (!Loader::includeModule('security') || !$this->user || !$this->personalOtp)
		{
			return $result;
		}

		$result['SECURITY_MODULE'] = true;
		$result['SECURITY_OTP_ENABLED'] = $this->otpSettings->isEnabled();
		$result['SECURITY_IS_USER_OTP_ACTIVE'] = $this->personalOtp->isActivated();
		$result['SECURITY_OTP_DAYS'] = $this->otpSettings->getSkipMandatoryDays();
		$result['SECURITY_OTP'] = $this->otpSettings->isMandatoryUsing();
		$result['SECURITY_OTP_PATH'] = SITE_DIR . 'company/personal/user/' . $this->user->getId() . '/common_security/?page=otpConnected';
		$result['SECURITY_OTP_DEFAULT_TYPE'] = $this->otpSettings->getDefaultType();

		return $result;
	}

	/**
	 * @return array{USER_NAME: string, DATE: string}|null
	 */
	private function getMandatoryOtpDisabledBy(): ?array
	{
		$record = $this->mandatoryOtpAuditRepository->getLastDisabling();

		if ($record === null)
		{
			return null;
		}

		$user = $this->userRepository->getUserById($record['userId']);

		return [
			'USER_NAME' => $user?->getFormattedName(useLogin: true, useHtmlSpec: false) ?? '',
			'DATE' => ConvertTimeStamp($record['timestamp'], 'FULL'),
		];
	}

	private function getDeviceHistorySettings(): Selector
	{
		$deviseHistoryDaysEnabled = (
			!$this->isCloud
			|| Feature::isFeatureEnabled('user_login_history')
		);

		$deviseHistoryDaysCurrent = $deviseHistoryDaysEnabled ? (int)Option::get('main', 'device_history_cleanup_days', 180) : 180;

		$deviseHistoryDaysValues = [];

		foreach ($this->deviceHistoryDays as $value => $name)
		{
			$deviseHistoryDaysValues[] = [
				'value' => $value,
				'name' => $name,
				'selected' => $value === $deviseHistoryDaysCurrent,
			];
		}

		return new Selector(
			'settings-security-field-history_cleanup_days',
			'DEVICE_HISTORY_CLEANUP_DAYS',
			Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DEVISE_HISTORY_CLEANUP_DAYS'),
			$deviseHistoryDaysValues,
			$deviseHistoryDaysCurrent,
			isEnable: $deviseHistoryDaysEnabled,
		);
	}

	protected function saveDeviceHistorySettings(): void
	{
		global $USER;

		if ($USER->isAdmin())
		{
			$days = (int)$this->data['DEVICE_HISTORY_CLEANUP_DAYS'];
			if ($days >= 0)
			{
				if ($this->isCloud && ($days === 0 || $days > 180))
				{
					return;
				}
				Option::set('main', 'device_history_cleanup_days', $days);
			}
		}
	}

	protected function saveDataLeakProtectionSettings(): void
	{
		if (isset($this->data['disable_copy_screenshot']))
		{
			$this->mobileAppService->setAllowScreenshot(!($this->data['disable_copy_screenshot'] === 'Y'));
		}

		if (
			is_array($this->data['disable_copy_screenshot_rights'])
			&& count($this->data['disable_copy_screenshot_rights']) > 0
		) {
			$this->mobileAppService->setTakeScreenshotRights($this->data['disable_copy_screenshot_rights']);
		}

		if (isset($this->data['disable_copy_text']))
		{
			$this->mobileAppService->setAllowCopyText(!($this->data['disable_copy_text'] === 'Y'));
		}

		if (
			is_array($this->data['disable_copy_text_rights'])
			&& count($this->data['disable_copy_text_rights']) > 0
		) {
			$this->mobileAppService->setCopyTextRights($this->data['disable_copy_text_rights']);
		}

		if (
			isset($this->data['isAutoDeleteMessagesEnabled'])
			&& Option::get('im', 'isAutoDeleteMessagesEnabled', null) !== $this->data['isAutoDeleteMessagesEnabled']
		) {
			if ($this->data['isAutoDeleteMessagesEnabled'] !== 'N')
			{
				Option::set('im', 'isAutoDeleteMessagesEnabled', 'Y');
			}
			else
			{
				Option::set('im', 'isAutoDeleteMessagesEnabled', 'N');
			}
		}
	}

	protected function saveOtpSettings(): void
	{
		if (array_key_exists('SECURITY_MESSENGER_CONFIRMATION_ENABLED', $this->data))
		{
			Option::set(
				'intranet',
				MessengerConfirmationAvailabilityPolicy::OPTION_ENABLED,
				$this->data['SECURITY_MESSENGER_CONFIRMATION_ENABLED'] === 'Y' ? 'Y' : 'N',
			);
		}

		if (isset($this->data['ALLOW_SKIP_DEVICE_CONNECT']))
		{
			Option::set(
				'intranet',
				'allow_skip_device_connect',
				$this->data['ALLOW_SKIP_DEVICE_CONNECT'] === 'Y' ? 'Y' : 'N',
			);
		}

		if (isset($this->data['ADMIN_OTP_BOT_NOTIFICATIONS']))
		{
			Option::set(
				'intranet',
				'admin_otp_bot_notifications',
				$this->data['ADMIN_OTP_BOT_NOTIFICATIONS'] === 'Y' ? 'Y' : 'N',
			);
		}

		if ($this->isOtpEmailFromSettingAvailable())
		{
			$normalizedEmailFrom = $this->normalizeOtpEmailFrom($this->data[self::OTP_EMAIL_FROM_FIELD] ?? null);
			if (
				$normalizedEmailFrom !== null
				&& Option::get('intranet', OtpEmailFromService::OPTION_NAME, '') !== $normalizedEmailFrom
			)
			{
				Option::set('intranet', OtpEmailFromService::OPTION_NAME, $normalizedEmailFrom);
			}
		}

		if (!$this->mandatoryOtpPolicy->isMandatorySettingShownOnPortal())
		{
			return;
		}

		if (array_key_exists('SECURITY_OTP', $this->data))
		{
			$isMandatory = $this->data['SECURITY_OTP'] === 'Y';

			if (!$isMandatory || $this->personalOtp?->isActivated())
			{
				$this->otpSettings->setMandatoryUsing($isMandatory);
			}

			if ($isMandatory && !$this->otpSettings->isDefaultTypePush() && $this->personalOtp?->isPushType())
			{
				$this->otpSettings->setDefaultType(Security\Mfa\OtpType::Push);
			}
		}

		if (isset($this->data['SECURITY_OTP_DAYS']))
		{
			$rawDays = $this->data['SECURITY_OTP_DAYS'];

			if ($this->mandatoryPeriodProvider->isAllowedRawPeriod($rawDays))
			{
				$this->otpSettings->setSkipMandatoryDays((int)$rawDays);
			}
		}

		if (isset($this->data['SEND_OTP_PUSH']) && $this->data['SEND_OTP_PUSH'] === 'Y')
		{
			Option::set('intranet', 'send_otp_push', 'Y');
		}
		else
		{
			Option::set('intranet', 'send_otp_push', 'N');
		}
	}

	private function isOtpEmailFromSettingAvailable(): bool
	{
		return Option::get('intranet', self::OTP_EMAIL_FROM_VISIBILITY_OPTION, 'N') === 'Y';
	}

	private function isOtpEmailFromValid(mixed $otpEmailFrom): bool
	{
		return $this->normalizeOtpEmailFrom($otpEmailFrom) !== null;
	}

	private function normalizeOtpEmailFrom(mixed $value): ?string
	{
		return is_string($value) ? OtpEmailFromService::normalize($value) : null;
	}

	private function getIpAccessRights(Rights $rights): array
	{
		$result = [];

		$ipRights = $rights->getIpAccessRights();

		if (!empty($ipRights))
		{
			$ipUsersList = [];

			foreach ($ipRights as $userId => $ipList)
			{
				if (!is_string($userId) || empty($userId))
				{
					continue;
				}

				$userId = $this->normalizeIpAccessRight($userId);
				$ipString = implode(', ', $ipList);

				if (!in_array($userId, $ipUsersList[$ipString] ?? [], true))
				{
					$ipUsersList[$ipString][] = $userId;
				}
			}

			$fieldNumber = 0;

			foreach ($ipUsersList as $ipString => $userList)
			{
				$result[] = [
					'fieldNumber' => strval(++$fieldNumber),
					'ip' => $ipString,
					'users' => $userList,
				];
			}
		}

		return $result;
	}

	protected function saveVibecodePermissionSource(): void
	{
		if (!isset($this->data['vibecode_permission_source']) || !$this->vibecodePermissionSource->isAvailable())
		{
			return;
		}

		$this->vibecodePermissionSource->setVibecodeSource($this->data['vibecode_permission_source'] === 'Y');
	}

	protected function saveRestIntegrationSettings(): void
	{
		if ($this->integrationAccessPolicy->isIncomingWebhookAccessPolicyEnabled())
		{
			$this->integrationAccessPolicy->setIncomingWebhookCreatorGroupList(
				$this->data['rest_incoming_webhook_create_own_rights'] ?? [],
			);

			if ($this->integrationAccessPolicy->isLocalAppAccessPolicyEnabled())
			{
				$this->integrationAccessPolicy->setLocalAppCreatorGroupList(
					$this->data['rest_local_app_create_rights'] ?? [],
				);
				$this->integrationAccessPolicy->setPersonalAppCreatorGroupList(
					$this->data['rest_personal_app_create_rights'] ?? [],
				);
			}
		}
	}

	protected function saveIpAccessRights(): Result
	{
		if (!$this->isCloud || !Feature::isFeatureEnabled('ip_access_rights'))
		{
			return new Result();
		}

		$userRightList = [];
		$ipRightList = [];

		foreach ($this->data as $key => $value)
		{
			if (mb_strpos($key, 'SECURITY_IP_ACCESS_') !== false)
			{
				$right = str_replace('SECURITY_IP_ACCESS_', '', $key);

				if (mb_strpos($key, '_USERS') !== false)
				{
					$right = str_replace('_USERS', '', $right);
					$userRightList[$right] = $value;
				}
				elseif (mb_strpos($key, '_IP') !== false)
				{
					$right = str_replace('_IP', '', $right);
					$ipRightList[$right] = $value;
				}
			}
		}

		$ipSettings = [];

		foreach ($ipRightList as $right => $ipListString)
		{
			if (array_key_exists($right, $userRightList) && is_array($userRightList[$right]))
			{
				$ipList = array_map('trim', explode(',', $ipListString));

				foreach ($userRightList[$right] as $user)
				{
					if (!is_string($user) || empty($user))
					{
						continue;
					}

					$user = $this->normalizeIpAccessRight($user);

					if (empty($ipSettings[$user]))
					{
						$ipSettings[$user] = $ipList;
					}
					else
					{
						$ipSettings[$user] = array_unique(array_merge($ipSettings[$user], $ipList));
					}
				}
			}
		}

		return Rights::getInstance()->saveIpAccessRights($ipSettings);
	}

	private function normalizeIpAccessRight(string $accessCode): string
	{
		return $accessCode === 'UA' ? 'AU' : $accessCode;
	}

	public function find(string $query): array
	{
		$searchIndex = [
			'DEVICE_HISTORY_CLEANUP_DAYS' => Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DEVISE_HISTORY_CLEANUP_DAYS'),
			'SECURITY_IP_ACCESS_1_IP' => Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_SELECT_ACCEPTED_IP'),
			'settings-security-section-history' => Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_DEVICES_HISTORY'),
			'settings-security-section-event_log' => Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_EVENT_LOG'),
			'settings-security-section-data-leak-protection' => Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_DATA_LEAK_PROTECTION'),
			'disable_copy_screenshot' => Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DISABLE_SCREENSHOT_MSGVER_1'),
			'disable_copy_text' => Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_DISABLE_COPY_MSGVER_1'),
		];
		$otpData = $this->getOtpSettings();

		if ($otpData['SECURITY_OTP_ENABLED'] ?? false)
		{
			$searchIndex['settings-security-section-otp'] = Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_OTP');
			$searchIndex['SECURITY_MESSENGER_CONFIRMATION_ENABLED']
				= Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_MESSENGER_CONFIRMATION');
		}

		if ($this->isCloud)
		{
			$searchIndex['settings-security-section-access_ip'] = Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_ACCESS_IP');
			$searchIndex['settings-security-section-black_list'] = Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_BLACK_LIST');
		}

		if (IsModuleInstalled('im') && Option::get('im', 'auto_delete_messages_activated', 'N') === 'Y')
		{
			$searchIndex['isAutoDeleteMessagesEnabled'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_ALLOW_AUTO_DELETE_TO_BE_ENABLED');
		}

		if ($this->integrationAccessPolicy->isIncomingWebhookAccessPolicyEnabled())
		{
			$searchIndex['settings-security-section-rest-integration'] = Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_REST_INTEGRATION');
			$searchIndex['rest_incoming_webhook_create_own_rights'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_CREATE_ACCESS_INHOOK');
			if ($this->integrationAccessPolicy->isLocalAppAccessPolicyEnabled())
			{
				$searchIndex['rest_local_app_create_rights'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_LOCAL_APP_CREATE_MSGVER_1');
				$searchIndex['rest_personal_app_create_rights'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_REST_PERSONAL_APP_CREATE_MSGVER_1');
			}
		}

		if ($this->vibecodePermissionSource->isAvailable())
		{
			$searchIndex['settings-security-section-vibecode-permission-source'] = Loc::getMessage('INTRANET_SETTINGS_SECTION_TITLE_VIBECODE_PERMISSION_SOURCE');
			$searchIndex['vibecode_permission_source'] = Loc::getMessage('INTRANET_SETTINGS_FIELD_LABEL_VIBECODE_PERMISSION_SOURCE');
		}

		$searchEngine = SearchEngine::initWithDefaultFormatter($searchIndex);

		return $searchEngine->find($query);
	}
}
