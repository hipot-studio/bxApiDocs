<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service;

use Bitrix\AiAssistant\Analytics\AnalyticsService;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Config\TooltipGate;
use Bitrix\AiAssistant\Facade\TracedLogger;
use Bitrix\AiAssistant\Trigger\Enum\ModulesEnum;
use Bitrix\AiAssistant\Trigger\Enum\ProgressStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\RestartStatusEnum;
use Bitrix\AiAssistant\Trigger\Enum\UrlMatchTypeEnum;
use Bitrix\AiAssistant\Trigger\Repository\ModuleRepository;
use Bitrix\AiAssistant\Trigger\Repository\ProgressRepository;
use Bitrix\AiAssistant\Trigger\Repository\RestartRepository;
use Bitrix\AiAssistant\Trigger\Repository\TriggerRepository;
use Bitrix\AiAssistant\Trigger\Service\Dto\TriggerInitDto;
use Bitrix\AiAssistant\Trigger\Service\Dto\WelcomeAnalyticsContextDto;
use Bitrix\AiAssistant\Widget\Service\HintService;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Type\DateTime;

class RunnerService extends BaseService
{
	/** @var int Specifies the time at which a trigger will end if there is no end event for the trigger. */
	protected const TIME_FOR_CANCELLED = 60 * 60;

	protected const NAME_FOR_LOCK_TRIGGER_START = 'aiassistant_init_trigger_for_user';

	public const WELCOME_TRIGGER_CODES = ['aiassistant.first-msg', 'aiassistant.first-msg-mobile'];

	// Per-user one-shot marker (CUserOptions): a terminal welcome outcome stops
	// subsequent page hits from re-querying the DB.
	private const WELCOME_RESOLVED_OPTION = 'welcome_trigger_resolved';
	private const WELCOME_REGISTRATION_RETRY_CACHE_TTL = 60;
	private const WELCOME_REGISTRATION_RETRY_CACHE_ID_PREFIX = 'welcome_trigger_registration_retry_v1_';
	private const WELCOME_REGISTRATION_RETRY_CACHE_DIR = '/aiassistant/welcome_trigger_registration_retry/';

	public const MODULE_NAME = 'aiassistant';
	public const USER_OPTION_LAST_TOOLTIP_SHOWN_AT = 'last_tooltip_shown_at';

	private const OPTION_NAME_TOOLTIP_COOLDOWN_SECONDS = 'tooltip_cooldown_seconds';
	private const DEFAULT_TOOLTIP_COOLDOWN_SECONDS = 24 * 60 * 60;

	/** @var int Time start work */
	protected int $timeStart = 0;

	private bool $welcomeRetryPending = false;

	public function __construct(
		protected TriggerRepository $triggerRepository,
		protected ProgressRepository $progressRepository,
		protected ModuleRepository $moduleRepository,
		protected RestartRepository $restartRepository,
		protected HintService $hintService,
		protected TracedLogger $tracedLogger,
	) {
	}

	protected function isActiveAiAssistant(): bool
	{
		/*
		 * Channel levels are checked before the per-user lock and the trigger selection query, so a
		 * portal with a closed channel pays for neither on a page ping. A portal with an open channel
		 * still pays both, even while every tooltip below stays closed by its own option: whether a
		 * tooltip is allowed is a per-code question, and the launch banners run through this runner
		 * without belonging to the hierarchy at all. The denial stays silent: this runs for every
		 * user on every ping, so analytics would carry no signal here.
		 */
		if (!TooltipGate::getInstance()->resolveChannelDecision()->allowed)
		{
			return false;
		}

		return parent::isActiveAiAssistant();
	}

	public function registerBackgroundTriggerActivation(string $url = ''): void
	{
		$userId = (int)CurrentUser::get()->getId();

		try
		{
			$this->scheduleBackgroundJob('initTriggerForUserWithValidation', $userId, $url);
		}
		catch (\Throwable $throwable)
		{
			$this->tracedLogger->error($throwable);
		}

		$this->tracedLogger->info('Background job added for user: ' . $userId);
	}

