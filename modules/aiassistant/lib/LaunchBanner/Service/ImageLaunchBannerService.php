<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\LaunchBanner\Service;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\LaunchBanner\Dto\ImageLaunchBannerOpenChatDto;
use Bitrix\AiAssistant\LaunchBanner\Dto\ImageLaunchBannerStateDto;
use Bitrix\AiAssistant\LaunchBanner\Exception\StateLockException;
use Bitrix\AiAssistant\Trigger\Action\ImageLaunchBannerAction;
use Bitrix\AiAssistant\Trigger\Dto\ChatContextDto;
use Bitrix\AiAssistant\Trigger\Service\ChatExistenceChecker;
use Bitrix\AiAssistant\Trigger\Service\ChatResolutionService;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

Loc::loadMessages(__FILE__);

class ImageLaunchBannerService
{
	private const MODULE = 'aiassistant';

	public const OPTION_ENABLED = 'image_launch_banner_enabled';
	private const OPTION_DELAY_SECONDS = 'image_launch_banner_delay_seconds';

	private const OPTION_MAIN_BANNER_SHOWN = 'launch_banner_shown';
	private const OPTION_MAIN_BANNER_SHOWN_AT = 'launch_banner_shown_at';
	private const OPTION_IMAGE_BANNER_USED = 'image_launch_banner_used';
	private const OPTION_IMAGE_BANNER_NOT_BEFORE = 'image_launch_banner_not_before';
	private const OPTION_IMAGE_BANNER_COMPLETION = 'image_launch_banner_completion';

	private const ALLOWED_ZONE = 'ru';
	private const DEFAULT_DELAY_SECONDS = 86400;
	private const LOCK_TIMEOUT = 5;
	private const STATE_TTL_SECONDS = 94608000;

	private const STATE_KEY_PREFIX = 'aiassistant.image_launch_banner.state.';
	private const STATE_USED = 'used';
	private const STATE_NOT_BEFORE = 'notBefore';
	private const STATE_CHAT_ID = 'chatId';

	private const SECTION_UNKNOWN = 'unknown';
	private const SECTIONS = [
		'CRM' => true,
		'TASKS' => true,
	];

	private const ERROR_FORBIDDEN_FOR_USER = 'forbidden_for_user';
	private const ERROR_STATE_UPDATE_FAILED = 'state_update_failed';
	private const ERROR_ONBOARDING_UNAVAILABLE = 'image_onboarding_unavailable';
	private const ERROR_MESSAGE_SEND_FAILED = 'initial_message_send_failed';
	private const ERROR_CHAT_CREATION_FAILED = 'chat_creation_failed';

	/** Names the announcement in the message params, the way the chat runtime names its own sources. */
	private const GENERATION_SOURCE = 'imageLaunchBanner';

	/**
	 * @param \Closure(int):bool $bitrixGptAvailabilityResolver
	 * @param \Closure():bool $imageDrawingAvailabilityResolver
	 * @param \Closure(int):bool $fileBannerPendingResolver
	 */
	public function __construct(
		private readonly ChatResolutionService $chatResolutionService,
		private readonly ChatExistenceChecker $chatExistenceChecker,
		private readonly ImageLaunchBannerAction $imageLaunchBannerAction,
		private readonly PersistentStorageInterface $persistentStorage,
		private readonly ConnectionPool $connectionPool,
		private readonly TracedLogger $tracedLogger,
		private readonly \Closure $bitrixGptAvailabilityResolver,
		private readonly \Closure $imageDrawingAvailabilityResolver,
		private readonly \Closure $fileBannerPendingResolver,
	)
	{
	}

