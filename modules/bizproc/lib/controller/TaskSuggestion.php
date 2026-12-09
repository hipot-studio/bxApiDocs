<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Controller;

use Bitrix\Bizproc\Internal\Config\SimilarTasksSuggestionFeature;
use Bitrix\Bizproc\Internal\Service\TaskSuggestion\SimilarTaskFinder;
use Bitrix\Bizproc\Internal\Service\TaskSuggestion\SuggestionPreferenceService;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;

/**
 * The offer to finish the tasks of the queue that expect the same decision as the one just finished.
 *
 * Only the queue of the caller is read: the identifier of the user is never accepted from the request but
 * taken from the current user, the way the batch execution does it, and both selections of the finder are
 * bound to the performers of the task by `TASK_USERS.USER_ID`. That predicate is what keeps the queue of
 * one person out of the offer of another, and no right over tasks is asked on top of it:
 * `TaskAccessService::checkDoTasks()` by its own design lets an administrator and a head of department
 * through for somebody else's tasks, so asking it of the caller about themselves would refuse nobody while
 * reading as the thing that keeps the two queues apart.
 *
 * The set of the answer is a snapshot of the moment it was made and is promised to be nothing more: the
 * existing batch execution checks every task of it again, one by one.
 *
 * The three actions that write the preference take no identifier of a user either, and they ask no right
 * over tasks: the mark they leave is the answer of the person about their own offers and touches no data
 * but their own row, while a right over tasks that came and went would leave someone unable to bring back
 * the offers they had turned off.
 */
class TaskSuggestion extends Base
{
	public const ERROR_CODE_DISABLED = 'BIZPROC_TASK_SUGGESTION_DISABLED';
	public const ERROR_CODE_INVALID_TYPE_KEY = 'BIZPROC_TASK_SUGGESTION_INVALID_TYPE_KEY';
	public const ERROR_CODE_RATE_LIMITED = 'BIZPROC_TASK_SUGGESTION_RATE_LIMITED';

	/** the formula of the similarity gives an md5 digest */
	private const TYPE_KEY_PATTERN = '/^[0-9a-f]{32}$/D';

	private const ACTION_GET = 'get';
	private const ACTION_REFUSE = 'refuse';
	private const ACTION_RESET = 'reset';
	private const ACTION_ENABLE = 'enable';

	/**
	 * How often the action may be called. The order of the checks alone guarantees nothing cheap, since a
	 * made-up type key finds no row in the history of refusals and so walks the whole queue every time:
	 * the window bounds how many times that work is repeated, while the cost of one call is bounded by
	 * the safety stop of the finder (SimilarTaskFinder::CANDIDATE_READ_LIMIT).
	 *
	 * One call belongs to one finished task, so the window is far above what a person reaches by hand.
	 *
	 * The price of the order: the window is charged before the early exit on the history of refusals, so
	 * calls about a type whose offers are silenced spend it too, cheap as those calls are. Charged after
	 * that exit, the window would bound nothing until the history has been read, and any number of calls
	 * would cost that read.
	 */
	private const RATE_LIMIT_WINDOW_SECONDS = 60;
	private const RATE_LIMIT_REQUESTS_PER_WINDOW = 30;

	/**
	 * The window of an action that writes the preference. Every one of the three is a rare answer of a
	 * person by hand - a refusal of an offer, the reset a finished bulk run leaves behind, the return of
	 * the offers - so a minute of them is out of reach of a hand and well within reach of a script: the
	 * refusal writes rows of a table the whole portal shares, and the return asked for no type at all is
	 * a deletion over every row of the caller.
	 */
	public const WRITE_RATE_LIMIT_REQUESTS_PER_WINDOW = 20;

	/**
	 * Types one reset may name at once - a bound on the request and on nothing else. A run that leaves
	 * more types behind than this is not refused: the client hands them over in several calls, so this
	 * number is free to stand on its own and needs to agree with no number of any other layer.
	 *
	 * What it is for is the request itself: the set is read into a filter of a deletion, and a caller
	 * naming types by the thousand is no person finishing their queue.
	 */
	public const RESET_TYPE_KEYS_LIMIT = 100;