	public function shouldInitWelcomeForUser(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$feature = Feature::getInstance();
		if (!$feature->isWelcomeMessageEnabled() || !$feature->isBitrixGptV2Available())
		{
			return false;
		}

		if ($this->isWelcomeResolvedFor($userId) || $this->isWelcomeRegistrationRetryDelayed($userId))
		{
			return false;
		}

		return $this->getAudienceClassifier()->isCutoffConfigured();
	}

	protected function scheduleBackgroundJob(string $method, int $userId, string $url): void
	{
		Application::getInstance()->addBackgroundJob(
			[$this, $method],
			[$userId, $url],
		);
	}

	/**
	 * Isolated entry point of the welcome branch (BitrixGPT Agent V2): starts only
	 * the first-msg family for the new audience. The legacy gate and the tooltip
	 * cooldown deliberately do not apply here; the only allowed way to start a
	 * welcome trigger is this method (same per-user lock as initTriggerForUser).
	 *
	 * The client calls this method only after IM handlers are registered and Pull
	 * is online or the bounded Pull wait expires. A terminal outcome is remembered
	 * per user and short-circuits the classifier query and the lock.
	 */
	public function initWelcomeTriggerForUser(int $userId, string $url = ''): ?int
	{
		if (!$this->shouldInitWelcomeForUser($userId))
		{
			return null;
		}

		$audienceClassifier = $this->getAudienceClassifier();

		if (!$audienceClassifier->isNewAudience($userId))
		{
			// A valid old-audience classification never changes (the dates are
			// fixed, the cutoff is set once): terminal. An invalid classification
			// (unknown portal/user dates) may become valid later - no marker.
			if ($audienceClassifier->isOldAudience($userId))
			{
				$this->markWelcomeResolvedFor($userId);
			}

			return null;
		}

		// New CRM portals are fully owned by the CRM team: no welcome from us.
		// The portal creation date and the registration preset are immutable,
		// so this outcome is terminal as well.
		if ($audienceClassifier->isNewPortal() && $audienceClassifier->isCrmRegistrationTarget())
		{
			$this->markWelcomeResolvedFor($userId);

			return null;
		}

		if (!$this->acquireTriggerStartLock($userId))
		{
			return null;
		}

		try
		{
			return $this->initWelcomeTriggerForUserUnderLock($userId, $url);
		}
		finally
		{
			$this->releaseTriggerStartLock($userId);
		}
	}

	private function initWelcomeTriggerForUserUnderLock(int $userId, string $url): ?int
	{
		$this->timeStart = (new DateTime())->getTimestamp();
		$this->welcomeRetryPending = false;

		$currentTrigger = $this->progressRepository->getCurrentTriggerForUser($userId);
		if (!$this->canRunNewTrigger($currentTrigger))
		{
			$this->delayWelcomeRegistrationRetry($userId);

			return null;
		}

		$triggers = $this->triggerRepository->getForUserByCodes($userId, self::WELCOME_TRIGGER_CODES);
		if (empty($triggers))
		{
			// An empty selection has two causes. While the triggers are not
			// registered or accessible yet (the registration agent lags behind
			// the module update), retry on a later hit - no marker. Once they
			// are registered and accessible, the only remaining exclusion is
			// the user's own progress (the first-msg family has no restart
			// rule), so the welcome already happened in some form: terminal.
			if ($this->triggerRepository->hasAvailableForUserByCodes($userId, self::WELCOME_TRIGGER_CODES))
			{
				$this->markWelcomeResolvedFor($userId);
			}
			else
			{
				$this->delayWelcomeRegistrationRetry($userId);
			}

			return null;
		}

		$triggerInitDTOs = $this->buildTriggerInitDTOs($triggers, $userId, ModulesEnum::ALL, $url);
		foreach ($triggerInitDTOs as $triggerInitDto)
		{
			$triggerInitDto->markAsWelcomeRun();
		}
		$analyticsContext = WelcomeAnalyticsContextDto::fromActivationUrl($url);

		$skippedTransiently = false;
		foreach ($triggerInitDTOs as $triggerInitDto)
		{
			if (!$triggerInitDto->shouldStart())
			{
				// URL-based skip may pass on another page: not a terminal outcome.
				$skippedTransiently = true;
				continue;
			}

			$progressId = $this->runTrigger($triggerInitDto, analyticsContext: $analyticsContext);
			if ($progressId !== null)
			{
				$this->markWelcomeResolvedFor($userId);

				return $progressId;
			}

			if ($this->welcomeRetryPending)
			{
				$this->delayWelcomeRegistrationRetry($userId);

				return null;
			}
		}

		// A fully walked non-empty list is terminal: every candidate either
		// started earlier or was rejected (both leave a progress row that
		// excludes it from the next selection). The user lock case returns
		// before this.
		if (!$skippedTransiently && !$this->welcomeRetryPending)
		{
			$this->markWelcomeResolvedFor($userId);
		}

		return null;
	}

