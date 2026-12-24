<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Ai;

use Bitrix\AI\Context as AiContext;
use Bitrix\AI\Engine;
use Bitrix\AI\Engine\ResponseFormat;
use Bitrix\AI\Payload\Text;
use Bitrix\AI\Result as AiResult;
use Bitrix\Bizproc\Controller\ApprovalRules;
use Bitrix\Bizproc\Internal\Service\Approval\AvailabilityService;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\AiScope;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\Condition;
use Bitrix\Bizproc\Internal\Service\Approval\Suggestion\Dto\Candidate;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * A set of rules drafted out of a description the employee wrote, and nothing more than a draft: the
 * answer of the model is handed back to the form in the very shape the form sends to `save`, the
 * employee reads it, edits it and saves it themselves (ADR, "Правила из текста").
 *
 * The two halves of the mode are two separate calls because the model answers elsewhere. The question
 * goes into the queue of the ai module, so {@see self::draft()} has no answer to return and answers with
 * the hash of the queue job instead; the answer reaches the form over the pull channel of that module, with
 * the events `ai::onQueueJobExecute` and `ai::onQueueJobFail` carrying that same hash - the channel the
 * client `ai.engine` uses for every queued question. The form then brings the answer back here, and
 * {@see self::normalize()} reads it. Nothing of this is remembered between the two calls: unlike the
 * parsing of a task, a draft nobody came back for costs nothing and the employee keeps what they wrote.
 *
 * The answer of the model gets no more trust than the request of a human. It is read by the closed
 * lists and the limits of {@see ApprovalRules}, which is where `save` checks the form, so a field the
 * document type does not declare, an operator its type does not allow, an outcome or a scope outside
 * the list are dropped before the employee is shown anything - and what is left passes `save` unchanged.
 */
class RuleDraftService
{
	public const CONTEXT_ID = 'approval_rule_draft';
	/** The label of the i-th candidate of a question about candidates is this prefix and i, counted from 1. */
	public const LABEL_PREFIX = 'V';
	/** The most options of one list the question names: a list longer than that is shown cut. */
	public const MAX_PROMPT_OPTIONS = 50;

	/** the operators that compare a list with the code of an option rather than with its printed name */
	private const OPTION_OPERATORS = [Condition::OPERATOR_EQUAL, Condition::OPERATOR_NOT_EQUAL];

	public function __construct(
		private readonly AvailabilityService $availability = new AvailabilityService(),
	)
	{
	}

	/**
	 * Sends the description to the model through the queue.
	 *
	 * @param array<int, array{id: string, name: string, type: string, operators: string[]}> $documentFields
	 *        fields the rules may be written about, as the controller presents them
	 * @return Result data `['hash' => string]`, the hash of the queue job the answer will arrive with.
	 *         A question the queue did not take comes back as a refusal, and the refusal carries the
	 *         error of the ai module whenever that module worded one - an unconnected cloud service is
	 *         a dead end the employee can do something about, and only the module that refused knows
	 *         what to say about it. A refusal nobody worded carries an error with no message.
	 */
	public function draft(string $text, array $documentFields, int $userId): Result
	{
		$text = trim($text);
		if ($text === '' || !$this->availability->isAiEnabled() || !$this->isAiModuleAvailable())
		{
			return self::refusal();
		}

		return $this->queue($this->buildPrompt($text, $documentFields), $userId);
	}

	/**
	 * Asks the model to group the candidates of the statistics into rules, through the same queue as
	 * {@see self::draft()}. The model sees every candidate under the label `Vi`, i being its place in the
	 * list from one, with the field, the base type of that field, the operator, the outcome and the number
	 * of decisions; the value, anything of a document and the ids of the decisions stay on the server
	 * (ADR, "Метки вместо значений"). The answer comes in the format of the text mode with the labels as
	 * the values and is brought back to the candidates by the reconciler of the suggestions.
	 *
	 * @param Candidate[] $candidates in the order the labels are given
	 * @param array<int, array{id: string, name: string, type: string}> $fields fields of the document type,
	 *        as the controller presents them
	 * @return Result data `['hash' => string]` as {@see self::draft()} does, or the same refusal
	 */
	public function draftFromCandidates(array $candidates, array $fields, int $userId): Result
	{
		$candidates = array_values(array_filter(
			$candidates,
			static fn(mixed $candidate): bool => $candidate instanceof Candidate,
		));

		if (!$candidates || !$this->availability->isAiEnabled() || !$this->isAiModuleAvailable())
		{
			return self::refusal();
		}

		return $this->queue($this->buildCandidatePrompt($candidates, $fields), $userId);
	}