	private const RATE_LIMIT_KEY_PREFIX = 'bizproc.task_suggestion.rate.';

	private ?StorageInterface $rateLimitStorage;
	private ?SuggestionPreferenceService $preferenceService = null;

	public function __construct(?Request $request = null, ?StorageInterface $rateLimitStorage = null)
	{
		parent::__construct($request);

		$this->rateLimitStorage = $rateLimitStorage;
	}

	/**
	 * The method of an action is a part of its contract, and a contract is a description; what holds it on
	 * the server is the prefilter below. Every action that writes the preference of the user is bound to
	 * POST by it, the reading one too - the whole surface of the feature is asked the same way.
	 */
	public function configureActions(): array
	{
		$configureActions = parent::configureActions();

		foreach ([self::ACTION_GET, self::ACTION_REFUSE, self::ACTION_RESET, self::ACTION_ENABLE] as $action)
		{
			$configureActions[$action] = [
				'+prefilters' => [
					new ActionFilter\HttpMethod([ActionFilter\HttpMethod::METHOD_POST]),
				],
			];
		}

		return $configureActions;
	}

	/**
	 * @param string $typeKey the similarity key of the finished task, as the row of the list describes it
	 * @param string $workflowId the process the finished task belonged to
	 * @param int $taskId the finished task itself, so that it is never offered back as company to itself
	 * @return array{suggestion: array{typeKey: string, totalCount: int, taskIds: int[],
	 *         workflowIdByTaskId: \stdClass, isTruncated: bool, isCountApproximate: bool}|null}|null
	 */
	public function getAction(string $typeKey, string $workflowId, int $taskId): ?array
	{
		if (!$this->checkFeatureEnabled())
		{
			return null;
		}

		if (!$this->checkTypeKey($typeKey) || !$this->checkWorkflowId($workflowId) || !$this->checkTaskId($taskId))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();

		if (!$this->checkRateLimit(self::ACTION_GET, $currentUserId, self::RATE_LIMIT_REQUESTS_PER_WINDOW))
		{
			return null;
		}

		if (!$this->getPreferenceService()->isSuggestionAllowed($currentUserId, $typeKey))
		{
			// the same answer the user gets when the queue holds nothing compatible: a type the offers are
			// silenced for is none of the business of the client. Costs the single row of the history and
			// no reading of the queue at all, however long that queue is
			return ['suggestion' => null];
		}

		$found = (new SimilarTaskFinder())->find($currentUserId, $typeKey, $workflowId, $taskId);
		if ($found['total'] <= 0)
		{
			return ['suggestion' => null];
		}

		return [
			'suggestion' => [
				'typeKey' => $typeKey,
				'totalCount' => $found['total'],
				'taskIds' => $found['taskIds'],
				// cast and not the array itself: json_encode writes an empty array as a list, and the client
				// reading the process of a task would get [] where the contract promises an object
				'workflowIdByTaskId' => (object)$found['workflowIdByTaskId'],
				'isTruncated' => $found['total'] > count($found['taskIds']),
				// the count is a lower bound and not an exact number when the reading of the queue hit the
				// safety stop of the finder: the client then says "at least N" instead of "N"
				'isCountApproximate' => $found['isCountApproximate'],
			],
		];
	}

	/**
	 * Counts the refusal of the user against this type of task.
	 *
	 * @param string $typeKey the similarity key of the offer that was refused
	 * @return array{isDisabled: bool, hasDisabledSuggestionTypes: bool}|null `isDisabled` is whether this
	 *         refusal has turned the offers of the type off, which is what the client tells the user how
	 *         to bring them back by
	 */
	public function refuseAction(string $typeKey): ?array
	{
		if (!$this->checkFeatureEnabled() || !$this->checkTypeKey($typeKey))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();
		if (!$this->checkRateLimit(self::ACTION_REFUSE, $currentUserId, self::WRITE_RATE_LIMIT_REQUESTS_PER_WINDOW))
		{
			return null;
		}

		$isDisabled = $this->getPreferenceService()->refuse($currentUserId, $typeKey);

		return ['isDisabled' => $isDisabled] + $this->entryPointState($currentUserId);
	}

