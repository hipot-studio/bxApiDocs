<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Service;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Trigger\Service\AudienceClassifierService;
use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;

class LaunchBannerService
{
	public const SECTION_CRM = 'CRM';
	public const SECTION_TASKS = 'TASKS';

	private const MODULE = 'aiassistant';
	private const OPTION_CUTOFF_DATE = 'launch_banner_cutoff_date';
	private const OPTION_SHOWN = 'launch_banner_shown';
	private const OPTION_SHOWN_AT = 'launch_banner_shown_at';
	private const OPTION_TARGETING_REJECTION = 'launch_banner_targeting_rejection';
	private const OPTION_FILE_ANNOUNCEMENT_ENABLED = 'file_launch_banner_enabled';
	private const OPTION_IMAGE_ANNOUNCEMENT_ENABLED = 'image_launch_banner_enabled';

	private const PRESET_CRM = 'crm';
	private const PRESET_TASKS = 'tasks';

	public function __construct(
		private ?AudienceClassifierService $audienceClassifier = null,
	)
	{
	}

	public function shouldShow(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isBitrixGptV2Available())
		{
			return false;
		}

		if ($this->getSection() === null)
		{
			return false;
		}

		if (!$this->isOldClient())
		{
			return false;
		}

		return !$this->wasShownFor($userId);
	}

	/**
	 * Targeting-mode bootstrap predicate for template.php: every eligibility
	 * check except the section, which the frontend resolves from the page URL.
	 */
	public function shouldBootstrap(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isBitrixGptV2Available())
		{
			return false;
		}

		// One-shot first: after the banner is shown this predicate keeps running
		// on every page render, and the classifier costs a b_user query.
		if ($this->wasShownFor($userId))
		{
			return false;
		}

		return $this->getAudienceClassifier()->isOldAudience($userId);
	}

	/**
	 * Targeting-mode full predicate: bootstrap conditions plus the client-provided
	 * section validated against the allowlist. Eligibility stays server-side; the
	 * client only picks which section the banner opens.
	 */
	public function shouldShowForSection(int $userId, string $section): bool
	{
		if (!$this->isValidSection($section))
		{
			return false;
		}

		return $this->shouldBootstrap($userId);
	}

	private function isValidSection(string $section): bool
	{
		return in_array($section, [self::SECTION_CRM, self::SECTION_TASKS], true);
	}

	protected function getAudienceClassifier(): AudienceClassifierService
	{
		return $this->audienceClassifier ??= ServiceLocator::getInstance()->get(AudienceClassifierService::class);
	}

	protected function isBitrixGptV2Available(): bool
	{
		return Feature::getInstance()->isBitrixGptV2Available();
	}

	public function canUseTriggers(): bool
	{
		return Feature::getInstance()->isCopilotTriggersEnabled();
	}

	/**
	 * The moment of the show is written only for a new show while at least one follow-up announcement
	 * is enabled: it splits the audience at rollout time, not at installation time. Neither a repeated
	 * record of the same show nor a record made while both announcements are disabled may move that
	 * border. Nothing backfills the moment afterwards and nothing clears it, so a wrong write is final.
	 *
	 * Both the read order and the write order are load-bearing. Both values are read before the marker
	 * write, because SetOption drops the user option cache of the category. The marker is written
	 * first, because the two options are written independently: a break between them has to degrade
	 * into "shown, moment unknown" - the historical audience, which no later call repairs - not into a
	 * moment that closes both announcements while the banner keeps showing.
	 */
	public function markShown(int $userId): void
	{
		if ($userId <= 0)
		{
			return;
		}

		$isNewShow = !$this->wasShownFor($userId);
		$needsShownAt = $isNewShow
			&& !$this->hasShownAtFor($userId)
			&& $this->isFollowUpAnnouncementEnabled()
		;

		$this->setUserOption($userId, self::OPTION_SHOWN, 'Y');

		if ($needsShownAt)
		{
			$this->setUserOption($userId, self::OPTION_SHOWN_AT, (string)$this->getNowTimestamp());
		}
	}

	public function shouldRequestState(int $userId): bool
	{
		return $userId > 0
			&& !$this->wasShownFor($userId)
			&& !$this->hasCachedTargetingRejection($userId)
		;
	}

	public function rememberTargetingRejection(int $userId, string $section): void
	{
		if ($userId <= 0 || $this->wasShownFor($userId) || !$this->isValidSection($section))
		{
			return;
		}

		if ($this->isBitrixGptV2Available())
		{
			$classifier = $this->getAudienceClassifier();
			if (!$classifier->hasValidClassification($userId) || $classifier->isOldAudience($userId))
			{
				return;
			}
		}

		$this->saveTargetingRejection($userId, $this->getTargetingRejectionFingerprint());
	}

	public function getSection(): ?string
	{
		$presetId = $this->getPortalPresetId();

		if ($this->isPresetOfFamily($presetId, self::PRESET_CRM))
		{
			return self::SECTION_CRM;
		}

		if ($this->isPresetOfFamily($presetId, self::PRESET_TASKS))
		{
			return self::SECTION_TASKS;
		}

		return null;
	}

	private function isPresetOfFamily(string $presetId, string $familyCode): bool
	{
		return $presetId === $familyCode || str_starts_with($presetId, $familyCode . '_');
	}

	protected function getPortalPresetId(): string
	{
		return (string)Option::get('bitrix24', 'preset:id', '', SITE_ID);
	}

	protected function isOldClient(): bool
	{
		// Operational rollout constraint: keep this fixed cutoff at least 30 days in the past.
		$cutoffRaw = (string)Option::get(self::MODULE, self::OPTION_CUTOFF_DATE, '');
		if ($cutoffRaw === '')
		{
			return false;
		}

		$cutoffTime = strtotime($cutoffRaw);
		if ($cutoffTime === false)
		{
			return false;
		}

		$portalCreateTime = $this->getPortalCreateTime();
		if ($portalCreateTime === null)
		{
			return false;
		}

		return $portalCreateTime < $cutoffTime;
	}

	protected function getPortalCreateTime(): ?int
	{
		if (!Loader::includeModule('bitrix24') || !class_exists(\CBitrix24::class))
		{
			return null;
		}

		$time = (int)\CBitrix24::getCreateTime();

		return $time > 0 ? $time : null;
	}

	protected function wasShownFor(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MODULE, self::OPTION_SHOWN, 'N', $userId) === 'Y';
	}

	/**
	 * Any non-empty value means the moment is there; the read never goes through a number, so a
	 * damaged value keeps the announcements closed instead of opening them to the wrong audience.
	 */
	protected function hasShownAtFor(int $userId): bool
	{
		$value = \CUserOptions::GetOption(self::MODULE, self::OPTION_SHOWN_AT, '', $userId);

		return trim((string)$value) !== '';
	}

	protected function isFollowUpAnnouncementEnabled(): bool
	{
		return Option::get(self::MODULE, self::OPTION_FILE_ANNOUNCEMENT_ENABLED, 'N') === 'Y'
			|| Option::get(self::MODULE, self::OPTION_IMAGE_ANNOUNCEMENT_ENABLED, 'N') === 'Y'
		;
	}

	protected function setUserOption(int $userId, string $option, string $value): void
	{
		\CUserOptions::SetOption(self::MODULE, $option, $value, false, $userId);
	}

	protected function getNowTimestamp(): int
	{
		return time();
	}

	protected function hasCachedTargetingRejection(int $userId): bool
	{
		return \CUserOptions::GetOption(
			self::MODULE,
			self::OPTION_TARGETING_REJECTION,
			'',
			$userId,
		) === $this->getTargetingRejectionFingerprint();
	}

	protected function saveTargetingRejection(int $userId, string $fingerprint): void
	{
		$this->setUserOption($userId, self::OPTION_TARGETING_REJECTION, $fingerprint);
	}

	protected function getTargetingRejectionFingerprint(): string
	{
		return sha1(
			(string)Option::get(self::MODULE, self::OPTION_CUTOFF_DATE, '')
			. '|' . (int)$this->isBitrixGptV2Available(),
		);
	}
}
