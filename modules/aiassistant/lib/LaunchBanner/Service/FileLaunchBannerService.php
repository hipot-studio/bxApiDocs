<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\LaunchBanner\Dto\FileLaunchBannerOpenChatDto;
use Bitrix\AiAssistant\LaunchBanner\Dto\FileLaunchBannerStateDto;
use Bitrix\AiAssistant\LaunchBanner\Enum\FileLaunchBannerCloseType;
use Bitrix\AiAssistant\LaunchBanner\Exception\StateLockException;
use Bitrix\AiAssistant\Trigger\Action\FileLaunchBannerAction;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Service\AudienceClassifierService;
use Bitrix\AiAssistant\Trigger\Service\ChatExistenceChecker;
use Bitrix\AiAssistant\Trigger\Service\ChatResolutionService;
use Bitrix\AiAssistant\Trigger\Service\Dto\ChatResolutionResult;
use Bitrix\AiAssistant\Trigger\Service\Exception\InitialMessageSendFailedException;
use Bitrix\Im\V2\Application\Features as ImFeatures;
use Bitrix\Im\V2\Chat\CopilotChat;
use Bitrix\Imbot\Bot\CopilotChatBot;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

class FileLaunchBannerService
{
	private const MODULE = 'aiassistant';

	public const OPTION_ENABLED = 'file_launch_banner_enabled';

	private const OPTION_MAIN_LAUNCH_BANNER_SHOWN = 'launch_banner_shown';
	private const OPTION_MAIN_LAUNCH_BANNER_SHOWN_AT = 'launch_banner_shown_at';
	private const OPTION_FILE_BANNER_USED = 'file_launch_banner_used';
	private const OPTION_FILE_BANNER_NOT_BEFORE = 'file_launch_banner_not_before';

	private const AUDIENCE_OLD = 'old';
	private const AUDIENCE_NEW = 'new';
	private const AUDIENCE_UNKNOWN = 'unknown';

	private const SECTION_UNKNOWN = 'unknown';
	private const READY_DELAY_SECONDS = 86400;
	private const LOCK_TIMEOUT = 5;
	private const STATE_TTL_SECONDS = 94608000;

	private const STATE_KEY_PREFIX = 'aiassistant.file_launch_banner.state.';
	private const STATE_USED = 'used';
	private const STATE_NOT_BEFORE = 'notBefore';
	private const STATE_CHAT_ID = 'chatId';

	private const SOURCE_SECTIONS = [
		'crm' => true,
		'tasks' => true,
		'calendar' => true,
		'marketplace' => true,
		'workgroups' => true,
		'bizproc' => true,
		'mail' => true,
		'sign' => true,
	];

	private ?int $stateCacheUserId = null;
	private ?array $stateCache = null;

	/**
	 * @param \Closure():bool $bitrixGptAvailabilityResolver
	 */
	public function __construct(
		private readonly AudienceClassifierService $audienceClassifier,
		private readonly ChatResolutionService $chatResolutionService,
		private readonly ChatExistenceChecker $chatExistenceChecker,
		private readonly FileLaunchBannerAction $fileLaunchBannerAction,
		private readonly AnalyticsService $analyticsService,
		private readonly PersistentStorageInterface $persistentStorage,
		private readonly ConnectionPool $connectionPool,
		private readonly TracedLogger $tracedLogger,
		private readonly \Closure $bitrixGptAvailabilityResolver,
	)
	{
	}

