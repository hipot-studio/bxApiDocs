<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Controller;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Model\Approval\RuleSetUserTable;
use Bitrix\Bizproc\Internal\Repository\Approval\RuleSetRepository;
use Bitrix\Bizproc\Internal\Service\Approval\Ai\RuleDraftService;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\AiScope;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\ConditionGroup;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Rule;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\RateLimitLock;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\SuggestionService;
use Bitrix\Bizproc\Public\Service\Approval\RuleSetAccessService;
use Bitrix\Main\Application;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\HttpMethod;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Request;

Loc::loadMessages(__FILE__);

/**
 * Settings of the automatic approval: the own set of rules of the employee, the sets their heads handed
 * them, the two personal switches and the hand-out of a set to direct subordinates.
 *
 * Nothing of the request is trusted here. The logic, the outcome, the operator and the scope of the AI
 * condition are closed lists, and this is the place they are checked: further in they travel as plain
 * strings inside the DTO. A document type arrives signed, as everywhere in the module, so its name
 * cannot be written into the request - and the signature is not taken for a right to the type either:
 * a type is asked about the employee every time it comes back {@see self::readDocumentType()}, so the
 * fields of an entity they may not be shown are out of reach whoever hands them the signature.
 *
 * The own set is addressed by the owner alone - no action takes the id of a set to read or write it -
 * so a foreign set is out of reach by the shape of the contract, and {@see RuleSetAccessService} guards
 * what is left: the hand-out, its removal and the write to a set that already exists.
 *
 * A set drafted by the model out of a description is checked here too, by the very lists and limits
 * above: the answer of the model is a draft for the employee to read and save, and it gets no more
 * trust than what the employee types themselves.
 */
final class ApprovalRules extends Base
{
	public const ERROR_CODE_FEATURE_DISABLED = 'BIZPROC_APPROVAL_RULES_FEATURE_DISABLED';
	public const ERROR_CODE_AI_DISABLED = 'BIZPROC_APPROVAL_RULES_AI_DISABLED';
	public const ERROR_CODE_ACCESS_DENIED = 'BIZPROC_APPROVAL_RULES_ACCESS_DENIED';
	public const ERROR_CODE_INVALID_VALUE = 'BIZPROC_APPROVAL_RULES_INVALID_VALUE';
	public const ERROR_CODE_DRAFT_FAILED = 'BIZPROC_APPROVAL_RULES_DRAFT_FAILED';
	public const ERROR_CODE_DRAFT_UNREADABLE = 'BIZPROC_APPROVAL_RULES_DRAFT_UNREADABLE';
	public const ERROR_CODE_INCOMPLETE_SET = 'BIZPROC_APPROVAL_RULES_INCOMPLETE_SET';
	public const ERROR_CODE_RATE_LIMITED = 'BIZPROC_APPROVAL_RULES_RATE_LIMITED';

	public const LOGIC = ['AND', 'OR'];
	public const OUTCOMES = ['APPROVE', 'REJECT', 'MANUAL'];
	public const CONDITION_KINDS = [Condition::KIND_FIELD, Condition::KIND_AI];

	/** the operators that need no value beside them */
	public const PRESENCE_OPERATORS = [Condition::OPERATOR_EMPTY, Condition::OPERATOR_NOT_EMPTY];

	// which of the closed list of Condition::OPERATORS suits which kind of field
	private const EQUALITY_OPERATORS = [Condition::OPERATOR_EQUAL, Condition::OPERATOR_NOT_EQUAL];
	private const ORDER_OPERATORS = [
		Condition::OPERATOR_GREATER,
		Condition::OPERATOR_GREATER_OR_EQUAL,
		Condition::OPERATOR_LESS,
		Condition::OPERATOR_LESS_OR_EQUAL,
	];
	private const TEXT_OPERATORS = [
		Condition::OPERATOR_CONTAINS,
		Condition::OPERATOR_NOT_CONTAINS,
		Condition::OPERATOR_REGEXP,
	];

	private const WRITE_METHODS = [\Bitrix\Main\Engine\ActionFilter\HttpMethod::METHOD_POST];

	// the payload of a set lives in one JSON column, so its size is bounded where it arrives
	public const MAX_RULES = 50;
	public const MAX_GROUPS = 10;
	public const MAX_CONDITIONS = 20;
	public const MAX_TEXT_LENGTH = 1000;
	public const MAX_FIELD_LENGTH = 255;
	public const MAX_NAME_LENGTH = 255;

	/**
	 * The description a set is drafted from. It is not part of the set and is bounded on its own: this
	 * is what a prompt to the model may carry, and a description is written in sentences rather than in
	 * the words of a single condition.
	 */
	public const MAX_DRAFT_TEXT_LENGTH = 4000;

	/**
	 * How many times a minute an employee may ask for suggestions, and as many times for the reconciliation of
	 * the answer of the model - each action in a window of its own. One call reads up to
	 * SuggestionService::MAX_DOCUMENTS documents and may queue a question to the model, while a person presses
	 * the button a couple of times at most.
	 */
	public const SUGGEST_RATE_LIMIT = 5;
	private const RATE_LIMIT_WINDOW_SECONDS = 60;
	private const RATE_LIMIT_KEY_PREFIX = 'bizproc.approval_rules.rate.';
	private const ACTION_SUGGEST = 'suggest';
	private const ACTION_RECONCILE = 'reconcileSuggestions';

	private ?AvailabilityService $availability = null;
	private ?RuleSetRepository $repository = null;
	private ?RuleDraftService $draftService = null;
	private ?RuleSetAccessService $access = null;
	private ?StorageInterface $rateLimitStorage;
	private RateLimitLock $rateLimitLock;

	/** @var array<string, array<string, string>> base type of every field, by the key of the document type */
	private array $fieldTypesCache = [];

