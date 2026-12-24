<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Internal\Integration\Mail;

use Bitrix\Mail\Integration\AI\SubjectAvailability;
use Bitrix\Mail\Integration\Crm\CrmTemplateProvider;
use Bitrix\Mail\Public\Service\LargeAttachment\GuideState;
use Bitrix\Mail\Public\Service\RecipientLimitService;
use Bitrix\MailMobile\Internal\Integration\Mail\AttachmentLimit;
use Bitrix\MailMobile\Internal\Integration\Mail\LargeAttachment\ScenarioAvailability;
use Bitrix\MailMobile\Internal\Integration\Mail\LargeAttachment\SendPreparation;
use Bitrix\MailMobile\Public\Features\DeviceContactsFeature;
use Bitrix\MailMobile\Public\Features\LargeAttachmentFeature;
use Bitrix\MailMobile\Public\Features\MailTemplatesFeature;
use Bitrix\MailMobile\Public\Features\SignaturesFeature;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Loader;
use Bitrix\Mobile\Config;

class ComposeCapabilities
{
	public function __construct(
		private readonly ?CrmTemplateProvider $crmTemplateProvider = null,
		private readonly ?SubjectAvailability $subjectAvailability = null,
		private readonly ?\Closure $recipientLimitsFallback = null,
		private readonly ?\Closure $signatureAvailability = null,
	)
	{
	}

	public function isSubjectGenerationAvailable(): bool
	{
		return ($this->subjectAvailability ?? new SubjectAvailability())->isAvailable();
	}

	public function getRecipientLimits(): array
	{
		if (class_exists(RecipientLimitService::class))
		{
			return RecipientLimitService::getRecipientLimits();
		}

		return $this->recipientLimitsFallback !== null
			? ($this->recipientLimitsFallback)()
			: ['total' => 10, 'perField' => -1];
	}

	public function isSignaturesAvailable(): bool
	{
		return $this->isMobileFeatureEnabled(SignaturesFeature::class)
			&& $this->signatureAvailability !== null
			&& ($this->signatureAvailability)();
	}

	public function isMailTemplatesEnabled(): bool
	{
		return Feature::isEnabled(MailTemplatesFeature::class);
	}

	public function isLargeAttachmentEnabled(): bool
	{
		return $this->isMobileFeatureEnabled(LargeAttachmentFeature::class);
	}

	public function isDeviceContactsAvailable(): bool
	{
		return $this->isMobileFeatureEnabled(DeviceContactsFeature::class);
	}

	protected function isMobileFeatureEnabled(string $feature): bool
	{
		return Loader::includeModule('mobile')
			&& class_exists(Config\Feature::class)
			&& Config\Feature::isEnabled($feature);
	}

	public function getLargeAttachmentInfo(): array
	{
		$enabled = $this->isLargeAttachmentAvailable();
		$tariffAvailable = $enabled && $this->isLargeAttachmentTariffAvailable();
		$guideAvailable = class_exists(GuideState::class) && method_exists(GuideState::class, 'getAhaOptionName');

		return [
			'largeAttachmentEnabled' => $enabled,
			'largeAttachmentTariffAvailable' => $tariffAvailable,
			'largeAttachmentMaxSize' => $this->getMaxAttachedFilesSize(),
			'largeAttachmentShowAha' => $tariffAvailable && $guideAvailable && !GuideState::wasAhaShown(),
			'largeAttachmentAhaOptionName' => $guideAvailable ? GuideState::getAhaOptionName() : '',
			'largeAttachmentShowStorageNotice' => $tariffAvailable && !$this->wasLargeAttachmentStorageNoticeShown(),
			'largeAttachmentStorageNoticeOptionName' => LargeAttachmentFeature::USER_OPTION_STORAGE_NOTICE_NAME,
			'largeAttachmentPostSendPromptSuppressed' => $guideAvailable && GuideState::wasPostSendPromptSuppressed(),
			'largeAttachmentPostSendPromptOptionName' => $guideAvailable ? GuideState::getPostSendPromptOptionName() : '',
		];
	}

	public function isLargeAttachmentAvailable(): bool
	{
		return $this->isLargeAttachmentEnabled()
			&& $this->isLargeAttachmentSendAvailable()
			&& $this->isAttachmentPlacementAvailable();
	}

	protected function isLargeAttachmentSendAvailable(): bool
	{
		return ScenarioAvailability::isSendAvailable();
	}

	protected function isAttachmentPlacementAvailable(): bool
	{
		return ScenarioAvailability::isPlacementAvailable();
	}

	protected function isLargeAttachmentTariffAvailable(): bool
	{
		return SendPreparation::isAllowedByTariff();
	}

	protected function getMaxAttachedFilesSize(): int
	{
		return AttachmentLimit::getMaxTotalSize();
	}

	protected function wasLargeAttachmentStorageNoticeShown(): bool
	{
		if (!class_exists(GuideState::class))
		{
			return false;
		}

		return \CUserOptions::GetOption(
			GuideState::getUserOptionCategory(),
			LargeAttachmentFeature::USER_OPTION_STORAGE_NOTICE_NAME,
			null,
		) === 'Y';
	}

	public function isMailTemplateSaveAvailable(int $userId): bool
	{
		try
		{
			return ($this->crmTemplateProvider ?? new CrmTemplateProvider())->canCreatePersonal($userId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function resolveMailTemplateManagePath(int $userId): string
	{
		try
		{
			return ($this->crmTemplateProvider ?? new CrmTemplateProvider())->isAvailable($userId)
				? '/crm/configs/mailtemplate/'
				: '';
		}
		catch (\Throwable)
		{
			return '';
		}
	}
}