	protected function isWelcomeResolvedFor(int $userId): bool
	{
		return \CUserOptions::GetOption('aiassistant', self::WELCOME_RESOLVED_OPTION, 'N', $userId) === 'Y';
	}

	protected function markWelcomeResolvedFor(int $userId): void
	{
		\CUserOptions::SetOption('aiassistant', self::WELCOME_RESOLVED_OPTION, 'Y', false, $userId);
	}

	protected function isWelcomeRegistrationRetryDelayed(int $userId): bool
	{
		$cache = Cache::createInstance();
		$cacheId = self::WELCOME_REGISTRATION_RETRY_CACHE_ID_PREFIX . $userId;
		$cacheDir = self::WELCOME_REGISTRATION_RETRY_CACHE_DIR . $userId . '/';

		return $cache->initCache(self::WELCOME_REGISTRATION_RETRY_CACHE_TTL, $cacheId, $cacheDir)
			&& $cache->getVars() === true;
	}

	protected function delayWelcomeRegistrationRetry(int $userId): void
	{
		$cache = Cache::createInstance();
		$cacheId = self::WELCOME_REGISTRATION_RETRY_CACHE_ID_PREFIX . $userId;
		$cacheDir = self::WELCOME_REGISTRATION_RETRY_CACHE_DIR . $userId . '/';

		if (!$cache->initCache(self::WELCOME_REGISTRATION_RETRY_CACHE_TTL, $cacheId, $cacheDir)
			&& $cache->startDataCache()
		)
		{
			$cache->endDataCache(true);
		}
	}

	protected function getAudienceClassifier(): AudienceClassifierService
	{
		return ServiceLocator::getInstance()->get(AudienceClassifierService::class);
	}

	public function initTriggerForUserWithValidation(
		int $userId,
		string $url = '',
		string $section = 'unknown',
		string $subSection = 'unknown',
	): ?int
	{
		if (!$this->isActiveAiAssistant())
		{
			return null;
		}

		if ($this->isWithinTooltipCooldown($userId))
		{
			// R-BLOCK-002: a tooltip was shown recently (frequency policy), so this one is blocked.
			try
			{
				$this->getAnalyticsService()->sendTooltipCooldownBlockedEvent($userId, $section, $subSection);
			}
			catch (\Throwable)
			{
				// Analytics must never break the cooldown early-exit.
			}

			return null;
		}

		return $this->initTriggerForUser($userId, $url);
	}

	/**
	 * Init trigger for user by url with blocked next triggers
	 */
	public function initTriggerForUser(int $userId, string $url = ''): ?int
	{
		$module = $this->getModuleByUrl($url);

		if ($module === null)
		{
			$module = ModulesEnum::ALL;
		}

		if (!$this->acquireTriggerStartLock($userId))
		{
			return null;
		}

		$triggerId = $this->initTriggerForUserAndModule($userId, $module, $url);
		$this->releaseTriggerStartLock($userId);

		return $triggerId;
	}

	protected function acquireTriggerStartLock(int $userId): bool
	{
		return Application::getConnection()->lock(static::NAME_FOR_LOCK_TRIGGER_START . $userId);
	}

	protected function releaseTriggerStartLock(int $userId): void
	{
		Application::getConnection()->unlock(static::NAME_FOR_LOCK_TRIGGER_START . $userId);
	}

	public function getTimeForCancelled(): int
	{
		return static::TIME_FOR_CANCELLED;
	}

	public function triggerCheckWithValidation(int $userId, int $progressId, string $url): ?int
	{
		if (empty($userId) || empty($progressId) || !$this->isActiveAiAssistant())
		{
			return null;
		}

		$triggerInitDto = $this->getTriggerInitDtoByProgressId($progressId);

		if ($triggerInitDto !== null && $userId === $triggerInitDto->userId)
		{
			return $this->triggerCheck(
				$triggerInitDto,
				$progressId,
				$url
			);
		}

		return null;
	}