	/**
	 * Reads the rules out of the answer the way {@see self::normalize()} does, and checks nothing of them:
	 * the rules of an answer about candidates are checked against the candidates instead.
	 *
	 * @param mixed $answer what the pull event of the ai module carried, as json or as the parsed array
	 * @return array|null the rules as the model wrote them; null when the answer carries none
	 */
	public function readRawRules(mixed $answer): ?array
	{
		return $this->readAnswer($answer)['rules'] ?? null;
	}

	/**
	 * Reads the answer of the model into a draft of a set.
	 *
	 * @param mixed $answer what the pull event of the ai module carried, as json or as the parsed array
	 * @param array<int, array{id: string, name: string, type: string, operators: string[]}> $documentFields
	 * @return array{name: string, rules: array<int, array>}|null null when the answer carries no set at
	 *         all: an empty draft is refused rather than shown
	 */
	public function normalize(mixed $answer, array $documentFields): ?array
	{
		if (!$this->availability->isAiEnabled())
		{
			return null;
		}

		$read = $this->readAnswer($answer);
		if ($read === null)
		{
			return null;
		}

		$operators = $this->operatorsOfFields($documentFields);
		$options = $this->optionsOfFields($documentFields);

		$rules = [];
		foreach (array_slice($read['rules'], 0, ApprovalRules::MAX_RULES) as $rawRule)
		{
			$rule = is_array($rawRule) ? $this->readRule($rawRule, count($rules) + 1, $operators, $options) : null;
			if ($rule !== null)
			{
				$rules[] = $rule;
			}
		}

		return $rules ? ['name' => $read['name'], 'rules' => $rules] : null;
	}

	protected function isAiModuleAvailable(): bool
	{
		return Loader::includeModule('ai');
	}

	/**
	 * The one place the draft talks to the model, and the seam every test of the mode substitutes: an
	 * engine belongs to a portal that hands one out and cannot be built beside it.
	 *
	 * The answer is not waited for here. A cloud engine - the usual case on a portal - queues the
	 * question whatever the `ai.force_queue` option says, and the caller gets the hash of the job the
	 * answer will come with.
	 *
	 * @return Result data `['hash' => string]` of the queue job; a refusal of the engine, with the error
	 *         that engine worded when it worded one
	 */
	protected function queue(string $prompt, int $userId): Result
	{
		$engine = Engine::getByCategory(
			Engine::CATEGORIES['text'],
			new AiContext(VerdictService::MODULE_ID, self::CONTEXT_ID, $userId, ResponseFormat::JSON),
		);

		if ($engine === null || !$engine->isAvailableByAgreement())
		{
			return self::refusal();
		}

		$hash = null;
		$refusal = null;

		$engine
			->setPayload(new Text($prompt))
			->setResponseJsonMode(true)
			->setHistoryState(false)
			->onSuccess(static function (AiResult $result, ?string $queueHash = null) use (&$hash): void {
				$hash = $queueHash;
			})
			->onError(static function (Error $error) use (&$refusal): void {
				$refusal = $error;
			})
		;

		try
		{
			$engine->completionsInQueue();
		}
		catch (\Throwable)
		{
			// the words of an exception are addressed to the developer and not to the employee
			return self::refusal();
		}

		if ($refusal !== null || $hash === null || $hash === '')
		{
			return self::refusal($refusal);
		}

		return (new Result())->setData(['hash' => $hash]);
	}

	/**
	 * The question was not taken. The error of the ai module is passed on as it worded it - it is the
	 * only side that knows why the model was not asked - and a refusal it said nothing about keeps an
	 * error with no message: the caller has nothing to quote and words the refusal itself.
	 */
	private static function refusal(?Error $error = null): Result
	{
		return (new Result())->addError($error ?? new Error(''));
	}