	/**
	 * Where in the set the reading of it stands, as the refusals of it are addressed: the index of the
	 * rule and, inside it, of the group and of the condition. Null everywhere else, and that is the
	 * difference the editor goes by - an error that names a rule is shown on its card, an error that
	 * names none is about the set as a whole and reaches the employee as a notification (SDD P1.T3).
	 *
	 * Every index counts from zero and over the list as the request carried it. The rules are stored in
	 * the order the employee gave them {@see self::readSort()}, but an address is for the editor to find
	 * its own card by, so it is the place in the request and never the order of the reading.
	 *
	 * @var array{ruleIndex: int, groupIndex: int|null, conditionIndex: int|null}|null
	 */
	private ?array $readingAddress = null;

	/**
	 * @param StorageInterface|null $rateLimitStorage where the windows of the calls are counted; the persistent
	 *                                                storage of the portal unless a test hands its own
	 * @param RateLimitLock|null $rateLimitLock the lock a window is spent under; the named lock of the database
	 *                                          unless a test hands its own
	 */
	public function __construct(
		?Request $request = null,
		?StorageInterface $rateLimitStorage = null,
		?RateLimitLock $rateLimitLock = null,
	)
	{
		parent::__construct($request);

		$this->rateLimitStorage = $rateLimitStorage;
		$this->rateLimitLock = $rateLimitLock ?? new RateLimitLock();
	}

	/**
	 * @param string|null $documentType signed document type the fields are asked for; without it the
	 *                                  answer carries no fields and the employee picks the type first.
	 *                                  A signature that is not ours is a request to refuse; a type the
	 *                                  employee may not see costs the answer its fields alone
	 */
	public function getAction(?string $documentType = null): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		$fields = [];
		if ((string)$documentType !== '')
		{
			$type = $this->unsignDocumentType((string)$documentType);
			if ($type === null)
			{
				return null;
			}

			// a type that is not the employee's to see costs them its fields and nothing else: the set,
			// the switches and the sets handed from above are not about the type, and an editor that got
			// none of them has nothing to show at all
			if ($this->access()->canOperateDocumentType($type))
			{
				$fields = $this->presentFields($type);
			}
		}

		$ownSet = $this->repository()->getOwnSet($userId);