	public function triggerCheck(TriggerInitDto $triggerInitDto, int $progressId, string $url): ?int
	{
		$this->timeStart = (new DateTime())->getTimestamp();

		$currentTrigger = $this->progressRepository->getCurrentTriggerForUser($triggerInitDto->userId);
		if ((int)$currentTrigger['PROGRESS_ID'] === $progressId)
		{
			$newProgressId = $this->runTrigger($triggerInitDto);

			if ($newProgressId !== null)
			{
				return $newProgressId;
			}
		}

		$progressIdNew = $this->initTriggerForUser($triggerInitDto->userId, $url);
		if ($progressIdNew === null)
		{
			$this->hintService->removeHintFromSession($triggerInitDto->userId);
		}

		return $progressIdNew;
	}

	protected function runTrigger(
		TriggerInitDto $triggerInitDto,
		bool $ignoreCheckRun = false,
		?WelcomeAnalyticsContextDto $analyticsContext = null,
	): ?int
	{
		$action = $this->getTriggerActionByClassName(
			$triggerInitDto->classAction,
			$triggerInitDto->moduleName
		);
		if ($action === null)
		{
			if ($triggerInitDto->isWelcomeRun())
			{
				$this->welcomeRetryPending = true;
			}

			return null;
		}

		/*
		 * The gate goes before shouldRun(): shouldRunAction() of an action may inactivate the
		 * portal-wide trigger row or reject the trigger for the user, so a denial must not reach
		 * those writes. A denial here also creates no progress record and consumes no attempt.
		 *
		 * Welcome runs are exempt: a welcome run of a first-msg trigger sends a direct chat
		 * message and never produces a tooltip, so the tooltip gate does not apply (same
		 * reasoning that keeps launch banner codes out of TooltipTriggerRegistry). The welcome
		 * path is gated by its own switches: V2, welcome flag and the audience classifier.
		 */
		if (
			!$triggerInitDto->isWelcomeRun()
			&& !$this->isTooltipAllowedForTrigger($action::getCode())
		)
		{
			return null;
		}

		$action->setWelcomeRun($triggerInitDto->isWelcomeRun());
		$action->setContext($analyticsContext);

		try
		{
			if (!$ignoreCheckRun && !$action->shouldRun($triggerInitDto))
			{
				return null;
			}

			$progressId = $this->progressRepository->start($triggerInitDto);

			if ($progressId === null)
			{
				if ($triggerInitDto->isWelcomeRun())
				{
					$this->welcomeRetryPending = true;
				}

				return null;
			}

			$runResult = $action->run($triggerInitDto->userId, $progressId);

			if (!$runResult)
			{
				if ($action->shouldRetryAfterFailure())
				{
					$this->progressRepository->delete($progressId);
					$this->welcomeRetryPending = true;

					return null;
				}

				$this->progressRepository->setProgress($progressId, ProgressStatusEnum::Cancelled);

				return null;
			}

			if ($triggerInitDto->getRestartRuleEnum())
			{
				$this->restartRepository->update(
					$triggerInitDto,
					$this->timeStart,
					RestartStatusEnum::InProgress
				);
			}

			$action->afterRun($triggerInitDto, $progressId);

			return $progressId;
		}
		finally
		{
			$action->setContext(null);
			$action->setWelcomeRun(false);
		}
	}

	/**
	 * @param array{
	 *     ENABLE_USER_LOCK: bool,
	 *     USER_LOCK_TIME: int,
	 *     USER_ID: int,
	 *     PROGRESS_ID: int,
	 *     ID_TRIGGER: int,
	 *     CLASS_FOR_WORK: string,
	 *     MODULE_NAME: string,
	 *     DATE_START: DateTime,
	 *     STATUS: int|string
	 * } $currentTrigger
	 */
	protected function canRunNewTrigger(array $currentTrigger): bool
	{
		if (empty($currentTrigger['STATUS']))
		{
			return true;
		}

		$dateTimeStart = $currentTrigger['DATE_START']->getTimestamp();

		if ($this->isUserLocked($currentTrigger, $dateTimeStart))
		{
			return false;
		}

		if ($this->isInProgressStatus((int)$currentTrigger['STATUS']))
		{
			return $this->handleInCancelStatus($currentTrigger, $dateTimeStart);
		}

		return true;
	}