	/**
	 * The request the model answers. The text is not localized on purpose - nobody reads it - and the
	 * two parts that belong to the portal, the description of the employee and the fields of the
	 * document, arrive in their own language.
	 *
	 * @param array<int, array{id: string, name: string, type: string, operators: string[]}> $documentFields
	 */
	private function buildPrompt(string $text, array $documentFields): string
	{
		$fieldLines = [];
		foreach ($documentFields as $field)
		{
			if (!is_array($field) || !is_scalar($field['id'] ?? null))
			{
				continue;
			}

			$id = (string)$field['id'];
			$name = trim((string)($field['name'] ?? ''));
			$operators = is_array($field['operators'] ?? null) ? $field['operators'] : [];

			$fieldLines[] = '- ' . $id
				. ' (' . ($name === '' ? $id : $name) . '): '
				. ($operators ? implode(', ', $operators) : 'no operators allowed')
				. $this->optionsLegend($field['options'] ?? null)
			;
		}

		return implode("\n", [
			'You help an employee turn a description of their approval habits into a set of rules.',
			'',
			'Answer with json and nothing else, in this shape:',
			'{"name": "<short name of the set>", "rules": [{"outcome": "' . implode('|', ApprovalRules::OUTCOMES) . '",'
				. ' "logic": "' . implode('|', ApprovalRules::LOGIC) . '", "groups": [{"logic": "'
				. implode('|', ApprovalRules::LOGIC) . '", "conditions": [{"kind": "' . Condition::KIND_FIELD . '",'
				. ' "field": "<field id>", "operator": "<operator>", "value": "<value>"}]}]}]}',
			'',
			'A rule gives its outcome to the task when its conditions hold: APPROVE approves the task,'
				. ' REJECT rejects it, MANUAL leaves it to the employee. Rules are tried in the order you list'
				. ' them, and the first one that holds decides.',
			'A condition of kind ' . Condition::KIND_AI . ' asks a model in plain words instead of comparing'
				. ' a field: {"kind": "' . Condition::KIND_AI . '", "question": "<question>", "scope": "'
				. AiScope::WHOLE->value . '|' . AiScope::FIELDS->value . '", "fields": ["<field id>"]}.'
				. ' ' . AiScope::WHOLE->value . ' sends the whole request to that model, '
				. AiScope::FIELDS->value . ' sends the listed fields only.',
			'',
			'Operators: ' . $this->operatorLegend() . '.',
			'',
			'Fields of the request, with the operators allowed for each:',
			$fieldLines ? implode("\n", $fieldLines) : '(the request has no fields to write rules about)',
			'',
			'Use no field and no operator beside the ones listed above; leave out a rule you cannot'
				. ' express with them.',
			'A field with listed values is compared with the code of a value: put the code, the text before'
				. ' the name in parentheses, as the value of eq and ne.',
			'',
			'Description of the employee:',
			$text,
		]);
	}

	/**
	 * The question about the candidates. As in {@see self::buildPrompt()} the text is not localized and
	 * the names of the fields arrive in the language of the portal.
	 *
	 * @param Candidate[] $candidates a list
	 * @param array<int, array{id: string, name: string, type: string}> $fields
	 */
	private function buildCandidatePrompt(array $candidates, array $fields): string
	{
		$fieldsById = [];
		foreach ($fields as $field)
		{
			if (is_array($field) && is_scalar($field['id'] ?? null))
			{
				$fieldsById[(string)$field['id']] = $field;
			}
		}

		$outcomes = implode('|', [Candidate::OUTCOME_APPROVE, Candidate::OUTCOME_REJECT]);
		$logic = implode('|', ApprovalRules::LOGIC);

		$candidateLines = [];
		foreach ($candidates as $index => $candidate)
		{
			$field = $fieldsById[$candidate->field] ?? [];
			$name = trim($this->asString($field['name'] ?? null));
			$type = trim($this->asString($field['type'] ?? null));

			$candidateLines[] = '- ' . self::labelOf($index)
				. ': field id ' . $candidate->field
				. ', field name "' . ($name === '' ? $candidate->field : $name) . '"'
				. ', type ' . ($type === '' ? 'unknown' : $type)
				. ', operator ' . $candidate->operator
				. ', outcome ' . $candidate->outcome
				. ', decisions ' . $candidate->basisCount()
			;
		}

		return implode("\n", [
			'You help an employee turn conditions found in their own approval decisions into a set of rules.',
			'',
			'Every condition below is labelled. A label stands for the value the condition compares the field'
				. ' with; the value itself is not shown to you.',
			'',
			'Answer with json and nothing else, in this shape:',
			'{"rules": [{"outcome": "' . $outcomes . '", "logic": "' . $logic . '", "groups": [{"logic": "'
				. $logic . '", "conditions": [{"kind": "' . Condition::KIND_FIELD . '", "field": "<field id>",'
				. ' "operator": "<operator>", "value": "<label>"}]}]}]}',
			'',
			'A rule gives its outcome to the task when its conditions hold: APPROVE approves the task,'
				. ' REJECT rejects it. Rules are tried in the order you list them, and the first one that holds'
				. ' decides.',
			'Build every condition out of one labelled condition only: its field, its operator and its label as'
				. ' the value. Write only the field id into "field", without the field name.'
				. ' A rule may only use conditions whose outcome is the outcome of the rule. Use no other'
				. ' field, operator, value, outcome or kind of condition; leave out a rule you cannot build from'
				. ' the labelled conditions. Prefer rules backed by more decisions.',
			'',
			'Operators: ' . $this->operatorLegend() . '.',
			'',
			'Labelled conditions, with the number of decisions behind each:',
			implode("\n", $candidateLines),
		]);
	}