	public function getState(int $userId, ?string $section = null): FileLaunchBannerStateDto
	{
		$sourceSection = $this->normalizeSourceSection($section);
		$portalAudience = self::AUDIENCE_UNKNOWN;
		$userAudience = self::AUDIENCE_UNKNOWN;

		if ($userId <= 0)
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'invalid_user');
		}

		if (!$this->isSeparateFileOnboardingLaunchEnabled())
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'file_onboarding_disabled');
		}

		if ($this->isUsedFor($userId))
		{
			$this->healUsedStateFromMirror($userId);

			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'used');
		}

		if (!$this->isBitrixGptAgentAvailable())
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'bitrixgpt_unavailable');
		}

		if (!$this->isFileFeatureAvailableForUser($userId))
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'file_feature_unavailable');
		}

		$audience = $this->getAudienceClassifier();
		if (!$audience->hasValidClassification($userId))
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'invalid_audience');
		}

		$portalAudience = $audience->isOldPortal() ? self::AUDIENCE_OLD : self::AUDIENCE_NEW;
		$userAudience = $audience->isOldUser($userId) ? self::AUDIENCE_OLD : self::AUDIENCE_NEW;

		if ($portalAudience !== self::AUDIENCE_OLD)
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'new_portal');
		}

		$pendingMainPopupReason = $this->getPendingMainPopupReasonFor($userId);
		if ($pendingMainPopupReason !== null)
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, $pendingMainPopupReason);
		}

		$notBefore = $this->getNotBefore($userId);
		if ($notBefore === null)
		{
			try
			{
				$notBefore = $this->saveNotBeforeIfMissing($userId, $this->getNowTimestamp() + self::READY_DELAY_SECONDS);
			}
			catch (\Throwable $throwable)
			{
				$this->logFailure($userId, $throwable);

				return $this->hidden($sourceSection, $portalAudience, $userAudience, 'state_update_failed');
			}

			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'delay_started', $notBefore);
		}

		if ($this->getNowTimestamp() < $notBefore)
		{
			return $this->hidden($sourceSection, $portalAudience, $userAudience, 'delay_wait', $notBefore);
		}

		return new FileLaunchBannerStateDto(
			show: true,
			sourceSection: $sourceSection,
			readyAtTs: $notBefore,
			portalAudience: $portalAudience,
			userAudience: $userAudience,
			reason: null,
		);
	}

	public function shouldRequestState(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isSeparateFileOnboardingLaunchEnabled())
		{
			return false;
		}

		if ($this->hasUsedFlagFor($userId))
		{
			return false;
		}

		// CUserOptions mirrors of the terminal state and of the running delay keep
		// expensive availability and audience checks away from most hits. Both are
		// hints only: the trusted values stay in persistent state and are re-checked
		// by getState().
		if ($this->getNowTimestamp() < ($this->getNotBeforeHintFor($userId) ?? 0))
		{
			return false;
		}

		// Two user option reads out of the CUserOptions category the page render
		// has already warmed, so they cost less than the includeModule chain and
		// the audience classifier below. For the new audience this refusal is
		// terminal and nothing above it ever stops that user, so leaving it last
		// would pay for both of them on every render, forever.
		if ($this->getPendingMainPopupReasonFor($userId) !== null)
		{
			return false;
		}

		if (!$this->isBitrixGptAgentAvailable())
		{
			return false;
		}

		if (!$this->isFileFeatureAvailableForUser($userId))
		{
			return false;
		}

		$audience = $this->getAudienceClassifier();
		if (!$audience->isCutoffConfigured() || !$audience->hasValidClassification($userId) || !$audience->isOldPortal())
		{
			return false;
		}

		// The single storage read on this hot path; states written before the
		// mirrors existed are healed here so later hits skip the read.
		if ($this->wasUsedFor($userId))
		{
			$this->rememberUsedFlagFor($userId);

			return false;
		}

		$notBefore = $this->getNotBefore($userId);
		if ($notBefore !== null && $this->getNowTimestamp() < $notBefore)
		{
			$this->rememberNotBeforeHintFor($userId, $notBefore);

			return false;
		}

		return true;
	}

	/**
	 * Whether the file announcement is still ahead of the employee. The announcement of the images
	 * holds its turn by this answer: a pause that has not run out is still ahead, while a refusal by
	 * the gates below is terminal - nobody would ever finish an announcement they are never shown,
	 * and the queue would hold the images behind it forever.
	 */
	public function isPendingFor(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isSeparateFileOnboardingLaunchEnabled())
		{
			return false;
		}

		if ($this->hasUsedFlagFor($userId))
		{
			return false;
		}

		if ($this->getNowTimestamp() < ($this->getNotBeforeHintFor($userId) ?? 0))
		{
			return true;
		}

		if (!$this->isBitrixGptAgentAvailable())
		{
			return false;
		}

		if (!$this->isFileFeatureAvailableForUser($userId))
		{
			return false;
		}

		$audience = $this->getAudienceClassifier();

		return $audience->isCutoffConfigured()
			&& $audience->hasValidClassification($userId)
			&& $audience->isOldPortal()
		;
	}

	public function markFileClosed(
		int $userId,
		FileLaunchBannerCloseType $closeType,
		?string $section = null,
	): Result
	{
		$result = new Result();

		if ($userId <= 0)
		{
			return $result->addError(new Error(
				Loc::getMessage('AIASSISTANT_LAUNCH_BANNER_FORBIDDEN_FOR_USER') ?? 'Access denied',
				'forbidden_for_user',
			));
		}

		$this->normalizeSourceSection($section);
		try
		{
			if ($closeType === FileLaunchBannerCloseType::Later)
			{
				$notBefore = $this->getNowTimestamp() + self::READY_DELAY_SECONDS;
				$this->setNotBeforeFor($userId, $notBefore);

				return $result->setData([
					'ok' => true,
					'used' => false,
					'readyAtTs' => $notBefore,
				]);
			}

			$this->markUsedFor($userId);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);

			return $result->addError(new Error(
				Loc::getMessage('AIASSISTANT_LAUNCH_BANNER_STATE_UPDATE_FAILED') ?? 'Banner state could not be saved',
				'state_update_failed',
			));
		}

		return $result->setData([
			'ok' => true,
			'used' => true,
		]);
	}

	public function openFileOnboardingChat(int $userId, ?string $section = null): FileLaunchBannerOpenChatDto
	{
		$sourceSection = $this->normalizeSourceSection($section);

		if ($userId <= 0)
		{
			return FileLaunchBannerOpenChatDto::failure('forbidden_for_user', used: false);
		}

		$isLocked = $this->lockOpenChatFor($userId);
		if (!$isLocked)
		{
			$this->trackChatTemplateError($userId, $sourceSection, 'chat_creation_failed');

			return $this->withLearnMoreAnalytics(
				FileLaunchBannerOpenChatDto::failure('chat_creation_failed', used: $this->isUsedFor($userId)),
				$userId,
				$sourceSection,
			);
		}

		// Captured before any storage work: the catch blocks must not query the
		// storage that may be the very dependency that just failed.
		$wasUsed = false;
		try
		{
			$this->fetchPersistentStateFor($userId, masterOnly: true);
			$wasUsed = $this->isUsedFor($userId);

			$existingChatId = $this->getLivingChatIdFor($userId);
			if ($existingChatId !== null)
			{
				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::success($existingChatId, isNew: false),
					$userId,
					$sourceSection,
				);
			}

			if ($wasUsed)
			{
				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('file_onboarding_unavailable', used: true),
					$userId,
					$sourceSection,
				);
			}

			if (!$this->hasFileOnboardingMessage())
			{
				$this->trackChatTemplateError($userId, $sourceSection, 'initial_message_send_failed');

				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('initial_message_send_failed', used: false),
					$userId,
					$sourceSection,
				);
			}

			if (!$this->canOpenFileOnboardingChat($userId))
			{
				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('file_onboarding_unavailable', used: $wasUsed),
					$userId,
					$sourceSection,
				);
			}

			// Keep the permission check adjacent to the write as a defence-in-depth
			// guard even though the same condition participates in banner targeting.
			if (!$this->canCreateCopilotChat($userId))
			{
				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('file_onboarding_unavailable', used: $wasUsed),
					$userId,
					$sourceSection,
				);
			}

			$chatResult = $this->createOnboardingChat($userId);
			if ($chatResult->initialMessageSent !== true)
			{
				$this->trackChatTemplateError($userId, $sourceSection, 'initial_message_send_failed');

				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('initial_message_send_failed', used: false),
					$userId,
					$sourceSection,
				);
			}

			try
			{
				$this->markChatOpenedFor($userId, $chatResult->chatId);
			}
			catch (\Throwable $throwable)
			{
				// The one-shot state could not be recorded: keep the transition
				// idempotent by rolling the chat back instead of leaking a chat
				// that a repeated CTA would duplicate.
				$this->logFailure($userId, $throwable);
				$this->rollbackOnboardingChat($chatResult->chatId);
				$this->trackChatTemplateError($userId, $sourceSection, 'chat_creation_failed');

				return $this->withLearnMoreAnalytics(
					FileLaunchBannerOpenChatDto::failure('chat_creation_failed', used: $wasUsed),
					$userId,
					$sourceSection,
				);
			}

			return $this->withLearnMoreAnalytics(
				FileLaunchBannerOpenChatDto::success($chatResult->chatId, isNew: true),
				$userId,
				$sourceSection,
			);
		}
		catch (InitialMessageSendFailedException $exception)
		{
			$this->logFailure($userId, $exception);
			$this->trackChatTemplateError($userId, $sourceSection, 'initial_message_send_failed');

			return $this->withLearnMoreAnalytics(
				FileLaunchBannerOpenChatDto::failure('initial_message_send_failed', used: false),
				$userId,
				$sourceSection,
			);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
			$this->trackChatTemplateError($userId, $sourceSection, 'chat_creation_failed');

			return $this->withLearnMoreAnalytics(
				FileLaunchBannerOpenChatDto::failure('chat_creation_failed', used: $wasUsed),
				$userId,
				$sourceSection,
			);
		}
		finally
		{
			$this->unlockOpenChatFor($userId);
		}
	}

	public function normalizeSourceSection(?string $section): string
	{
		$section = strtolower(trim((string)$section));

		return isset(self::SOURCE_SECTIONS[$section]) ? $section : self::SECTION_UNKNOWN;
	}

	private function hidden(
		string $sourceSection,
		string $portalAudience,
		string $userAudience,
		string $reason,
		?int $readyAtTs = null,
	): FileLaunchBannerStateDto
	{
		return new FileLaunchBannerStateDto(
			show: false,
			sourceSection: $sourceSection,
			readyAtTs: $readyAtTs,
			portalAudience: $portalAudience,
			userAudience: $userAudience,
			reason: $reason,
		);
	}

	protected function getAudienceClassifier(): AudienceClassifierService
	{
		return $this->audienceClassifier;
	}

	protected function getChatResolutionService(): ChatResolutionService
	{
		return $this->chatResolutionService;
	}

	protected function getChatExistenceChecker(): ChatExistenceChecker
	{
		return $this->chatExistenceChecker;
	}

	protected function canOpenFileOnboardingChat(int $userId): bool
	{
		if (!$this->isSeparateFileOnboardingLaunchEnabled())
		{
			return false;
		}

		if ($this->isUsedFor($userId))
		{
			return false;
		}

		if (!$this->isBitrixGptAgentAvailable())
		{
			return false;
		}

		if (!$this->isFileFeatureAvailableForUser($userId))
		{
			return false;
		}

		$audience = $this->getAudienceClassifier();
		if (!$audience->hasValidClassification($userId) || !$audience->isOldPortal())
		{
			return false;
		}

		if ($this->getPendingMainPopupReasonFor($userId) !== null)
		{
			return false;
		}

		$notBefore = $this->getNotBefore($userId);

		return $notBefore !== null && $this->getNowTimestamp() >= $notBefore;
	}

	protected function getFileLaunchBannerAction(): FileLaunchBannerAction
	{
		return $this->fileLaunchBannerAction;
	}

	protected function hasFileOnboardingMessage(): bool
	{
		return trim($this->getFileLaunchBannerAction()->getMessage()) !== '';
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return $this->analyticsService;
	}

	protected function wasUsedFor(int $userId): bool
	{
		return (bool)($this->getPersistentStateFor($userId)[self::STATE_USED] ?? false);
	}

	/**
	 * Terminal check for the one-shot. The CUserOptions mirror is only ever set
	 * after a committed used=true state write, so a mirror that is ahead of the
	 * trusted state means that state was lost (TTL, eviction, a partial restore),
	 * not that the banner is due again: shouldRequestState() stops on the mirror
	 * alone, and this predicate keeps getState() and the CTA guard agreeing with
	 * it instead of re-opening a banner the user has already finished.
	 */
	protected function isUsedFor(int $userId): bool
	{
		return $this->wasUsedFor($userId) || $this->hasUsedFlagFor($userId);
	}

	/**
	 * Writes the terminal state back when only the mirror survived, so the
	 * trusted storage converges instead of staying behind forever. Best-effort:
	 * the caller has already decided that the banner stays hidden, and the
	 * reverse divergence (state ahead of the mirror) is healed in
	 * shouldRequestState().
	 */
	protected function healUsedStateFromMirror(int $userId): void
	{
		if ($this->wasUsedFor($userId) || !$this->hasUsedFlagFor($userId))
		{
			return;
		}

		try
		{
			$this->markUsedFor($userId);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
		}
	}

	protected function markUsedFor(int $userId): void
	{
		$this->updatePersistentStateFor($userId, static function (array $state): array {
			$state[self::STATE_USED] = true;

			return $state;
		});
		$this->rememberUsedFlagFor($userId);
	}

	protected function getNotBefore(int $userId): ?int
	{
		$value = $this->getPersistentStateFor($userId)[self::STATE_NOT_BEFORE] ?? null;
		$value = is_scalar($value) ? (int)$value : 0;

		return $value > 0 ? $value : null;
	}

	protected function getLivingChatIdFor(int $userId): ?int
	{
		$chatId = $this->getChatIdFor($userId);
		if ($chatId === null || !$this->isChatAlive($chatId))
		{
			return null;
		}

		return $chatId;
	}

	protected function getChatIdFor(int $userId): ?int
	{
		$value = $this->getPersistentStateFor($userId)[self::STATE_CHAT_ID] ?? null;
		$value = is_scalar($value) ? (int)$value : 0;

		return $value > 0 ? $value : null;
	}

	protected function markChatOpenedFor(int $userId, int $chatId): void
	{
		$this->updatePersistentStateFor($userId, static function (array $state) use ($chatId): array {
			$state[self::STATE_USED] = true;
			$state[self::STATE_CHAT_ID] = $chatId;

			return $state;
		});
		$this->rememberUsedFlagFor($userId);
	}

	protected function isChatAlive(int $chatId): bool
	{
		return $this->getChatExistenceChecker()->isAlive($chatId);
	}

	protected function createOnboardingChat(int $userId): ChatResolutionResult
	{
		return $this->getChatResolutionService()->resolveWithoutEntity(
			$userId,
			new ChatContextDto(),
			$this->getFileLaunchBannerAction(),
		);
	}

	protected function rollbackOnboardingChat(int $chatId): void
	{
		$this->getChatResolutionService()->rollbackCreatedChat($chatId);
	}

	protected function logFailure(int $userId, \Throwable $throwable): void
	{
		$this->tracedLogger->error($throwable, ['userId' => $userId]);
	}

	protected function lockOpenChatFor(int $userId): bool
	{
		return $this->connectionPool->getConnection()->lock(
			self::MODULE . '_file_launch_banner_open_chat_' . $userId,
			self::LOCK_TIMEOUT,
		);
	}

	protected function unlockOpenChatFor(int $userId): void
	{
		$this->connectionPool->getConnection()->unlock(self::MODULE . '_file_launch_banner_open_chat_' . $userId);
	}

	protected function trackChatTemplateError(int $userId, string $sourceSection, string $errorCode): void
	{
		try
		{
			$this->getAnalyticsService()->sendFileLaunchBannerChatTemplateErrorEvent(
				$userId,
				$sourceSection,
				$errorCode,
			);
		}
		catch (\Throwable)
		{
		}
	}

	protected function withLearnMoreAnalytics(
		FileLaunchBannerOpenChatDto $result,
		int $userId,
		string $sourceSection,
	): FileLaunchBannerOpenChatDto
	{
		try
		{
			$this->getAnalyticsService()->sendFileLaunchBannerLearnMoreClickEvent(
				$userId,
				$sourceSection,
				$result->ok && $result->isNew,
				$result->templateAnswerSent,
				$result->errorCode,
			);
		}
		catch (\Throwable)
		{
		}

		return $result;
	}

	protected function saveNotBeforeIfMissing(int $userId, int $notBefore): int
	{
		$state = $this->updatePersistentStateFor($userId, static function (array $state) use ($notBefore): array {
			$current = is_scalar($state[self::STATE_NOT_BEFORE] ?? null) ? (int)$state[self::STATE_NOT_BEFORE] : 0;
			if ($current <= 0)
			{
				$state[self::STATE_NOT_BEFORE] = $notBefore;
			}

			return $state;
		});

		$saved = is_scalar($state[self::STATE_NOT_BEFORE] ?? null) ? (int)$state[self::STATE_NOT_BEFORE] : 0;
		$notBefore = $saved > 0 ? $saved : $notBefore;
		$this->rememberNotBeforeHintFor($userId, $notBefore);

		return $notBefore;
	}

	protected function setNotBeforeFor(int $userId, int $notBefore): void
	{
		$this->updatePersistentStateFor($userId, static function (array $state) use ($notBefore): array {
			$state[self::STATE_NOT_BEFORE] = $notBefore;

			return $state;
		});
		$this->rememberNotBeforeHintFor($userId, $notBefore);
	}

	/**
	 * Serializes every read-modify-write of the user state JSON under one shared
	 * lock, so concurrent CTA/close/later requests cannot lose each other's keys.
	 * A missed lock rejects the mutation instead of risking a last-writer-wins
	 * overwrite: callers report the failure and the client may simply retry.
	 *
	 * @param \Closure(array):array $mutator
	 * @throws StateLockException
	 */
	protected function updatePersistentStateFor(int $userId, \Closure $mutator): array
	{
		if (!$this->lockStateFor($userId))
		{
			throw new StateLockException($userId);
		}

		try
		{
			$state = $mutator($this->fetchPersistentStateFor($userId, masterOnly: true));
			$this->savePersistentStateFor($userId, $state);

			return $state;
		}
		finally
		{
			$this->unlockStateFor($userId);
		}
	}

	protected function lockStateFor(int $userId): bool
	{
		return $this->connectionPool->getConnection()->lock(
			$this->getStateLockNameFor($userId),
			self::LOCK_TIMEOUT,
		);
	}

	protected function unlockStateFor(int $userId): void
	{
		$this->connectionPool->getConnection()->unlock($this->getStateLockNameFor($userId));
	}

	private function getStateLockNameFor(int $userId): string
	{
		return self::MODULE . '_file_launch_banner_state_' . $userId;
	}

	protected function getPersistentStateFor(int $userId): array
	{
		if ($this->stateCacheUserId === $userId && $this->stateCache !== null)
		{
			return $this->stateCache;
		}

		return $this->fetchPersistentStateFor($userId);
	}

	private function fetchPersistentStateFor(int $userId, bool $masterOnly = false): array
	{
		if ($masterOnly)
		{
			$this->connectionPool->useMasterOnly(true);
		}

		try
		{
			$state = $this->persistentStorage->get($this->getPersistentStateKeyFor($userId), []);
		}
		finally
		{
			if ($masterOnly)
			{
				$this->connectionPool->useMasterOnly(false);
			}
		}

		$state = is_array($state) ? $state : [];

		$this->stateCacheUserId = $userId;
		$this->stateCache = $state;

		return $state;
	}

	protected function savePersistentStateFor(int $userId, array $state): void
	{
		$this->persistentStorage->set($this->getPersistentStateKeyFor($userId), $state, self::STATE_TTL_SECONDS);

		$this->stateCacheUserId = $userId;
		$this->stateCache = $state;
	}

	protected function getPersistentStateKeyFor(int $userId): string
	{
		return self::STATE_KEY_PREFIX . $userId;
	}

	protected function hasUsedFlagFor(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MODULE, self::OPTION_FILE_BANNER_USED, 'N', $userId) === 'Y';
	}

	protected function rememberUsedFlagFor(int $userId): void
	{
		$this->rememberHint($userId, self::OPTION_FILE_BANNER_USED, 'Y');
	}

	protected function getNotBeforeHintFor(int $userId): ?int
	{
		$value = (int)\CUserOptions::GetOption(self::MODULE, self::OPTION_FILE_BANNER_NOT_BEFORE, 0, $userId);

		return $value > 0 ? $value : null;
	}

	protected function rememberNotBeforeHintFor(int $userId, int $notBefore): void
	{
		$this->rememberHint($userId, self::OPTION_FILE_BANNER_NOT_BEFORE, (string)$notBefore);
	}

	/**
	 * CUserOptions mirrors are hints only (see shouldRequestState()), so a failed
	 * mirror write is logged and skipped: it must never fail, or roll back, the
	 * trusted state transition it follows. The hot path heals the mirror later.
	 */
	private function rememberHint(int $userId, string $option, string $value): void
	{
		try
		{
			$this->setUserOption($userId, $option, $value);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
		}
	}

	protected function setUserOption(int $userId, string $option, string $value): void
	{
		\CUserOptions::SetOption(self::MODULE, $option, $value, false, $userId);
	}

	protected function isMainLaunchBannerShownFor(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MODULE, self::OPTION_MAIN_LAUNCH_BANNER_SHOWN, 'N', $userId) === 'Y';
	}

	/**
	 * Copy of the rule the image announcement applies to the same option (see
	 * ImageLaunchBannerService::hasMainBannerShownAtFor()): any non-empty value
	 * means the moment is there. The read never goes through a number, so a
	 * damaged value keeps the banner closed instead of opening it to the wrong
	 * audience.
	 */
	protected function hasMainLaunchBannerShownAtFor(int $userId): bool
	{
		$value = \CUserOptions::GetOption(self::MODULE, self::OPTION_MAIN_LAUNCH_BANNER_SHOWN_AT, '', $userId);

		return trim((string)$value) !== '';
	}

	/**
	 * The file banner is the tail of the onboarding sequence and belongs to the
	 * audience that met BitrixGPT before it could work with files: it must not
	 * appear while the main BitrixGPT popup is still pending, and it must not
	 * appear for an employee who got that popup already knowing about files. The
	 * moment of the show is only ever written for shows that happened after the
	 * announcements were introduced, so a shown marker without it is exactly the
	 * audience of this banner.
	 *
	 * @return string|null hidden() reason while the banner is not due, null once the audience matches
	 */
	protected function getPendingMainPopupReasonFor(int $userId): ?string
	{
		if (!$this->isMainLaunchBannerShownFor($userId))
		{
			return 'launch_banner_not_finished';
		}

		if ($this->hasMainLaunchBannerShownAtFor($userId))
		{
			return 'new_audience';
		}

		return null;
	}

	protected function isSeparateFileOnboardingLaunchEnabled(): bool
	{
		return Option::get(self::MODULE, self::OPTION_ENABLED, 'N') === 'Y';
	}

	protected function isBitrixGptAgentAvailable(): bool
	{
		$bitrixGptAvailabilityResolver = $this->bitrixGptAvailabilityResolver;

		return $bitrixGptAvailabilityResolver();
	}

	protected function isFileFeatureAvailableForUser(int $userId): bool
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			return false;
		}

		return CopilotChat::isAvailable()
			&& CopilotChat::isActive()
			&& CopilotChatBot::getBotId() > 0
			&& ImFeatures::isCopilotFileUploadAvailable()
			&& ImFeatures::isBitrixGptUploadPolicyAvailable()
			&& $this->canCreateCopilotChat($userId);
	}

	protected function canCreateCopilotChat(int $userId): bool
	{
		return \Bitrix\Im\V2\Permission::canDoGlobalAction(
			$userId,
			\Bitrix\Im\V2\Permission\GlobalAction::CreateChat,
			['TYPE' => \Bitrix\Im\V2\Chat::IM_TYPE_COPILOT],
		);
	}

	protected function getNowTimestamp(): int
	{
		return time();
	}
}