	/**
	 * @return TriggerInitDto[]
	 */
	protected function getTriggerInitDTOs(int $userId, ModulesEnum $module, string $url = ''): array
	{
		return $this->buildTriggerInitDTOs(
			$this->triggerRepository->getForUser($userId, $module),
			$userId,
			$module,
			$url
		);
	}

	/**
	 * @return TriggerInitDto[]
	 */
	protected function buildTriggerInitDTOs(array $triggers, int $userId, ModulesEnum $module, string $url = ''): array
	{
		if (empty($triggers))
		{
			return [];
		}

		$result = [];
		$triggerIdsForCheckConcurrencyLock = [];
		$triggerIdsForCheckUrls = [];
		foreach ($triggers as $triggerData)
		{
			$triggerId = (int)$triggerData['ID'];
			if (!empty($result[$triggerId]))
			{
				continue;
			}

			$initDto = $this->getTriggerInitDtoFromData($triggerId, $triggerData, $userId);

			if ($initDto->getUrlMatchTypeEnum() !== UrlMatchTypeEnum::DoNotCompare)
			{
				$triggerIdsForCheckUrls[$triggerId] = true;
			}

			if (
				!empty($triggerData['ENABLE_CONCURRENCY_LOCK'])
				&& !empty($triggerData['CONCURRENCY_LOCK_TIME'])
			)
			{
				$triggerIdsForCheckConcurrencyLock[] = $triggerId;
			}

			$result[$triggerId] = $initDto;
		}

		[$result, $triggerIdsForCheckUrls] = $this->blockingStart(
			$result,
			$triggerIdsForCheckConcurrencyLock,
			$triggerIdsForCheckUrls,
			$userId
		);

		if ($triggerIdsForCheckUrls === null)
		{
			return $result;
		}

		return $this->blockingStartByUrlMatchType(
			$result,
			$this->getModulesByTriggerId(
				array_keys($triggerIdsForCheckUrls), $module
			),
			$url
		);
	}

	/**
	 * @param array{
	 *     CLASS_FOR_WORK: string,
	 *     MODULE_NAME: string,
	 *     CONCURRENCY_LOCK_TIME: int|null,
	 *     RESTART_FIRST_START: DateTime,
	 *     RESTART_LAST_UPDATE: DateTime,
	 *     RESTART_RULE: string,
	 *     PRIORITY: string,
	 *     RESTART_TIME_VALUE: int,
	 *     URL_MATCH_TYPE: string,
	 * } $triggerData
	 */
	protected function getTriggerInitDtoFromData(int $triggerId, array $triggerData, int $userId): TriggerInitDto
	{
		$initDto = $this->getTriggerInitDto(
			$triggerId,
			$triggerData['CLASS_FOR_WORK'],
			$triggerData['MODULE_NAME'],
			$userId,
			ProgressStatusEnum::Empty->value
		);

		if (!empty($triggerData['CONCURRENCY_LOCK_TIME']))
		{
			$initDto->setConcurrencyLockTime((int)$triggerData['CONCURRENCY_LOCK_TIME']);
		}

		if (!empty($triggerData['RESTART_RULE']) && !empty($triggerData['RESTART_TIME_VALUE']))
		{
			$rule = $this->getRuleFromString($triggerData['RESTART_RULE']);
			if ($rule !== null)
			{
				$initDto->setRestartData(
					$rule,
					(int)$triggerData['RESTART_TIME_VALUE']
				);
			}
		}

		if (!empty($triggerData['URL_MATCH_TYPE']))
		{
			$initDto->setUrlMatchType($triggerData['URL_MATCH_TYPE']);
		}

		if (!empty($triggerData['PRIORITY']))
		{
			$initDto->setPriority((int)$triggerData['PRIORITY']);
		}

		return $initDto;
	}