	/**
	 * The values of a list as the question names them, code and name; nothing for any other field.
	 */
	private function optionsLegend(mixed $options): string
	{
		if (!is_array($options) || !$options)
		{
			return '';
		}

		$values = [];
		foreach (array_slice($options, 0, self::MAX_PROMPT_OPTIONS, true) as $code => $name)
		{
			$values[] = $code . ' (' . $this->asString($name) . ')';
		}

		return '; values: ' . implode(', ', $values);
	}

	/**
	 * The label of the candidate at a place of the list counted from zero; `V1` is the first one.
	 */
	private static function labelOf(int $index): string
	{
		return self::LABEL_PREFIX . ($index + 1);
	}

	private function operatorLegend(): string
	{
		return implode(', ', [
			Condition::OPERATOR_EQUAL . ' equals',
			Condition::OPERATOR_NOT_EQUAL . ' does not equal',
			Condition::OPERATOR_GREATER . ' is greater',
			Condition::OPERATOR_GREATER_OR_EQUAL . ' is greater or equal',
			Condition::OPERATOR_LESS . ' is less',
			Condition::OPERATOR_LESS_OR_EQUAL . ' is less or equal',
			Condition::OPERATOR_CONTAINS . ' contains the text',
			Condition::OPERATOR_NOT_CONTAINS . ' does not contain the text',
			Condition::OPERATOR_REGEXP . ' matches the regular expression',
			Condition::OPERATOR_EMPTY . ' is empty',
			Condition::OPERATOR_NOT_EMPTY . ' is not empty',
		]);
	}

	/**
	 * The answer as the form passes it on. A model that wrapped its json in a markdown fence, and a
	 * pull event that wrapped the completion in a field of its own, answered the contract all the same;
	 * anything the rules cannot be read out of is no draft.
	 *
	 * @return array{name: string, rules: array}|null
	 */
	private function readAnswer(mixed $answer): ?array
	{
		$data = $answer;
		for ($step = 0; $step < 3; $step++)
		{
			if (is_string($data))
			{
				$data = $this->decode($data);

				continue;
			}

			if (is_array($data) && !isset($data['rules']) && (isset($data['result']) || isset($data['data'])))
			{
				$data = $data['result'] ?? $data['data'];

				continue;
			}

			break;
		}

		if (is_array($data) && array_is_list($data))
		{
			$data = ['rules' => $data];
		}

		if (!is_array($data) || !is_array($data['rules'] ?? null) || !$data['rules'])
		{
			return null;
		}

		$name = is_scalar($data['name'] ?? null) ? trim((string)$data['name']) : '';

		return [
			'name' => mb_substr($name, 0, ApprovalRules::MAX_NAME_LENGTH),
			'rules' => $data['rules'],
		];
	}

	private function decode(string $answer): mixed
	{
		$text = trim($answer);
		if (str_starts_with($text, '```'))
		{
			$text = preg_replace('/^```[a-z]*\s*|\s*```$/iu', '', $text) ?? $text;
		}

		return json_decode($text, true);
	}