	/**
	 * Forgets the refusals of the types after the user has run their tasks in a batch.
	 *
	 * The whole set travels in one call, the way the batch execution takes its tasks. A bulk run of a
	 * mixed selection covers one type per template among the tasks it performed, and a call per type
	 * would spend the window of the action on a single run: everything past the twentieth would be
	 * refused, and the history those calls were to forget would stay behind - unseen, because the offer
	 * is proactive and its client says nothing about a refusal of the server.
	 *
	 * @param string[] $typeKeys the similarity keys of the tasks performed, each of them once
	 * @return array{hasDisabledSuggestionTypes: bool}|null
	 */
	public function resetAction(array $typeKeys): ?array
	{
		if (!$this->checkFeatureEnabled() || !$this->checkTypeKeys($typeKeys))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();
		if (!$this->checkRateLimit(self::ACTION_RESET, $currentUserId, self::WRITE_RATE_LIMIT_REQUESTS_PER_WINDOW))
		{
			return null;
		}

		$this->getPreferenceService()->reset($currentUserId, array_values(array_unique($typeKeys)));

		return $this->entryPointState($currentUserId);
	}

	/**
	 * Brings the offers back by the will of the user.
	 *
	 * @param string|null $typeKey the type to bring the offers of back; every refused type when not given
	 * @return array{hasDisabledSuggestionTypes: bool}|null
	 */
	public function enableAction(?string $typeKey = null): ?array
	{
		if (!$this->checkFeatureEnabled() || !$this->checkTypeKey($typeKey))
		{
			return null;
		}

		$currentUserId = $this->getCurrentUserId();
		if (!$this->checkRateLimit(self::ACTION_ENABLE, $currentUserId, self::WRITE_RATE_LIMIT_REQUESTS_PER_WINDOW))
		{
			return null;
		}

		$this->getPreferenceService()->enable($currentUserId, $typeKey);

		return $this->entryPointState($currentUserId);
	}

	/**
	 * What the entry point bringing the offers back is drawn by, read after the write of the action and
	 * from the very method the list of the processes draws it by: the parameters of that component are
	 * the state the page starts with, and every write of the preference may turn it over.
	 *
	 * @return array{hasDisabledSuggestionTypes: bool}
	 */
	private function entryPointState(int $userId): array
	{
		return ['hasDisabledSuggestionTypes' => $this->getPreferenceService()->hasDisabledTypes($userId)];
	}

	private function checkFeatureEnabled(): bool
	{
		if (SimilarTasksSuggestionFeature::isEnabled())
		{
			return true;
		}

		// refused on the server and not answered with an empty offer: a portal the feature is off on does
		// not serve its surface at all
		$this->addError(
			new Error(
				Loc::getMessage('BIZPROC_CONTROLLER_TASK_SUGGESTION_ERROR_DISABLED'),
				self::ERROR_CODE_DISABLED
			)
		);

		return false;
	}

	/**
	 * A key that was not given at all stands for every type of the user and is taken as such by `enable`
	 * alone. A key that was given is checked by its form, an empty one included: an empty string is not a
	 * key, and widening it into "every type" would turn a mistake of the client into the loss of every
	 * mark the user has left.
	 */
	private function checkTypeKey(?string $typeKey): bool
	{
		if ($typeKey === null || preg_match(self::TYPE_KEY_PATTERN, $typeKey) === 1)
		{
			return true;
		}

		$this->addInvalidFormError();

		return false;
	}