	public function getState(int $userId, ?string $section = null): ImageLaunchBannerStateDto
	{
		$section = $this->normalizeSection($section);

		if ($userId <= 0)
		{
			return $this->hidden($section, 'invalid_user');
		}

		$cheapRejection = $this->getCheapRejectionReasonFor($userId);
		if ($cheapRejection !== null)
		{
			return $this->hidden($section, $cheapRejection);
		}

		// The single storage read of the chain: everything above it answers from portal and user
		// options, so a page that will not show the announcement never reaches the storage at all.
		$state = $this->getPersistentStateFor($userId);

		if ($this->isUsedIn($state))
		{
			$this->healUsedMirrorFor($userId);

			return $this->hidden($section, 'used');
		}

		$notBefore = $this->getNotBeforeIn($state);
		if ($notBefore === null)
		{
			try
			{
				$notBefore = $this->saveNotBeforeIfMissing(
					$userId,
					$this->getNowTimestamp() + $this->getDelaySeconds(),
				);
			}
			catch (\Throwable $throwable)
			{
				$this->logFailure($userId, $throwable);

				return $this->hidden($section, self::ERROR_STATE_UPDATE_FAILED);
			}

			return $this->hidden($section, 'delay_started', $notBefore);
		}

		if ($this->getNowTimestamp() < $notBefore)
		{
			return $this->hidden($section, 'delay_wait', $notBefore);
		}

		return new ImageLaunchBannerStateDto(
			show: true,
			section: $section,
			reason: null,
			readyAtTs: $notBefore,
		);
	}

	/**
	 * The bootstrap predicate of the page template: exactly the part of getState() that answers from
	 * portal and user options. Everything it cannot decide is left to the state action the client
	 * calls afterwards, so a page render never touches the announcement's persistent state.
	 */
	public function shouldRequestState(int $userId): bool
	{
		return $userId > 0 && $this->getCheapRejectionReasonFor($userId) === null;
	}

	/**
	 * The cross closes the announcement for good. There is no "later" button here, so the close has
	 * no variants and the moment of availability is never moved: the only transition left for the
	 * state is the terminal one. Markers of the main popup, of the welcome step and of the file
	 * announcement are not touched.
	 */
	public function markImageClosed(int $userId): Result
	{
		$result = new Result();

		if ($userId <= 0)
		{
			return $result->addError(new Error(
				$this->getErrorMessage(self::ERROR_FORBIDDEN_FOR_USER),
				self::ERROR_FORBIDDEN_FOR_USER,
			));
		}

		try
		{
			$this->markUsedFor($userId);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);

			return $result->addError(new Error(
				$this->getErrorMessage(self::ERROR_STATE_UPDATE_FAILED),
				self::ERROR_STATE_UPDATE_FAILED,
			));
		}