	/**
	 * @param array<string, string[]> $operators
	 * @param array<string, array<string, string>> $options
	 * @return array|null null when the rule is not shown at all: its outcome or its logic is outside the
	 *         closed list, or nothing was left of its conditions
	 */
	private function readRule(array $rule, int $index, array $operators, array $options): ?array
	{
		$logic = $this->readLogic($rule['logic'] ?? null);
		$outcome = strtoupper(trim($this->asString($rule['outcome'] ?? null)));

		if ($logic === null || !in_array($outcome, ApprovalRules::OUTCOMES, true))
		{
			return null;
		}

		$rawGroups = is_array($rule['groups'] ?? null) ? $rule['groups'] : [];
		if (!$rawGroups && is_array($rule['conditions'] ?? null))
		{
			// a model that put the conditions straight into the rule meant one group of them
			$rawGroups = [['logic' => $logic, 'conditions' => $rule['conditions']]];
		}

		$groups = [];
		foreach (array_slice($rawGroups, 0, ApprovalRules::MAX_GROUPS) as $rawGroup)
		{
			$group = is_array($rawGroup)
				? $this->readGroup($rawGroup, count($groups) + 1, $operators, $options)
				: null
			;
			if ($group === false)
			{
				return null;
			}

			if ($group !== null)
			{
				$groups[] = $group;
			}
		}

		if (!$groups)
		{
			return null;
		}

		return [
			'id' => null,
			'sort' => $index * 10,
			'logic' => $logic,
			'outcome' => $outcome,
			'documentType' => null,
			'groups' => $groups,
		];
	}

	/**
	 * @param array<string, string[]> $operators
	 * @param array<string, array<string, string>> $options
	 * @return array|false|null false when a condition of the group makes the whole rule unreadable
	 */
	private function readGroup(array $group, int $index, array $operators, array $options): array|false|null
	{
		$logic = $this->readLogic($group['logic'] ?? null);
		if ($logic === null)
		{
			return null;
		}

		$rawConditions = is_array($group['conditions'] ?? null) ? $group['conditions'] : [];

		$conditions = [];
		foreach (array_slice($rawConditions, 0, ApprovalRules::MAX_CONDITIONS) as $rawCondition)
		{
			$condition = is_array($rawCondition) ? $this->readCondition($rawCondition, $operators, $options) : null;
			if ($condition === false)
			{
				return false;
			}

			if ($condition !== null)
			{
				$conditions[] = $condition;
			}
		}

		return $conditions ? ['sort' => $index * 10, 'logic' => $logic, 'conditions' => $conditions] : null;
	}

	/**
	 * @param array<string, string[]> $operators
	 * @param array<string, array<string, string>> $options
	 * @return array|false|null false when the condition makes the whole rule unreadable
	 */
	private function readCondition(array $condition, array $operators, array $options): array|false|null
	{
		$kind = strtoupper(trim($this->asString($condition['kind'] ?? null)));
		if ($kind === '')
		{
			// a condition that carries a question is an AI one whatever it called itself
			$kind = trim($this->asString($condition['question'] ?? null)) === ''
				? Condition::KIND_FIELD
				: Condition::KIND_AI
			;
		}

		if (!in_array($kind, ApprovalRules::CONDITION_KINDS, true))
		{
			return null;
		}

		return $kind === Condition::KIND_AI
			? $this->readAiCondition($condition, $operators)
			: $this->readFieldCondition($condition, $operators, $options)
		;
	}

	/**
	 * @param array<string, string[]> $operators
	 * @param array<string, array<string, string>> $options
	 * @return array|false|null null when the condition is dropped; false when a value of a list names no
	 *         option: dropping such a condition alone would widen the rule - an approving rule of a group
	 *         "AND" would then approve more than the employee meant - so the whole rule goes
	 */
	private function readFieldCondition(array $condition, array $operators, array $options): array|false|null
	{
		$field = trim($this->asString($condition['field'] ?? null));
		$allowed = $operators[$field] ?? null;
		if ($field === '' || $allowed === null)
		{
			return null;
		}

		$operator = strtolower(trim($this->asString($condition['operator'] ?? null)));
		if (!in_array($operator, $allowed, true))
		{
			return null;
		}

		$value = '';
		if (!in_array($operator, ApprovalRules::PRESENCE_OPERATORS, true))
		{
			$raw = $condition['value'] ?? null;
			if (!is_scalar($raw))
			{
				return null;
			}

			$value = is_bool($raw) ? ($raw ? 'Y' : 'N') : (string)$raw;
			if (mb_strlen($value) > ApprovalRules::MAX_TEXT_LENGTH)
			{
				return null;
			}

			if (isset($options[$field]) && in_array($operator, self::OPTION_OPERATORS, true))
			{
				$value = $this->codeOfOption($value, $options[$field]);
				if ($value === null)
				{
					return false;
				}
			}
		}

		return [
			'kind' => Condition::KIND_FIELD,
			'field' => $field,
			'operator' => $operator,
			'value' => $value,
		];
	}