	/**
	 * The set of a reset, checked as a whole and key by key. An empty set is refused rather than taken as
	 * "nothing to do": the client sends the types of a run that performed something, and a set that came
	 * empty is a client that lost them on the way, not a run without types.
	 *
	 * The ceiling is counted over the set as it arrived, before the repetitions of it are dropped: what
	 * it bounds is the request, and a caller sending the same key a thousand times is no closer to a
	 * bulk run of a person than one sending a thousand different ones.
	 */
	private function checkTypeKeys(array $typeKeys): bool
	{
		if ($typeKeys === [] || count($typeKeys) > self::RESET_TYPE_KEYS_LIMIT)
		{
			$this->addInvalidFormError();

			return false;
		}

		foreach ($typeKeys as $typeKey)
		{
			if (!is_string($typeKey) || preg_match(self::TYPE_KEY_PATTERN, $typeKey) !== 1)
			{
				$this->addInvalidFormError();

				return false;
			}
		}

		return true;
	}

	private function checkWorkflowId(string $workflowId): bool
	{
		if (\CBPRuntime::isValidWorkflowId($workflowId))
		{
			return true;
		}

		$this->addInvalidFormError();

		return false;
	}

	/** Checked by its form alone: the task is not read here, it is a value the selection excludes. */
	private function checkTaskId(int $taskId): bool
	{
		if ($taskId > 0)
		{
			return true;
		}

		$this->addInvalidFormError();

		return false;
	}

	private function addInvalidFormError(): void
	{
		$this->addError(
			new Error(
				Loc::getMessage('BIZPROC_CONTROLLER_TASK_SUGGESTION_ERROR_INVALID_TYPE_KEY'),
				self::ERROR_CODE_INVALID_TYPE_KEY
			)
		);
	}

	private function getCurrentUserId(): int
	{
		return (int)$this->getCurrentUser()->getId();
	}

	private function getPreferenceService(): SuggestionPreferenceService
	{
		return $this->preferenceService ??= new SuggestionPreferenceService();
	}

	private function checkRateLimit(string $action, int $userId, int $requestsPerWindow): bool
	{
		if ($this->claimRateLimitWindow($action, $userId, $requestsPerWindow))
		{
			return true;
		}

		$this->addError(
			new Error(
				Loc::getMessage('BIZPROC_CONTROLLER_TASK_SUGGESTION_ERROR_RATE_LIMITED'),
				self::ERROR_CODE_RATE_LIMITED
			)
		);

		return false;
	}

	/**
	 * Takes one call of the window of the user, or refuses when the window is spent. The read and the
	 * write are not one operation, so two calls arriving at the very same moment may both take the same
	 * place of the window; the bound is a coarse one and costs an extra call at most.
	 *
	 * Every action counts a window of its own: the offers are asked about after every finished task and
	 * refused far more rarely, so one window shared by the two would let the ordinary reading spend the
	 * answer of the person - and a window per action bounds the cost of every one of them by itself.
	 */
	private function claimRateLimitWindow(string $action, int $userId, int $requestsPerWindow): bool
	{
		$storage = $this->getRateLimitStorage();
		$key = self::RATE_LIMIT_KEY_PREFIX . $action . '.' . $userId;
		$now = time();

		$window = $storage->get($key);
		$startedAt = is_array($window) ? (int)($window['startedAt'] ?? 0) : 0;
		$spent = is_array($window) ? (int)($window['spent'] ?? 0) : 0;

		if ($startedAt <= 0 || $now - $startedAt >= self::RATE_LIMIT_WINDOW_SECONDS)
		{
			$startedAt = $now;
			$spent = 0;
		}

		if ($spent >= $requestsPerWindow)
		{
			return false;
		}

		$storage->set(
			$key,
			['startedAt' => $startedAt, 'spent' => $spent + 1],
			max(1, self::RATE_LIMIT_WINDOW_SECONDS - ($now - $startedAt))
		);

		return true;
	}

	private function getRateLimitStorage(): StorageInterface
	{
		return $this->rateLimitStorage
			??= ServiceLocator::getInstance()->get(PersistentStorageInterface::class)
		;
	}
}