	/**
	 * @param TriggerInitDto[] $triggerInitDTOs
	 * @param list<array{TRIGGER_ID:string, MODULE:string, URL:string|null}> $modulesByTriggerId
	 * @param string $url
	 * @return TriggerInitDto[]
	 */
	protected function blockingStartByUrlMatchType(
		array $triggerInitDTOs,
		array $modulesByTriggerId,
		string $url
	): array
	{
		if (empty($modulesByTriggerId))
		{
			return $triggerInitDTOs;
		}

		$urlWithoutDigits = $this->getUrlWithoutDigits($url);

		foreach ($modulesByTriggerId as $triggerId => $modulesForTrigger)
		{
			if (!array_key_exists($triggerId, $triggerInitDTOs))
			{
				continue;
			}

			$triggerInitDto = $triggerInitDTOs[$triggerId];

			if (
				!$triggerInitDto->shouldStart()
				|| $triggerInitDto->getUrlMatchTypeEnum() === UrlMatchTypeEnum::DoNotCompare
			)
			{
				continue;
			}

			$triggerInitDto->blockStart();

			foreach ($modulesForTrigger as $moduleData)
			{
				$urlInModule = $moduleData['URL'] ?? '';
				if (empty($urlInModule))
				{
					continue;
				}

				if ($triggerInitDto->getUrlMatchTypeEnum() === UrlMatchTypeEnum::Exact)
				{
					if ($urlInModule === $url)
					{
						$triggerInitDto->enableStart();
						break;
					}
				}

				if ($triggerInitDto->getUrlMatchTypeEnum() === UrlMatchTypeEnum::IgnoreDigits)
				{
					if ($urlInModule === $urlWithoutDigits)
					{
						$triggerInitDto->enableStart();
						break;
					}
				}
			}
		}

		return $triggerInitDTOs;
	}

	/**
	 * @param int[] $triggerIdsForCheckUrls
	 * @return list<array{TRIGGER_ID:string, MODULE:string, URL:string|null}>
	 */
	protected function getModulesByTriggerId(array $triggerIdsForCheckUrls, ModulesEnum $modulesEnum): array
	{
		$modules = $this->moduleRepository->getModulesByTriggerIds(
			$triggerIdsForCheckUrls,
			$modulesEnum
		);

		if (empty($modules))
		{
			return [];
		}

		$modulesByTriggerId = [];
		foreach ($modules as $moduleData)
		{
			$triggerIdInModule = (int)$moduleData['TRIGGER_ID'];
			if (!array_key_exists($triggerIdInModule, $modulesByTriggerId))
			{
				$modulesByTriggerId[$triggerIdInModule] = [];
			}

			$modulesByTriggerId[$triggerIdInModule][] = $moduleData;
		}

		return $modulesByTriggerId;
	}

	/**
	 * @param TriggerInitDto[] $triggerInitDTOs
	 * @param int[] $triggerIdsForCheckConcurrencyLock
	 * @param int[] $triggerIdsForCheckUrls
	 * @return array{TriggerInitDto[], int[]}
	 */
	protected function blockingStart(
		array $triggerInitDTOs,
		array $triggerIdsForCheckConcurrencyLock,
		array $triggerIdsForCheckUrls,
		int $userId
	): array
	{
		$progressData = $this->getProgressData(
			$this->progressRepository->getDataForBlockedUsers(
				$triggerIdsForCheckConcurrencyLock,
				$userId
			),
		);

		foreach ($triggerInitDTOs as $triggerInitDto)
		{
			$timeBlocked = $triggerInitDto->getConcurrencyLockTime();
			$progressForTrigger = $progressData[$triggerInitDto->triggerId] ?? [];
			$startTimestamp = $progressForTrigger['startTimestamp'] ?? 0;
			$userIdInProgress = $progressForTrigger['userId'] ?? 0;

			if ($timeBlocked !== null && !empty($startTimestamp) && $userIdInProgress !== $userId)
			{
				$timeStart = $timeBlocked + $startTimestamp;
				if ($timeStart >= $this->timeStart)
				{
					$triggerInitDto->blockStart();

					if (!empty($triggerIdsForCheckUrls[$triggerInitDto->triggerId]))
					{
						unset($triggerIdsForCheckUrls[$triggerInitDto->triggerId]);
					}
				}
			}
		}

		return [$triggerInitDTOs, $triggerIdsForCheckUrls];
	}