	/**
	 * @param array<string, string[]> $operators
	 */
	private function readAiCondition(array $condition, array $operators): ?array
	{
		$question = trim($this->asString($condition['question'] ?? $condition['value'] ?? null));
		if ($question === '' || mb_strlen($question) > ApprovalRules::MAX_TEXT_LENGTH)
		{
			return null;
		}

		$rawScope = $condition['scope'] ?? null;
		$scope = $rawScope === null
			? AiScope::DEFAULT
			: AiScope::tryFrom(strtoupper(trim($this->asString($rawScope))))
		;

		if ($scope === null)
		{
			return null;
		}

		$fields = [];
		if ($scope === AiScope::FIELDS)
		{
			$rawFields = is_array($condition['fields'] ?? null) ? $condition['fields'] : [];
			foreach (array_slice($rawFields, 0, ApprovalRules::MAX_CONDITIONS) as $rawField)
			{
				$field = trim($this->asString($rawField));
				if ($field !== '' && isset($operators[$field]))
				{
					$fields[] = $field;
				}
			}

			if (!$fields)
			{
				return null;
			}
		}

		return [
			'kind' => Condition::KIND_AI,
			'question' => $question,
			'scope' => $scope->value,
			'fields' => $fields,
		];
	}

	/**
	 * A list is compared with the code of an option, while a model often writes the name the employee
	 * used. The code is taken as it is, then a code or a name differing only in case and spaces; a value
	 * that is none of them never matches a document.
	 *
	 * @param array<string, string> $options code => name
	 */
	private function codeOfOption(string $value, array $options): ?string
	{
		if (isset($options[$value]))
		{
			return $value;
		}

		$wanted = mb_strtolower(trim($value));

		$byCode = [];
		$byName = [];
		foreach ($options as $code => $name)
		{
			$code = (string)$code;
			if (mb_strtolower(trim($code)) === $wanted)
			{
				$byCode[$code] = $code;
			}

			if (mb_strtolower(trim($name)) === $wanted)
			{
				$byName[$code] = $code;
			}
		}

		$found = $byCode ?: $byName;

		// two options answering one spelling leave the choice of the model unknown
		return count($found) === 1 ? reset($found) : null;
	}

	private function readLogic(mixed $logic): ?string
	{
		$read = strtoupper(trim($this->asString($logic)));

		return in_array($read, ApprovalRules::LOGIC, true) ? $read : null;
	}

	/**
	 * The operators allowed for every field the document type declares, by field id. The list is the one
	 * the controller built for the editor, so the draft and the editor offer exactly the same.
	 *
	 * @param array<int, array{id: string, name: string, type: string, operators: string[]}> $documentFields
	 * @return array<string, string[]>
	 */
	private function operatorsOfFields(array $documentFields): array
	{
		$operators = [];
		foreach ($documentFields as $field)
		{
			if (!is_array($field) || !is_scalar($field['id'] ?? null))
			{
				continue;
			}

			$id = (string)$field['id'];
			$operators[$id] = is_array($field['operators'] ?? null)
				? $field['operators']
				: ApprovalRules::operatorsOfBaseType($this->asString($field['type'] ?? null))
			;
		}

		return $operators;
	}

	/**
	 * @param array<int, array{id: string, options?: array<string, string>}> $documentFields
	 * @return array<string, array<string, string>> the options of every list, code => name, by field id
	 */
	private function optionsOfFields(array $documentFields): array
	{
		$options = [];
		foreach ($documentFields as $field)
		{
			if (is_array($field) && is_scalar($field['id'] ?? null) && is_array($field['options'] ?? null))
			{
				if ($field['options'])
				{
					$options[(string)$field['id']] = array_map($this->asString(...), $field['options']);
				}
			}
		}

		return $options;
	}

	private function asString(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}
}