		return [
			'set' => $ownSet === null ? null : $this->presentSet($ownSet, withAssignments: true),
			'isAiEnabled' => $this->availability()->isAiEnabled(),
			'userSwitch' => $this->availability()->isEnabledForUser($userId),
			'notifySwitch' => $this->availability()->isNotifyEnabled($userId),
			'assignedSets' => array_map(
				fn(RuleSet $set) => $this->presentSet($set),
				$this->actingAssignedSets($userId),
			),
			'fields' => $fields,
		];
	}

	/**
	 * Writes the own set of the employee whole: the rules that arrive replace the rules that were there.
	 * A set that fails a single check is not written at all, so a refused rule never leaves the set half
	 * changed.
	 *
	 * @param int $ruleCount how many rules the editor sent. A set travels as the fields of a form, and a
	 *                       form longer than the max_input_vars of the portal is cut short by php
	 *                       silently: the tail of the request simply does not arrive, and a set cut on
	 *                       the boundary of a rule passes every check below as a set of its own. The
	 *                       editor sends this number as the last field of the form, so it is the first
	 *                       thing a cut request loses: the default matches no number of rules at all, and
	 *                       the absence of the field is therefore refused here, by the message of the
	 *                       module, and not by the binder of the kernel, whose complaint about a missing
	 *                       parameter is untranslated and reaches the employee as it is. A set written
	 *                       half way approves what the employee narrowed it to refuse.
	 * @param array $rules the set with nothing in it is the set the employee emptied, and a form cannot
	 *                     spell an empty list: it leaves no field of that name behind at all
	 * @param string $isActive the switch of the set as the form spells it; see {@see self::readSwitch()}
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function saveAction(string $name, int $ruleCount = -1, array $rules = [], string $isActive = 'Y'): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		if ($ruleCount !== count($rules))
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_CONTROLLER_APPROVAL_RULES_INCOMPLETE_SET') ?? '',
				self::ERROR_CODE_INCOMPLETE_SET,
			));

			return null;
		}

		$name = trim($name);
		if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH)
		{
			$this->addError(ErrorMessage::PARAM_REQUIRED->getError(
				['#NAME#' => 'name'],
				self::ERROR_CODE_INVALID_VALUE,
			));

			return null;
		}

		$stored = $this->repository()->getOwnSet($userId);
		if ($stored?->id !== null && !(new RuleSetAccessService($userId))->canEditSet($stored->id))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

			return null;
		}

		$readRules = $this->readRules($rules, $stored);
		if ($readRules === null)
		{
			return null;
		}

		$result = $this->repository()->save(new RuleSet(
			id: $stored?->id,
			ownerId: $userId,
			name: $name,
			isActive: $this->readSwitch($isActive),
			rules: $readRules,
		));

		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['setId' => (int)$result->getData()['id']];
	}

	/**
	 * @param string $enabled the switch as the form spells it; see {@see self::readSwitch()}
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function setUserSwitchAction(string $enabled): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		$on = $this->readSwitch($enabled);
		$this->availability()->setUserSwitch($userId, $on);

		return ['enabled' => $on];
	}

	/**
	 * @param string $enabled the switch as the form spells it; see {@see self::readSwitch()}
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function setNotifySwitchAction(string $enabled): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		$on = $this->readSwitch($enabled);
		$this->availability()->setNotifySwitch($userId, $on);

		return ['enabled' => $on];
	}

	/**
	 * The direct subordinates the set may be handed to. The very same check runs again when a task of
	 * theirs is parsed, so a hand-out made today stops acting by itself once the employee leaves.
	 */
	public function getAssignableAction(): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		return ['userIds' => (new RuleSetAccessService($userId))->getDirectSubordinates()];
	}

	#[HttpMethod(self::WRITE_METHODS)]
	public function assignAction(int $setId, array $userIds): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		$access = new RuleSetAccessService($userId);
		if (!$access->canEditSet($setId))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

			return null;
		}

		$ids = $this->readUserIds($userIds);
		foreach ($ids as $id)
		{
			if (!$access->canAssignTo($id))
			{
				$this->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

				return null;
			}
		}

		$result = $this->repository()->assign($setId, $ids, $userId);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['setId' => $setId, 'userIds' => $ids];
	}

	/**
	 * Subordination is not asked for here: a hand-out that lost it is exactly the one the head comes to
	 * remove, and a check would leave the row where nobody can reach it.
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function unassignAction(int $setId, array $userIds): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		if (!(new RuleSetAccessService($userId))->canEditSet($setId))
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

			return null;
		}

		$ids = $this->readUserIds($userIds);
		$result = $this->repository()->unassign($setId, $ids);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return ['setId' => $setId, 'userIds' => $ids];
	}

	/**
	 * Sends a description of the approval habits of the employee to the model and answers with the hash
	 * of the queue job it went into.
	 *
	 * A draft cannot be answered right away: the model replies elsewhere, and the form waits for that
	 * reply on the pull channel of the ai module - the events `onQueueJobExecute` and `onQueueJobFail`
	 * with this very hash. Nothing is remembered in between: a draft nobody came back for costs nothing.
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function draftFromTextAction(string $text, string $documentType): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0 || !$this->checkAiEnabled())
		{
			return null;
		}

		$text = trim($text);
		if ($text === '')
		{
			$this->addError(ErrorMessage::PARAM_REQUIRED->getError(
				['#NAME#' => 'text'],
				self::ERROR_CODE_INVALID_VALUE,
			));

			return null;
		}

		if (mb_strlen($text) > self::MAX_DRAFT_TEXT_LENGTH)
		{
			$this->addInvalidValue('text', mb_strlen($text));

			return null;
		}

		$type = $this->readDocumentType($documentType);
		if ($type === null)
		{
			return null;
		}

		$drafted = $this->draftService()->draft($text, $this->presentFields($type, withOptions: true), $userId);
		if (!$drafted->isSuccess())
		{
			$this->addError($this->draftRefusal($drafted->getError()));

			return null;
		}

		return ['hash' => (string)$drafted->getData()['hash']];
	}

	/**
	 * Reads the answer the form received from the model into a draft of a set, in the shape the form
	 * sends to {@see self::saveAction()}.
	 *
	 * The answer comes back to the server instead of being read in the browser because the closed lists
	 * and the limits of a set live here: a field the document type does not declare, an operator its
	 * type does not allow, an outcome or a scope outside the list are dropped before the employee is
	 * shown anything. Nothing is written - the employee edits the draft and saves it themselves.
	 *
	 * @param array $answer what the pull event of the ai module carried, handed back whole: the model
	 *                      answers elsewhere, and the event wraps its completion in fields of its own
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	public function normalizeDraftAction(array $answer, string $documentType): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0 || !$this->checkAiEnabled())
		{
			return null;
		}

		$type = $this->readDocumentType($documentType);
		if ($type === null)
		{
			return null;
		}

		$draft = $this->draftService()->normalize($answer, $this->presentFields($type, withOptions: true));
		if ($draft === null)
		{
			$this->addError(ErrorMessage::GET_DATA_ERROR->getError([], self::ERROR_CODE_DRAFT_UNREADABLE));

			return null;
		}

		$signed = \CBPDocument::signDocumentType($type);

		return [
			'draft' => [
				'name' => $draft['name'] === '' ? $this->ownSetName($userId) : $draft['name'],
				'isActive' => true,
				'rules' => array_map(
					static function (array $rule) use ($signed): array {
						// every drafted rule is about the document type the description was written for
						$rule['documentType'] = $signed;

						return $rule;
					},
					$draft['rules'],
				),
			],
		];
	}

	/**
	 * Rules the own manual decisions of the employee on approval tasks of the type suggest. Nothing is written:
	 * the rules go to the form as a draft, and the employee saves them with the rest of the set.
	 *
	 * The type is asked about the employee strictly: unlike {@see self::saveAction()}, a type their own set
	 * already carries passes no easier, because the suggestions read the documents of the type, and a set says
	 * nothing about the right to read them today. The session is closed before the documents are read, so a
	 * long reading does not hold the other requests of the employee.
	 *
	 * @param string $documentType the signed document type the form is open for
	 * @return array{status: string, rules: list<array{rule: array, basis: int}>, package: string|null,
	 *         hash: string|null}|null the rules in the format of save, each with the number of decisions behind
	 *         it; the signed package of the candidates and the hash of the question to the model, for
	 *         {@see self::reconcileSuggestionsAction()}
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	#[CloseSession]
	public function suggestAction(string $documentType): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0)
		{
			return null;
		}

		$type = $this->readDocumentType($documentType);
		if ($type === null || !$this->checkRateLimit(self::ACTION_SUGGEST, $userId))
		{
			return null;
		}

		$suggested = $this->suggestionService()->suggest(
			$userId,
			new DocumentComplexType(...$type),
			$this->presentFields($type),
		);
		$suggested['rules'] = $this->presentSuggestions($suggested['rules']);

		return $suggested;
	}

	/**
	 * Keeps of the answer of the model only the rules that reduce to the candidates of the package, with the
	 * values of the candidates in place of their labels. Nothing is written.
	 *
	 * The package is trusted only when it was signed for this very employee and type and is still fresh; the
	 * candidates in it are what the labels of the answer are read by.
	 *
	 * @param array $answer what the pull event of the ai module carried, handed back whole
	 * @param string $documentType the signed document type the suggestions were made for
	 * @param string $package the package the suggestions answered with
	 * @return array{rules: list<array{rule: array, basis: int}>}|null an empty list when nothing of the answer
	 *         reduces to the candidates: the form keeps the candidates of the statistics then
	 *
	 * The session is closed before the window of the calls is taken: on MySQL 5.6 the named lock of the window
	 * would release the lock of a session kept in the database.
	 */
	#[HttpMethod(self::WRITE_METHODS)]
	#[CloseSession]
	public function reconcileSuggestionsAction(array $answer, string $documentType, string $package): ?array
	{
		$userId = $this->authorizedUserId();
		if ($userId <= 0 || !$this->checkAiEnabled())
		{
			return null;
		}

		$type = $this->readDocumentType($documentType);
		if ($type === null || !$this->checkRateLimit(self::ACTION_RECONCILE, $userId))
		{
			return null;
		}

		$rules = $this->suggestionService()->reconcile($userId, new DocumentComplexType(...$type), $package, $answer);
		if ($rules === null)
		{
			$this->addError(ErrorMessage::GET_DATA_ERROR->getError([], self::ERROR_CODE_INVALID_VALUE));

			return null;
		}

		return ['rules' => $this->presentSuggestions($rules)];
	}

	/**
	 * The operators the closed list allows for a field of this base type. The server is the only source
	 * of the list: the editor asks for it with the fields and offers nothing else.
	 *
	 * A text field is ordered too: a document may keep a number in one - the amount of a deal is declared
	 * as a string - and ordering holds for numbers only, so over a word it is simply false.
	 *
	 * @return string[]
	 */
	public static function operatorsOfBaseType(string $baseType): array
	{
		return match ($baseType)
		{
			FieldType::INT, FieldType::DOUBLE, FieldType::DATE, FieldType::DATETIME, FieldType::TIME =>
				array_merge(self::EQUALITY_OPERATORS, self::ORDER_OPERATORS, self::PRESENCE_OPERATORS),
			FieldType::STRING => array_merge(
				self::EQUALITY_OPERATORS,
				self::ORDER_OPERATORS,
				self::TEXT_OPERATORS,
				self::PRESENCE_OPERATORS,
			),
			FieldType::TEXT, FieldType::SELECT, FieldType::INTERNALSELECT, FieldType::USER =>
				array_merge(self::EQUALITY_OPERATORS, self::TEXT_OPERATORS, self::PRESENCE_OPERATORS),
			FieldType::BOOL => array_merge(self::EQUALITY_OPERATORS, self::PRESENCE_OPERATORS),
			default => self::PRESENCE_OPERATORS,
		};
	}

	private function authorizedUserId(): int
	{
		if (!$this->availability()->isEnabledForPortal())
		{
			$this->addError(new Error(
				Loc::getMessage('BIZPROC_CONTROLLER_APPROVAL_RULES_FEATURE_DISABLED') ?? '',
				self::ERROR_CODE_FEATURE_DISABLED,
			));

			return 0;
		}

		$userId = (int)$this->getCurrentUser()?->getId();
		if ($userId <= 0)
		{
			$this->addError(ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED));

			return 0;
		}

		return $userId;
	}

	/**
	 * Whether the AI half of the feature is on. Both actions of the text mode need it: with the flag off
	 * the server neither asks the model nor reads what it once answered.
	 */
	private function checkAiEnabled(): bool
	{
		if ($this->availability()->isAiEnabled())
		{
			return true;
		}

		$this->addAiDisabledError();

		return false;
	}

	/**
	 * Addressed like any other refusal of the set: called while a condition is being read it names that
	 * condition, and called by an action of the text mode it names nothing {@see self::$readingAddress}.
	 */
	private function addAiDisabledError(): void
	{
		$this->addError(new Error(
			Loc::getMessage('BIZPROC_CONTROLLER_APPROVAL_RULES_AI_DISABLED') ?? '',
			self::ERROR_CODE_AI_DISABLED,
			$this->readingAddress,
		));
	}

	/**
	 * The refusal of the model as the employee reads it. A cloud service nobody connected and a limit
	 * that ran out are dead ends the employee can do something about, and only the ai module knows what
	 * to say about them - so its words are passed on as they are, and the common phrase is left for the
	 * refusal nobody worded. The code is the same either way: the form goes by it.
	 */
	private function draftRefusal(?Error $refusal): Error
	{
		$message = trim((string)$refusal?->getMessage());

		return $message === ''
			? ErrorMessage::GET_DATA_ERROR->getError([], self::ERROR_CODE_DRAFT_FAILED)
			: new Error($message, self::ERROR_CODE_DRAFT_FAILED)
		;
	}

	/**
	 * The name a draft carries when the model gave none: the one the employee already named their set
	 * with, because a draft replaces the rules of that same set.
	 */
	private function ownSetName(int $userId): string
	{
		return trim((string)($this->repository()->getOwnSet($userId)?->name ?? ''));
	}

	/**
	 * @return Rule[]|null null when something was refused; the errors are already on the controller
	 */
	private function readRules(array $rules, ?RuleSet $stored): ?array
	{
		if (count($rules) > self::MAX_RULES)
		{
			$this->addInvalidValue('rules', count($rules));

			return null;
		}

		$storedAiConditions = $this->aiConditionsOf($stored);
		$storedDocumentTypes = $this->documentTypesOf($stored);

		$read = [];
		foreach (array_values($rules) as $index => $rule)
		{
			$this->readingAt($index);

			if (!is_array($rule))
			{
				$this->addInvalidValue('rules', $rule);

				return null;
			}

			$readRule = $this->readRule($rule, $index, $storedAiConditions, $storedDocumentTypes);
			if ($readRule === null)
			{
				return null;
			}

			$read[] = $readRule;
		}

		$this->readingAt();

		return $read;
	}

	/**
	 * @param array<string, true> $storedAiConditions
	 * @param array<string, true> $storedDocumentTypes {@see self::documentTypesOf()}
	 */
	private function readRule(
		array $rule,
		int $index,
		array $storedAiConditions,
		array $storedDocumentTypes = [],
	): ?Rule
	{
		$logic = $this->readLogic($rule['logic'] ?? null);
		if ($logic === null)
		{
			return null;
		}

		$outcome = strtoupper(trim((string)($rule['outcome'] ?? '')));
		if (!in_array($outcome, self::OUTCOMES, true))
		{
			$this->addInvalidValue('outcome', $rule['outcome'] ?? null);

			return null;
		}

		$documentType = null;
		$fieldTypes = null;
		if ((string)($rule['documentType'] ?? '') !== '')
		{
			$type = $this->readDocumentType((string)$rule['documentType'], $storedDocumentTypes);
			if ($type === null)
			{
				return null;
			}

			$documentType = implode('@', $type);
			$fieldTypes = $this->fieldTypes($type);
		}

		$groups = $rule['groups'] ?? [];
		if (!is_array($groups) || count($groups) > self::MAX_GROUPS)
		{
			$this->addInvalidValue('groups', is_array($groups) ? count($groups) : $groups);

			return null;
		}

		$readGroups = [];
		foreach (array_values($groups) as $groupIndex => $group)
		{
			$this->readingAt($index, $groupIndex);

			if (!is_array($group))
			{
				$this->addInvalidValue('groups', $group);

				return null;
			}

			$readGroup = $this->readGroup($group, $index, $groupIndex, $fieldTypes, $storedAiConditions);
			if ($readGroup === null)
			{
				return null;
			}

			$readGroups[] = $readGroup;
		}

		$this->readingAt($index);

		return new Rule(
			id: null,
			sort: $this->readSort($rule['sort'] ?? null, $index),
			logic: $logic,
			outcome: $outcome,
			documentType: $documentType,
			groups: $readGroups,
		);
	}

	/**
	 * @param int $ruleIndex the place of the rule this group belongs to in the request, for the address
	 *                       its refusals carry {@see self::$readingAddress}
	 * @param array<string, string>|null $fieldTypes
	 * @param array<string, true> $storedAiConditions
	 */
	private function readGroup(
		array $group,
		int $ruleIndex,
		int $index,
		?array $fieldTypes,
		array $storedAiConditions,
	): ?ConditionGroup
	{
		$logic = $this->readLogic($group['logic'] ?? null);
		if ($logic === null)
		{
			return null;
		}

		$conditions = $group['conditions'] ?? [];
		if (!is_array($conditions) || count($conditions) > self::MAX_CONDITIONS)
		{
			$this->addInvalidValue('conditions', is_array($conditions) ? count($conditions) : $conditions);

			return null;
		}

		$readConditions = [];
		foreach (array_values($conditions) as $conditionIndex => $condition)
		{
			$this->readingAt($ruleIndex, $index, $conditionIndex);

			if (!is_array($condition))
			{
				$this->addInvalidValue('conditions', $condition);

				return null;
			}

			$readCondition = $this->readCondition($condition, $fieldTypes, $storedAiConditions);
			if ($readCondition === null)
			{
				return null;
			}

			$readConditions[] = $readCondition;
		}

		$this->readingAt($ruleIndex, $index);

		return new ConditionGroup(
			sort: $this->readSort($group['sort'] ?? null, $index),
			logic: $logic,
			conditions: $readConditions,
		);
	}

	/**
	 * @param array<string, string>|null $fieldTypes
	 * @param array<string, true> $storedAiConditions
	 */
	private function readCondition(array $condition, ?array $fieldTypes, array $storedAiConditions): ?Condition
	{
		$kind = strtoupper(trim((string)($condition['kind'] ?? 'FIELD')));
		if (!in_array($kind, self::CONDITION_KINDS, true))
		{
			$this->addInvalidValue('kind', $condition['kind'] ?? null);

			return null;
		}

		return $kind === Condition::KIND_AI
			? $this->readAiCondition($condition, $fieldTypes, $storedAiConditions)
			: $this->readFieldCondition($condition, $fieldTypes)
		;
	}

	/**
	 * @param array<string, string>|null $fieldTypes
	 */
	private function readFieldCondition(array $condition, ?array $fieldTypes): ?Condition
	{
		$field = trim((string)($condition['field'] ?? ''));
		if ($field === '' || mb_strlen($field) > self::MAX_FIELD_LENGTH)
		{
			$this->addInvalidValue('field', $condition['field'] ?? null);

			return null;
		}

		if ($fieldTypes !== null && !isset($fieldTypes[$field]))
		{
			$this->addInvalidValue('field', $field);

			return null;
		}

		$operator = strtolower(trim((string)($condition['operator'] ?? '')));
		$allowed = $fieldTypes === null
			? Condition::OPERATORS
			: self::operatorsOfBaseType($fieldTypes[$field])
		;

		if (!in_array($operator, $allowed, true))
		{
			$this->addInvalidValue('operator', $condition['operator'] ?? null);

			return null;
		}

		$value = '';
		if (!in_array($operator, self::PRESENCE_OPERATORS, true))
		{
			$raw = $condition['value'] ?? null;
			if (!is_scalar($raw))
			{
				$this->addInvalidValue('value', $raw);

				return null;
			}

			$value = is_bool($raw) ? ($raw ? 'Y' : 'N') : (string)$raw;
			if (mb_strlen($value) > self::MAX_TEXT_LENGTH)
			{
				$this->addInvalidValue('value', mb_strlen($value));

				return null;
			}
		}

		return new Condition(
			field: $field,
			operator: $operator,
			value: $value,
			kind: Condition::KIND_FIELD,
		);
	}

	/**
	 * An AI condition needs the AI flag - but only a new one does: a condition the set already carries
	 * passes through untouched, so editing the rest of the set on a portal with the flag off does not
	 * quietly erase what the employee wrote while it was on.
	 *
	 * @param array<string, string>|null $fieldTypes
	 * @param array<string, true> $storedAiConditions
	 */
	private function readAiCondition(array $condition, ?array $fieldTypes, array $storedAiConditions): ?Condition
	{
		$question = trim((string)($condition['question'] ?? ''));
		if ($question === '' || mb_strlen($question) > self::MAX_TEXT_LENGTH)
		{
			$this->addInvalidValue('question', $condition['question'] ?? null);

			return null;
		}

		$rawScope = $condition['scope'] ?? null;
		$scope = is_scalar($rawScope) ? AiScope::tryFrom(strtoupper(trim((string)$rawScope))) : null;
		if ($scope === null)
		{
			$this->addInvalidValue('scope', $rawScope);

			return null;
		}

		$fields = [];
		$rawFields = $condition['fields'] ?? [];
		if (!is_array($rawFields) || count($rawFields) > self::MAX_CONDITIONS)
		{
			$this->addInvalidValue('fields', is_array($rawFields) ? count($rawFields) : $rawFields);

			return null;
		}

		foreach ($rawFields as $rawField)
		{
			$field = is_scalar($rawField) ? trim((string)$rawField) : '';
			if ($field === '' || mb_strlen($field) > self::MAX_FIELD_LENGTH)
			{
				$this->addInvalidValue('fields', $rawField);

				return null;
			}

			if ($fieldTypes !== null && !isset($fieldTypes[$field]))
			{
				$this->addInvalidValue('fields', $field);

				return null;
			}

			$fields[] = $field;
		}

		if ($scope === AiScope::FIELDS && !$fields)
		{
			$this->addInvalidValue('fields', $rawFields);

			return null;
		}

		$read = new Condition(
			field: '',
			operator: '',
			value: $question,
			kind: Condition::KIND_AI,
			scope: $scope,
			fields: $scope === AiScope::FIELDS ? $fields : [],
		);

		if (!$this->availability()->isAiEnabled() && !isset($storedAiConditions[$this->aiSignature($read)]))
		{
			$this->addAiDisabledError();

			return null;
		}

		return $read;
	}

	/**
	 * The AI conditions the set carries right now, as a lookup of their signatures.
	 *
	 * @return array<string, true>
	 */
	private function aiConditionsOf(?RuleSet $set): array
	{
		$signatures = [];
		foreach ($set?->rules ?? [] as $rule)
		{
			foreach ($rule->groups as $group)
			{
				foreach ($group->conditions as $condition)
				{
					if ($condition instanceof Condition && $condition->isAi())
					{
						$signatures[$this->aiSignature($condition)] = true;
					}
				}
			}
		}

		return $signatures;
	}

	private function aiSignature(Condition $condition): string
	{
		return (string)json_encode([
			'question' => $condition->getQuestion(),
			'scope' => $condition->scope->value,
			'fields' => array_values($condition->fields),
		]);
	}

	private function readLogic(mixed $logic): ?string
	{
		$read = strtoupper(trim((string)(is_scalar($logic) ? $logic : '')));
		if (!in_array($read, self::LOGIC, true))
		{
			$this->addInvalidValue('logic', $logic);

			return null;
		}

		return $read;
	}

	/**
	 * The order the employee gave. An item that carries no sort of its own is ordered by its place in
	 * the list, so a set that arrives reordered and without sorts is stored reordered.
	 */
	private function readSort(mixed $sort, int $index): int
	{
		return is_numeric($sort) ? (int)$sort : ($index + 1) * 10;
	}

	/**
	 * A switch arrives as a string and nothing else: a form carries no booleans, and the FormData of
	 * the editor spells the off one as an empty string. 'N' is the off value the module writes itself,
	 * so every spelling of off is read and everything else means on.
	 */
	private function readSwitch(string $value): bool
	{
		return !in_array(strtolower(trim($value)), ['n', 'false', '0', ''], true);
	}

	/**
	 * @return int[]
	 */
	private function readUserIds(array $userIds): array
	{
		$ids = [];
		foreach ($userIds as $userId)
		{
			if (is_numeric($userId) && (int)$userId > 0)
			{
				$ids[] = (int)$userId;
			}
		}

		return array_values(array_unique($ids));
	}

	/**
	 * The type a request carries, read out of its signature and asked about the employee.
	 *
	 * The signature alone is no right to the type: it says the type came from the server, and a list of
	 * signed types is handed out to everybody the editor opens for. The fields behind a type are read by
	 * a service that asks about no rights at all, so the type is asked about here - a legitimate
	 * signature does not outlive the access it was given under either.
	 *
	 * @param array<string, true> $allowedTypes types that pass without the question - the ones the set
	 *                                           being written already carries {@see self::documentTypesOf()}
	 * @return string[]|null the complex document type, null when the signature is not ours or the type
	 *                       is not the employee's to see
	 */
	private function readDocumentType(string $signed, array $allowedTypes = []): ?array
	{
		$type = $this->unsignDocumentType($signed);
		if ($type === null)
		{
			return null;
		}

		if (!isset($allowedTypes[implode('@', $type)]) && !$this->access()->canOperateDocumentType($type))
		{
			$this->addError(
				ErrorMessage::ACCESS_DENIED->getError([], self::ERROR_CODE_ACCESS_DENIED, $this->readingAddress),
			);

			return null;
		}

		return $type;
	}

	/**
	 * The type behind the signature, with nothing asked about the employee. A signature that is not ours
	 * is a request nobody legitimately makes, so it is refused here whoever asks; the rights to the type
	 * are the separate question of {@see self::readDocumentType()}.
	 *
	 * @return string[]|null the complex document type
	 */
	private function unsignDocumentType(string $signed): ?array
	{
		$type = \CBPDocument::unSignDocumentType($signed);
		if (!is_array($type) || count($type) !== 3)
		{
			$this->addError(
				ErrorMessage::DOCUMENT_TYPE_ERROR->getError([], self::ERROR_CODE_INVALID_VALUE, $this->readingAddress),
			);

			return null;
		}

		return array_map('strval', array_values($type));
	}

	/**
	 * The document types the own set of the employee already carries.
	 *
	 * The leniency this list gives belongs to the type and not to the rule that brought it: while the
	 * set carries a type, every rule about that type is written without the question of access - the one
	 * that was there and a new one alike. A set whose type the employee has lost would otherwise lock
	 * itself whole: neither its name nor any other rule of it could be saved until they found and
	 * removed the rule nothing tells them about.
	 *
	 * What the list does not do is open anything new. Only the set of this very owner is read, and only a
	 * type it already carries passes: a type the set never had is asked about as before, and the fields
	 * of a type the employee may not see are not given out either way {@see self::getAction()}.
	 *
	 * The same leniency and for the same reason as {@see self::aiConditionsOf()}, which lets a stored AI
	 * condition through on a portal with the model switched off.
	 *
	 * @return array<string, true>
	 */
	private function documentTypesOf(?RuleSet $set): array
	{
		$types = [];
		foreach ($set?->rules ?? [] as $rule)
		{
			if ($rule->documentType !== null && $rule->documentType !== '')
			{
				$types[$rule->documentType] = true;
			}
		}

		return $types;
	}

	/**
	 * @param string[] $documentType
	 * @return array<string, string> base type of every field of the document type, by field id
	 */
	private function fieldTypes(array $documentType): array
	{
		$key = implode('@', $documentType);
		if (isset($this->fieldTypesCache[$key]))
		{
			return $this->fieldTypesCache[$key];
		}

		$types = [];
		foreach ($this->documentFields($documentType) as $id => $field)
		{
			$types[(string)$id] = (string)($field['BaseType'] ?? $field['Type'] ?? FieldType::STRING);
		}

		return $this->fieldTypesCache[$key] = $types;
	}

	/**
	 * @param string[] $documentType
	 */
	private function documentFields(array $documentType): array
	{
		try
		{
			$fields = \CBPRuntime::getRuntime()->getDocumentService()->getDocumentFields($documentType);
		}
		catch (\Throwable)
		{
			$fields = null;
		}

		return is_array($fields) ? $fields : [];
	}

	/**
	 * @param string[] $documentType
	 * @param bool $withOptions whether a field of a list carries its options, code => name: the draft
	 *        from the text needs them, the editor is not given them
	 */
	private function presentFields(array $documentType, bool $withOptions = false): array
	{
		$fields = [];
		foreach ($this->documentFields($documentType) as $id => $field)
		{
			$baseType = (string)($field['BaseType'] ?? $field['Type'] ?? FieldType::STRING);
			$name = trim((string)($field['Name'] ?? ''));

			$presented = [
				'id' => (string)$id,
				'name' => $name === '' ? (string)$id : $name,
				'type' => $baseType,
				'multiple' => (bool)($field['Multiple'] ?? false),
				'operators' => self::operatorsOfBaseType($baseType),
			];

			// only a list keeps its options under the key; other types keep settings there, such as
			// ['COMPANY' => 'Y'] of a crm binding
			$options = $withOptions && $baseType === FieldType::SELECT
				? $this->optionsOf($field['Options'] ?? null)
				: []
			;
			if ($options)
			{
				$presented['options'] = $options;
			}

			$fields[] = $presented;
		}

		return $fields;
	}

	/**
	 * @return array<string, string> code => name of every option a field of a list declares
	 */
	private function optionsOf(mixed $options): array
	{
		if (!is_array($options))
		{
			return [];
		}

		$read = [];
		foreach ($options as $code => $name)
		{
			if (is_scalar($name) && (string)$code !== '')
			{
				$read[(string)$code] = (string)$name;
			}
		}

		return $read;
	}

	private function presentSet(RuleSet $set, bool $withAssignments = false): array
	{
		$presented = [
			'id' => $set->id,
			'ownerId' => $set->ownerId,
			'name' => $set->name,
			'isActive' => $set->isActive,
			'assignedBy' => $set->assignedBy,
			'rules' => array_map(fn(Rule $rule) => $this->presentRule($rule), $set->rules),
		];

		if ($withAssignments && $set->id !== null)
		{
			$presented['assignedTo'] = $this->presentAssignments($set->id, $set->ownerId);
		}

		return $presented;
	}

	private function presentRule(Rule $rule): array
	{
		return [
			'id' => $rule->id,
			'sort' => $rule->sort,
			'logic' => $rule->logic,
			'outcome' => $rule->outcome,
			'documentType' => $this->signDocumentType($rule->documentType),
			'groups' => array_map(
				fn(ConditionGroup $group) => [
					'sort' => $group->sort,
					'logic' => $group->logic,
					'conditions' => array_map(
						fn(Condition $condition) => $this->presentCondition($condition),
						$group->conditions,
					),
				],
				$rule->groups,
			),
		];
	}

	/**
	 * The AI condition travels to the editor and back flat - question, scope, fields - and is kept the
	 * same way: the question in the value of a {@see Condition}, the scope and the fields in properties
	 * of their own. What the client sees does not depend on the names the storage uses.
	 */
	private function presentCondition(Condition $condition): array
	{
		if (!$condition->isAi())
		{
			return [
				'kind' => Condition::KIND_FIELD,
				'field' => $condition->field,
				'operator' => $condition->operator,
				'value' => $condition->value,
			];
		}

		return [
			'kind' => Condition::KIND_AI,
			'question' => $condition->getQuestion(),
			'scope' => $condition->scope->value,
			'fields' => array_values($condition->fields),
		];
	}

	/**
	 * The sets handed to the employee by the heads who still lead them. A hand-out that lost its
	 * subordination decides nothing ({@see \Bitrix\Bizproc\Internal\Service\Approval\RuleChainProvider}),
	 * and its row is left for the head alone to see and remove: the former subordinate is shown neither
	 * the set nor the rules the head keeps writing into it.
	 *
	 * @return RuleSet[]
	 */
	private function actingAssignedSets(int $userId): array
	{
		$heads = [];

		return array_values(array_filter(
			$this->repository()->getAssignedSets($userId),
			static function (RuleSet $set) use ($userId, &$heads): bool {
				$headId = (int)$set->assignedBy;
				if ($headId <= 0)
				{
					return false;
				}

				$heads[$headId] ??= new RuleSetAccessService($headId);

				return $heads[$headId]->canAssignTo($userId);
			},
		));
	}

	/**
	 * Who the set is handed to, and whether the hand-out still acts. A hand-out that lost its
	 * subordination keeps its row on purpose: the head is the one who sees it as void and removes it.
	 */
	private function presentAssignments(int $setId, int $ownerId): array
	{
		$rows = RuleSetUserTable::getList([
			'select' => ['USER_ID'],
			'filter' => ['=SET_ID' => $setId],
			'order' => ['USER_ID' => 'ASC'],
		])->fetchAll();

		if (!$rows)
		{
			return [];
		}

		$access = new RuleSetAccessService($ownerId);

		$assignments = [];
		foreach ($rows as $row)
		{
			$userId = (int)$row['USER_ID'];
			$assignments[] = [
				'userId' => $userId,
				'isSubordinate' => $access->canAssignTo($userId),
			];
		}

		return $assignments;
	}

	private function signDocumentType(?string $documentType): ?string
	{
		if ($documentType === null || $documentType === '')
		{
			return null;
		}

		$parts = explode('@', $documentType);

		return count($parts) === 3 ? \CBPDocument::signDocumentType($parts) : null;
	}

	/**
	 * The refusal of a value, addressed where the reading of the set stands: the editor shows an error
	 * that names a rule on the card of that rule, and an error that names none as a notification about
	 * the set {@see self::$readingAddress}.
	 */
	private function addInvalidValue(string $param, mixed $value): void
	{
		$this->addError(ErrorMessage::INVALID_PARAM_ARG->getError(
			[
				'#PARAM#' => $param,
				'#VALUE#' => is_scalar($value) ? (string)$value : gettype($value),
			],
			self::ERROR_CODE_INVALID_VALUE,
			$this->readingAddress,
		));
	}

	/**
	 * Moves the address the refusals of the set are given, and clears it with no arguments: everything
	 * read outside a rule - the name of the set, its completeness, the rights to it - is about the set
	 * as a whole and names no rule.
	 */
	private function readingAt(?int $ruleIndex = null, ?int $groupIndex = null, ?int $conditionIndex = null): void
	{
		$this->readingAddress = $ruleIndex === null
			? null
			: [
				'ruleIndex' => $ruleIndex,
				'groupIndex' => $groupIndex,
				'conditionIndex' => $conditionIndex,
			]
		;
	}

	/**
	 * The suggested rules in the very shape the form sends to {@see self::saveAction()}: a new rule, so no id.
	 *
	 * @param list<array{rule: array, basis: int}> $suggestions
	 * @return list<array{rule: array, basis: int}>
	 */
	private function presentSuggestions(array $suggestions): array
	{
		return array_map(
			static fn(array $suggestion): array => [
				'rule' => ['id' => null] + $suggestion['rule'],
				'basis' => (int)$suggestion['basis'],
			],
			array_values($suggestions),
		);
	}

	private function checkRateLimit(string $action, int $userId): bool
	{
		if ($this->claimRateLimitWindow($action, $userId))
		{
			return true;
		}

		$this->addError(new Error(
			Loc::getMessage('BIZPROC_CONTROLLER_APPROVAL_RULES_RATE_LIMITED') ?? '',
			self::ERROR_CODE_RATE_LIMITED,
		));

		return false;
	}

	/**
	 * Takes one call of the window of the employee for the action, or refuses when the window is spent. The
	 * window is read and written under a named lock of the database, against the master only, so parallel
	 * calls - the session is closed for the action - take places one by one on any web node; a lock not given
	 * in time is a refusal as well, and the window is then not touched. The lock is released while the pool is
	 * still on the master only: on PostgreSQL the pool does not keep the release off the replicas by itself.
	 */
	private function claimRateLimitWindow(string $action, int $userId): bool
	{
		$key = self::RATE_LIMIT_KEY_PREFIX . $action . '.' . $userId;
		if (!$this->rateLimitLock->acquire($key))
		{
			return false;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->spendRateLimitWindow($key);
		}
		finally
		{
			try
			{
				$this->rateLimitLock->release($key);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
	}

	private function spendRateLimitWindow(string $key): bool
	{
		$storage = $this->rateLimitStorage();
		$now = time();

		$window = $storage->get($key);
		$startedAt = is_array($window) ? (int)($window['startedAt'] ?? 0) : 0;
		$spent = is_array($window) ? (int)($window['spent'] ?? 0) : 0;

		if ($startedAt <= 0 || $now - $startedAt >= self::RATE_LIMIT_WINDOW_SECONDS)
		{
			$startedAt = $now;
			$spent = 0;
		}

		if ($spent >= self::SUGGEST_RATE_LIMIT)
		{
			return false;
		}

		$storage->set(
			$key,
			['startedAt' => $startedAt, 'spent' => $spent + 1],
			max(1, self::RATE_LIMIT_WINDOW_SECONDS - ($now - $startedAt)),
		);

		return true;
	}

	private function rateLimitStorage(): StorageInterface
	{
		return $this->rateLimitStorage ??= ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
	}

	private function suggestionService(): SuggestionService
	{
		return new SuggestionService(draftService: $this->draftService());
	}

	private function availability(): AvailabilityService
	{
		return $this->availability ??= new AvailabilityService();
	}

	/**
	 * The access of the employee the request comes from. Memoized for the request: a set of rules names
	 * its document type once per rule, and every one of them is asked about.
	 */
	private function access(): RuleSetAccessService
	{
		return $this->access ??= new RuleSetAccessService((int)$this->getCurrentUser()?->getId());
	}

	private function repository(): RuleSetRepository
	{
		return $this->repository ??= new RuleSetRepository();
	}

	/**
	 * The service is taken from the locator when something put it there and built here otherwise: the
	 * portal registers no service of its own for it, and this is the seam the tests of the text mode
	 * substitute so that no test reaches the model of a portal.
	 */
	private function draftService(): RuleDraftService
	{
		if ($this->draftService === null)
		{
			$locator = ServiceLocator::getInstance();
			$this->draftService = $locator->has(RuleDraftService::class)
				? $locator->get(RuleDraftService::class)
				: new RuleDraftService()
			;
		}

		return $this->draftService;
	}
}