		return $result->setData(['ok' => true]);
	}

	/**
	 * The terminal action of the announcement: the chat of the employee with the agent plus the ready
	 * request in it, published as an ordinary message of the person.
	 *
	 * The one-shot is recorded together with the chat id, so a repeated click returns the same chat
	 * instead of creating a second one. Everything that decided the show is re-checked here under the
	 * lock: the decision was made on another request and could have expired since.
	 */
	public function openImageOnboardingChat(int $userId): ImageLaunchBannerOpenChatDto
	{
		if ($userId <= 0)
		{
			return ImageLaunchBannerOpenChatDto::failure(self::ERROR_FORBIDDEN_FOR_USER, used: false);
		}

		if (!$this->lockOpenChatFor($userId))
		{
			return ImageLaunchBannerOpenChatDto::failure(
				self::ERROR_CHAT_CREATION_FAILED,
				used: $this->hasUsedMirrorFor($userId),
			);
		}

		// Captured before any storage work: the failure branches must not query the storage that may
		// be the very dependency that just failed.
		$wasUsed = false;
		try
		{
			$openedChatId = $this->getLivingCompletionMirrorChatIdFor($userId);
			if ($openedChatId !== null)
			{
				return ImageLaunchBannerOpenChatDto::success($openedChatId, isNew: false);
			}

			$state = $this->getPersistentStateFor($userId, masterOnly: true);
			$wasUsed = $this->isUsedIn($state);

			$openedChatId = $this->getLivingChatIdIn($state);
			if ($openedChatId !== null)
			{
				return ImageLaunchBannerOpenChatDto::success($openedChatId, isNew: false);
			}

			if (!$this->isEligibleForOpenChat($userId, $state))
			{
				return ImageLaunchBannerOpenChatDto::failure(
					self::ERROR_FORBIDDEN_FOR_USER,
					used: $wasUsed || $this->hasUsedMirrorFor($userId),
				);
			}

			if (!$this->isImageDrawingAvailable())
			{
				return ImageLaunchBannerOpenChatDto::failure(self::ERROR_ONBOARDING_UNAVAILABLE, used: $wasUsed);
			}

			// Kept adjacent to the write as a defence-in-depth guard even though the same condition
			// already participated in the decision to show the announcement.
			if (!$this->canCreateCopilotChat($userId))
			{
				return ImageLaunchBannerOpenChatDto::failure(self::ERROR_ONBOARDING_UNAVAILABLE, used: $wasUsed);
			}

			return $this->createChatWithPrompt($userId, $wasUsed);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);

			return ImageLaunchBannerOpenChatDto::failure(self::ERROR_CHAT_CREATION_FAILED, used: $wasUsed);
		}
		finally
		{
			$this->unlockOpenChatFor($userId);
		}
	}

	/**
	 * The phrases of the announcement live next to the class that produces its error codes, so the
	 * transport asks for the text of a code instead of keeping a vocabulary of its own. The chat
	 * creation phrase answers its own code and every code left unnamed here.
	 */
	public function getErrorMessage(string $errorCode): string
	{
		return match ($errorCode)
		{
			self::ERROR_FORBIDDEN_FOR_USER => Loc::getMessage('AIASSISTANT_LAUNCH_BANNER_FORBIDDEN_FOR_USER')
				?? 'Access denied',
			self::ERROR_STATE_UPDATE_FAILED => Loc::getMessage('AIASSISTANT_LAUNCH_BANNER_STATE_UPDATE_FAILED')
				?? 'Banner state could not be saved',
			self::ERROR_ONBOARDING_UNAVAILABLE => Loc::getMessage('AIASSISTANT_IMAGE_LAUNCH_BANNER_UNAVAILABLE')
				?? 'Image generation is unavailable',
			self::ERROR_MESSAGE_SEND_FAILED => Loc::getMessage('AIASSISTANT_IMAGE_LAUNCH_BANNER_MESSAGE_FAILED')
				?? 'The request could not be posted to the chat',
			default => Loc::getMessage('AIASSISTANT_IMAGE_LAUNCH_BANNER_CHAT_FAILED')
				?? 'The chat could not be created',
		};
	}

	public function normalizeSection(?string $section): string
	{
		$section = strtoupper(trim((string)$section));

		return isset(self::SECTIONS[$section]) ? $section : self::SECTION_UNKNOWN;
	}

	/**
	 * @return string|null reason to keep the announcement hidden, null when only the state is left to check
	 */
	private function getCheapRejectionReasonFor(int $userId): ?string
	{
		// Mirrors of the terminal state and of the running delay come first: they are hints, but a
		// hint that says "done" or "not yet" is enough to stop before the gates below.
		if ($this->hasUsedMirrorFor($userId))
		{
			return 'used';
		}

		if ($this->getNowTimestamp() < ($this->getNotBeforeMirrorFor($userId) ?? 0))
		{
			return 'delay_wait';
		}

		return $this->getGateRejectionReasonFor($userId);
	}

	/**
	 * The portal and audience gates of the announcement, shared by the show decision and by the
	 * terminal action. Action capability gates are skipped for the terminal action: there they are
	 * re-checked next to the write, because their refusal answers the client with an error code of its
	 * own.
	 *
	 * @return string|null reason to keep the announcement hidden, null when the gates are open
	 */
	private function getGateRejectionReasonFor(int $userId, bool $withActionCapabilities = true): ?string
	{
		if (!$this->isImageLaunchBannerEnabled())
		{
			return 'image_onboarding_disabled';
		}

		if ($this->getPortalZone() !== self::ALLOWED_ZONE)
		{
			return 'zone_not_allowed';
		}

		if (!$this->isBitrixGptAvailableFor($userId))
		{
			return 'bitrixgpt_unavailable';
		}

		if ($withActionCapabilities && !$this->isImageDrawingAvailable())
		{
			return 'image_generation_unavailable';
		}

		if (!$this->isMainBannerShownFor($userId))
		{
			return 'main_banner_not_shown';
		}

		if ($this->hasMainBannerShownAtFor($userId))
		{
			return 'new_audience';
		}

		if ($this->isFileBannerPendingFor($userId))
		{
			return 'file_banner_not_finished';
		}

		if ($withActionCapabilities && !$this->canCreateCopilotChat($userId))
		{
			return 'copilot_chat_unavailable';
		}

		return null;
	}

	/**
	 * Creates the chat and publishes the ready request in it. The request goes as an ordinary message
	 * of the person, so a failure to publish leaves nothing behind: an empty chat nobody asked for
	 * would stay in the list forever, and the one-shot would be spent on it.
	 */
	private function createChatWithPrompt(int $userId, bool $wasUsed): ImageLaunchBannerOpenChatDto
	{
		$chatId = $this->createOnboardingChat($userId);

		try
		{
			$messageId = $this->postPrompt($userId, $chatId);
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
			$messageId = 0;
		}

		if ($messageId <= 0)
		{
			$this->rollbackOnboardingChat($chatId);

			return ImageLaunchBannerOpenChatDto::failure(self::ERROR_MESSAGE_SEND_FAILED, used: false);
		}

		try
		{
			$this->markChatOpenedFor($userId, $chatId);
		}
		catch (\Throwable $throwable)
		{
			// The prompt has already entered the agent runtime and cannot be recalled. Keep the chat
			// reachable instead of deleting it while generation may still be running. The mirror is a
			// best-effort fallback that prevents a duplicate click when the trusted write failed.
			$this->logFailure($userId, $throwable);
			$this->tryRememberChatOpenedMirrorFor($userId, $chatId);

			return ImageLaunchBannerOpenChatDto::success($chatId, isNew: true);
		}

		return ImageLaunchBannerOpenChatDto::success($chatId, isNew: true);
	}

	/**
	 * Whether the announcement is still due for the employee. The trusted state answers about the
	 * one-shot and the pause, the mirror is only consulted for the terminal marker: a mirror ahead of
	 * the state means the state was lost, not that the announcement is due again.
	 */
	private function isEligibleForOpenChat(int $userId, array $state): bool
	{
		if ($this->isUsedIn($state) || $this->hasUsedMirrorFor($userId))
		{
			return false;
		}

		if ($this->getGateRejectionReasonFor($userId, withActionCapabilities: false) !== null)
		{
			return false;
		}

		$notBefore = $this->getNotBeforeIn($state);

		return $notBefore !== null && $this->getNowTimestamp() >= $notBefore;
	}

	private function getLivingChatIdIn(array $state): ?int
	{
		$chatId = $state[self::STATE_CHAT_ID] ?? null;
		$chatId = is_scalar($chatId) ? (int)$chatId : 0;

		return $chatId > 0 && $this->isChatAlive($chatId) ? $chatId : null;
	}

	private function hidden(string $section, string $reason, ?int $readyAtTs = null): ImageLaunchBannerStateDto
	{
		return new ImageLaunchBannerStateDto(
			show: false,
			section: $section,
			reason: $reason,
			readyAtTs: $readyAtTs,
		);
	}

	private function isUsedIn(array $state): bool
	{
		return (bool)($state[self::STATE_USED] ?? false);
	}

	private function getNotBeforeIn(array $state): ?int
	{
		$value = $state[self::STATE_NOT_BEFORE] ?? null;
		$value = is_scalar($value) ? (int)$value : 0;

		return $value > 0 ? $value : null;
	}

	/**
	 * Writes the terminal mirror back when only the trusted state carries it. Best effort: the caller
	 * has already decided that the announcement stays hidden, and the mirror exists to spare the next
	 * page render the storage read, not to decide anything on its own.
	 */
	private function healUsedMirrorFor(int $userId): void
	{
		if ($this->hasUsedMirrorFor($userId))
		{
			return;
		}

		$this->rememberUsedMirrorFor($userId);
	}

	/**
	 * Idempotent: the state has a single terminal value, so a repeated close writes the same one.
	 *
	 * @throws StateLockException
	 */
	protected function markUsedFor(int $userId): void
	{
		$this->updatePersistentStateFor($userId, static function (array $state): array {
			$state[self::STATE_USED] = true;

			return $state;
		});
		$this->rememberUsedMirrorFor($userId);
	}

	/**
	 * The chat id is written together with the terminal marker: one write, so a repeated click either
	 * sees both or neither and never ends up with a spent one-shot without a chat to return.
	 *
	 * @throws StateLockException
	 */
	protected function markChatOpenedFor(int $userId, int $chatId): void
	{
		$this->updatePersistentStateFor($userId, static function (array $state) use ($chatId): array {
			$state[self::STATE_USED] = true;
			$state[self::STATE_CHAT_ID] = $chatId;

			return $state;
		});
		$this->tryRememberChatOpenedMirrorFor($userId, $chatId);
	}

	/**
	 * Idempotent by contract: the moment the announcement becomes due is written once and a repeated
	 * call gives the stored value back. A later config change must not move it.
	 *
	 * @throws StateLockException
	 */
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
		$this->rememberNotBeforeMirrorFor($userId, $notBefore);

		return $notBefore;
	}

	/**
	 * Serializes every read-modify-write of the user state under one named lock, so concurrent
	 * requests cannot lose each other's keys. A missed lock rejects the mutation instead of risking a
	 * last-writer-wins overwrite: there are no retries and the state stays as it was.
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
		return self::MODULE . '_image_launch_banner_state_' . $userId;
	}

	/**
	 * A lock of its own, held across the chat creation and the state write that follows it. The state
	 * lock cannot serve here: it is taken inside that write, and its unlock would end the protection
	 * of the whole transition midway.
	 */
	protected function lockOpenChatFor(int $userId): bool
	{
		return $this->connectionPool->getConnection()->lock(
			$this->getOpenChatLockNameFor($userId),
			self::LOCK_TIMEOUT,
		);
	}

	protected function unlockOpenChatFor(int $userId): void
	{
		$this->connectionPool->getConnection()->unlock($this->getOpenChatLockNameFor($userId));
	}

	private function getOpenChatLockNameFor(int $userId): string
	{
		return self::MODULE . '_image_launch_banner_open_chat_' . $userId;
	}

	protected function getPersistentStateFor(int $userId, bool $masterOnly = false): array
	{
		return $this->fetchPersistentStateFor($userId, $masterOnly);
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

		return is_array($state) ? $state : [];
	}

	private function savePersistentStateFor(int $userId, array $state): void
	{
		$this->persistentStorage->set($this->getPersistentStateKeyFor($userId), $state, self::STATE_TTL_SECONDS);
	}

	private function getPersistentStateKeyFor(int $userId): string
	{
		return self::STATE_KEY_PREFIX . $userId;
	}

	protected function hasUsedMirrorFor(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MODULE, self::OPTION_IMAGE_BANNER_USED, 'N', $userId) === 'Y'
			|| $this->getCompletionMirrorFor($userId) !== null
		;
	}

	protected function getLivingCompletionMirrorChatIdFor(int $userId): ?int
	{
		$completion = $this->getCompletionMirrorFor($userId);
		$chatId = is_scalar($completion[self::STATE_CHAT_ID] ?? null)
			? (int)$completion[self::STATE_CHAT_ID]
			: 0
		;

		return $chatId > 0 && $this->isChatAlive($chatId) ? $chatId : null;
	}

	protected function rememberChatOpenedMirrorFor(int $userId, int $chatId): void
	{
		$this->setUserOption(
			$userId,
			self::OPTION_IMAGE_BANNER_COMPLETION,
			json_encode([
				self::STATE_USED => true,
				self::STATE_CHAT_ID => $chatId,
			], JSON_THROW_ON_ERROR),
		);
	}

	private function tryRememberChatOpenedMirrorFor(int $userId, int $chatId): void
	{
		try
		{
			$this->rememberChatOpenedMirrorFor($userId, $chatId);

			return;
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
		}

		try
		{
			$this->setUserOption($userId, self::OPTION_IMAGE_BANNER_USED, 'Y');
		}
		catch (\Throwable $throwable)
		{
			$this->logFailure($userId, $throwable);
		}
	}

	private function getCompletionMirrorFor(int $userId): ?array
	{
		$value = \CUserOptions::GetOption(self::MODULE, self::OPTION_IMAGE_BANNER_COMPLETION, '', $userId);
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		try
		{
			$completion = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
		}
		catch (\JsonException)
		{
			return null;
		}

		return is_array($completion) && ($completion[self::STATE_USED] ?? false) === true
			? $completion
			: null
		;
	}

	protected function rememberUsedMirrorFor(int $userId): void
	{
		$this->rememberMirror($userId, self::OPTION_IMAGE_BANNER_USED, 'Y');
	}

	protected function getNotBeforeMirrorFor(int $userId): ?int
	{
		$value = (int)\CUserOptions::GetOption(self::MODULE, self::OPTION_IMAGE_BANNER_NOT_BEFORE, 0, $userId);

		return $value > 0 ? $value : null;
	}

	protected function rememberNotBeforeMirrorFor(int $userId, int $notBefore): void
	{
		$this->rememberMirror($userId, self::OPTION_IMAGE_BANNER_NOT_BEFORE, (string)$notBefore);
	}

	/**
	 * Mirrors are hints of the bootstrap predicate only, so a failed mirror write is logged and
	 * skipped: it must never fail, or roll back, the trusted state transition it follows.
	 */
	private function rememberMirror(int $userId, string $option, string $value): void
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

	protected function isImageLaunchBannerEnabled(): bool
	{
		return Option::get(self::MODULE, self::OPTION_ENABLED, 'N') === 'Y';
	}

	protected function getPortalZone(): string
	{
		return PortalDetails::getPortalZone();
	}

	protected function isBitrixGptAvailableFor(int $userId): bool
	{
		$bitrixGptAvailabilityResolver = $this->bitrixGptAvailabilityResolver;

		return $bitrixGptAvailabilityResolver($userId);
	}

	protected function isImageDrawingAvailable(): bool
	{
		$imageDrawingAvailabilityResolver = $this->imageDrawingAvailabilityResolver;

		return $imageDrawingAvailabilityResolver();
	}

	protected function canCreateCopilotChat(int $userId): bool
	{
		if (!Loader::includeModule('im'))
		{
			return false;
		}

		return \Bitrix\Im\V2\Permission::canDoGlobalAction(
			$userId,
			\Bitrix\Im\V2\Permission\GlobalAction::CreateChat,
			['TYPE' => \Bitrix\Im\V2\Chat::IM_TYPE_COPILOT],
		);
	}

	protected function isChatAlive(int $chatId): bool
	{
		return $this->chatExistenceChecker->isAlive($chatId);
	}

	/**
	 * The chat is created with the bot message turned off: the announcement opens the conversation
	 * with the request of the person, and the action only supplies the title of the chat.
	 */
	protected function createOnboardingChat(int $userId): int
	{
		return $this->chatResolutionService->resolveWithoutEntity(
			$userId,
			new ChatContextDto(),
			$this->imageLaunchBannerAction,
			postInitialMessage: false,
		)->chatId;
	}

	protected function rollbackOnboardingChat(int $chatId): void
	{
		$this->chatResolutionService->rollbackCreatedChat($chatId);
	}

	/**
	 * Publishes the ready request the way an incoming message of the person is published: the agent
	 * answers it and draws. The marker that keeps the agent silent for a scheduled run has no place
	 * here - with it the chat would stay without an answer.
	 */
	protected function postPrompt(int $userId, int $chatId): int
	{
		return ImBot::createUserMessage($userId, $chatId, $this->getPromptText(), null, self::GENERATION_SOURCE);
	}

	protected function getPromptText(): string
	{
		return (string)Loc::getMessage('AIASSISTANT_IMAGE_LAUNCH_BANNER_PROMPT');
	}

	protected function isMainBannerShownFor(int $userId): bool
	{
		return \CUserOptions::GetOption(self::MODULE, self::OPTION_MAIN_BANNER_SHOWN, 'N', $userId) === 'Y';
	}

	/**
	 * The single audience split of the announcement. The timestamp is written for new shows of the
	 * main promo popup only, so a shown marker without it is the audience this announcement is meant
	 * for, and any value at all means an employee who came after it and is out of scope.
	 */
	protected function hasMainBannerShownAtFor(int $userId): bool
	{
		$value = \CUserOptions::GetOption(self::MODULE, self::OPTION_MAIN_BANNER_SHOWN_AT, '', $userId);

		return trim((string)$value) !== '';
	}

	/**
	 * The file announcement goes first, but only while it is still ahead of this employee: the answer
	 * belongs to the file announcement itself, because the switch of the portal and the terminal
	 * mirror say nothing about an employee the file announcement is never shown to. Such an employee
	 * has no way to finish it, and waiting for that would keep the image announcement hidden forever.
	 */
	protected function isFileBannerPendingFor(int $userId): bool
	{
		$fileBannerPendingResolver = $this->fileBannerPendingResolver;

		return $fileBannerPendingResolver($userId);
	}

	/** Zero switches the pause off: the announcement becomes due at once instead of a day later. */
	protected function getDelaySeconds(): int
	{
		$value = (int)Option::get(self::MODULE, self::OPTION_DELAY_SECONDS, (string)self::DEFAULT_DELAY_SECONDS);

		return max(0, $value);
	}

	protected function getNowTimestamp(): int
	{
		return time();
	}

	protected function logFailure(int $userId, \Throwable $throwable): void
	{
		$this->tracedLogger->error($throwable, ['userId' => $userId]);
	}
}