	/**
	 * @param list<array{
	 *        STATUS: int|string,
	 *        DATE_START: DateTime,
	 *        TRIGGER_ID: int|string,
	 *        USER_ID: int|string
	 * }> $data
	 */
	protected function getProgressData(array $data): array
	{
		$result = [];

		foreach ($data as $triggerProgress)
		{
			$triggerId = (int)$triggerProgress['TRIGGER_ID'];
			$result[$triggerId] = [
				'startTimestamp' => $triggerProgress['DATE_START']->getTimestamp(),
				'status' => (int)$triggerProgress['STATUS'],
				'userId' => (int)$triggerProgress['USER_ID'],
			];
		}

		return $result;
	}

	private function isUserLocked(array $trigger, int $startTime): bool
	{
		return !empty($trigger['ENABLE_USER_LOCK'])
			&& !empty($trigger['USER_LOCK_TIME'])
			&& (($startTime + (int)$trigger['USER_LOCK_TIME']) > $this->timeStart);
	}

	private function isWithinTooltipCooldown(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		$cooldown = (int)Option::get(
			self::MODULE_NAME,
			self::OPTION_NAME_TOOLTIP_COOLDOWN_SECONDS,
			self::DEFAULT_TOOLTIP_COOLDOWN_SECONDS,
		);

		if ($cooldown <= 0)
		{
			return false;
		}

		$lastShownAt = (int)\CUserOptions::GetOption(
			self::MODULE_NAME,
			self::USER_OPTION_LAST_TOOLTIP_SHOWN_AT,
			0,
			$userId,
		);

		return $lastShownAt > 0 && (time() - $lastShownAt) < $cooldown;
	}

	/*
	 * The denial stays silent: it happens on every activation for every selected trigger, before
	 * shouldRun() tells whether the trigger would have shown at all, so the count would follow the
	 * number of page pings rather than the number of affected users. Blocks on the show path are
	 * reported by HintService::showHint().
	 */
	private function isTooltipAllowedForTrigger(string $triggerCode): bool
	{
		return TooltipGate::getInstance()->resolveDecision($triggerCode)->allowed;
	}

	private function isInProgressStatus(int $status): bool
	{
		return in_array(
			$status,
			[
				ProgressStatusEnum::InProgress->value,
				ProgressStatusEnum::Started->value
			],
			true
		);
	}

	/**
	 * @param array{
	 *     USER_ID: int,
	 *     PROGRESS_ID: int,
	 *     ID_TRIGGER: int,
	 *     CLASS_FOR_WORK: string,
	 *     MODULE_NAME: string,
	 *     STATUS: int,
	 * } $trigger
	 */
	private function handleInCancelStatus(array $trigger, int $startTime): bool
	{
		if ($this->timeStart < $startTime + $this->getTimeForCancelled())
		{
			return false;
		}

		$this->getChangeStatusService()->cancelled(
			$this->getTriggerInitDto(
				(int)$trigger['ID_TRIGGER'],
				$trigger['CLASS_FOR_WORK'] ?? '',
				$trigger['MODULE_NAME'] ?? '',
				(int)$trigger['USER_ID'],
				(int)$trigger['STATUS']
			),
			(int)$trigger['PROGRESS_ID']
		);

		return true;
	}

	protected function getChangeStatusService(): ChangeStatusService
	{
		return ServiceLocator::getInstance()->get(ChangeStatusService::class);
	}

	protected function getAnalyticsService(): AnalyticsService
	{
		return ServiceLocator::getInstance()->get(AnalyticsService::class);
	}

	public function initTriggerForUserAndModule(int $userId, ModulesEnum $module, string $url): ?int
	{
		$this->timeStart = (new DateTime())->getTimestamp();
		$currentTrigger = $this->progressRepository->getCurrentTriggerForUser($userId);
		if (!$this->canRunNewTrigger($currentTrigger))
		{
			return null;
		}

		$triggerInitDTOs = $this->getTriggerInitDTOs($userId, $module, $url);

		if (empty($triggerInitDTOs))
		{
			return null;
		}

		foreach ($triggerInitDTOs as $triggerInitDto)
		{
			if (!$triggerInitDto->shouldStart())
			{
				continue;
			}

			$progressId = $this->runTrigger($triggerInitDto);
			if ($progressId !== null)
			{
				return $progressId;
			}
		}

		return null;
	}
}
