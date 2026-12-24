<?php

declare(strict_types=1);

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Bizproc\Activity\BaseActivity;
use Bitrix\Bizproc\Activity\PropertiesDialog;
use Bitrix\Bizproc\BaseType\Value\UserIterator;
use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Integration\HumanResources\Structure\HumanResourcesStructureGateway;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureAuthorityResolver;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureBranch;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureGateway;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureResolution;
use Bitrix\Bizproc\Internal\Service\User\Iterator\UserIteratorSourceRegistry;
use Bitrix\Bizproc\Internal\Service\User\UserSelectionService;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\ErrorCollection;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;

/**
 * @property-read mixed $UserParameter
 * @property-read mixed $StructureBranch
 * @property-read mixed $ReserveUserParameter
 * @property-read bool $SkipAbsent
 * @property-read bool $SkipAbsentReserve
 * @property-read bool $SkipTimeman
 * @property-read bool $SkipTimemanReserve
 * @property-read ?int $MaxChainSteps
 * @property-read ?array $GetUser
 * @property-read ?UserIterator $GetUserChain
 * @property-read bool $IsFailed
 */
class CBPGetUserNode extends BaseActivity implements IBPConfigurableActivity
{
	private const REASON_NO_USER = 'ERR-001';
	private const REASON_ALL_FILTERED = 'ERR-004';
	private const REASON_UNAVAILABLE = 'ERR-005';

	private const DEFAULT_CHAIN_STEPS = 10;

	/**
	 * The ceiling of the depth: the same bound the task node applies to a chain it walks
	 * (\Bitrix\Bizproc\Internal\Entity\Activity\TaskNode\ChainPlan::MAX_STEPS), because a step of the
	 * chain is a task of its own there.
	 */
	private const MAX_CHAIN_STEPS = 20;

	public function __construct($name)
	{
		parent::__construct($name);
		$this->arProperties = [
			'Title' => '',
			'UserParameter' => null,
			'StructureBranch' => [StructureBranch::Department->value],
			'ReserveUserParameter' => null,
			'SkipAbsent' => 'Y',
			'SkipAbsentReserve' => 'Y',
			'SkipTimeman' => 'N',
			'SkipTimemanReserve' => 'N',
			'MaxChainSteps' => self::DEFAULT_CHAIN_STEPS,
			'GetUser' => null,
			'GetUserChain' => null,
			'IsFailed' => false,
		];

		$this->setPropertiesTypes([
			'GetUser' => [
				'Type' => FieldType::USER,
				'Multiple' => true,
			],
			'GetUserChain' => [
				'Type' => FieldType::USER_ITERATOR,
				'Multiple' => false,
			],
			'IsFailed' => [
				'Type' => FieldType::BOOL,
			],
		]);
	}

	protected static function getFileName(): string
	{
		return __FILE__;
	}

	protected static function createGateway(): StructureGateway
	{
		return new HumanResourcesStructureGateway();
	}

	protected function createResolver(): StructureAuthorityResolver
	{
		return new StructureAuthorityResolver(static::createGateway());
	}

	protected function createSelectionService(): UserSelectionService
	{
		return UserSelectionService::createDefault();
	}

	public static function getPropertiesMap(array $documentType, array $context = []): array
	{
		$gateway = static::createGateway();

		$branchOptions = [
			StructureBranch::Department->value => self::branchName(StructureBranch::Department),
		];
		if ($gateway->isAvailable(StructureBranch::Team))
		{
			$branchOptions[StructureBranch::Team->value] = self::branchName(StructureBranch::Team);
		}

		$branchDescription = $gateway->isAvailable(StructureBranch::Department)
			? Loc::getMessage('BPGUN_BRANCH_HINT')
			: Loc::getMessage('BPGUN_STRUCTURE_UNAVAILABLE_HINT')
		;

		return [
			'UserParameter' => [
				'Name' => Loc::getMessage('BPGUN_FIELD_USER') ?? '',
				'FieldName' => 'user_parameter',
				'Type' => FieldType::USER,
				'Required' => true,
				'AllowSelection' => true,
			],
			'StructureBranch' => [
				'Name' => Loc::getMessage('BPGUN_FIELD_BRANCH') ?? '',
				'FieldName' => 'structure_branch',
				'Type' => FieldType::SELECT,
				'Options' => $branchOptions,
				'Multiple' => true,
				'Required' => true,
				'Default' => [StructureBranch::Department->value],
				'Description' => $branchDescription ?? '',
				'AllowSelection' => false,
			],
			'MaxChainSteps' => [
				'Name' => Loc::getMessage('BPGUN_FIELD_MAX_CHAIN_STEPS') ?? '',
				'FieldName' => 'max_chain_steps',
				'Type' => FieldType::INT,
				'Required' => false,
				'Default' => self::DEFAULT_CHAIN_STEPS,
				'Description' => Loc::getMessage(
					'BPGUN_FIELD_MAX_CHAIN_STEPS_HINT',
					[
						'#LIMIT#' => (string)self::MAX_CHAIN_STEPS,
						'#DEFAULT#' => (string)self::DEFAULT_CHAIN_STEPS,
					],
				) ?? '',
				'AllowSelection' => false,
			],
			'ReserveUserParameter' => [
				'Name' => Loc::getMessage('BPGUN_FIELD_RESERVE') ?? '',
				'FieldName' => 'reserve_user_parameter',
				'Type' => FieldType::USER,
				'Multiple' => true,
				'Required' => false,
				'AllowSelection' => true,
			],
			'SkipAbsent' => self::boolField('skip_absent', 'BPGUN_FIELD_SKIP_ABSENT', 'Y'),
			'SkipAbsentReserve' => self::boolField('skip_absent_reserve', 'BPGUN_FIELD_SKIP_ABSENT_RESERVE', 'Y'),
			'SkipTimeman' => self::boolField('skip_timeman', 'BPGUN_FIELD_SKIP_TIMEMAN', 'N'),
			'SkipTimemanReserve' => self::boolField('skip_timeman_reserve', 'BPGUN_FIELD_SKIP_TIMEMAN_RESERVE', 'N'),
		];
	}

	private static function boolField(string $fieldName, string $messageId, string $default): array
	{
		return [
			'Name' => Loc::getMessage($messageId) ?? '',
			'FieldName' => $fieldName,
			'Type' => FieldType::BOOL,
			'Required' => false,
			'Default' => $default,
			'AllowSelection' => false,
		];
	}

	public static function getPropertiesDialogMap(?PropertiesDialog $dialog = null): array
	{
		return static::getPropertiesMap($dialog?->getDocumentType() ?? []);
	}

	/**
	 * The slots the dialog draws the branch by: one per branch the dictionary of options offers, plus one
	 * per saved branch it does not offer any more. The saved branches take the first slots in the order
	 * they were saved in, and that order is the order of the walk; the slots left over stay empty.
	 *
	 * @return list<array<string, mixed>> a field of the form per slot, in the order of the rows
	 */
	public static function getBranchSlots(PropertiesDialog $dialog): array
	{
		$field = $dialog->getMap()['StructureBranch'] ?? [];
		$options = is_array($field['Options'] ?? null) ? $field['Options'] : [];

		$saved = array_values(array_filter(
			self::readBranchSlots($dialog->getCurrentValue($field)),
			static fn(mixed $branch): bool => is_string($branch),
		));

		$slots = [];
		$offered = 0;
		foreach ($saved as $branch)
		{
			$branch = self::branchSlotValue($branch);
			$offered += isset($options[$branch]) ? 1 : 0;
			$slots[] = self::branchSlot($field, count($slots), $options, $branch);
		}

		for ($left = count($options) - $offered; $left > 0; $left--)
		{
			$slots[] = self::branchSlot($field, count($slots), $options, '');
		}

		return $slots;
	}

	/**
	 * The saved slot as the dictionary of options spells it: the branch is read case-insensitively, the
	 * same way the check ({@see self::validateProperties()}) and the walk ({@see self::walkableBranches()})
	 * read it, so one value cannot be a branch for them and a stranger for the form. A slot no branch
	 * answers for is kept as it is and marked by the form.
	 */
	private static function branchSlotValue(string $value): string
	{
		return StructureBranch::tryFromProperty($value)?->value ?? $value;
	}

	/**
	 * @param array<string, string> $options
	 * @return array<string, mixed>
	 */
	private static function branchSlot(array $field, int $index, array $options, string $value): array
	{
		if ($value !== '' && !isset($options[$value]))
		{
			$options[$value] = self::unavailableBranchName($value);
		}

		$label = $index === 0 ? 'BPGUN_FIELD_BRANCH_FIRST' : 'BPGUN_FIELD_BRANCH_NEXT';

		return [
			'Name' => Loc::getMessage($label) ?? '',
			'FieldName' => (string)($field['FieldName'] ?? ''),
			'Type' => FieldType::SELECT,
			'Options' => $options,
			'Index' => $index,
			'Value' => $value,
		];
	}

	/**
	 * A branch the dictionary no longer offers keeps its slot marked: the author sees what the template
	 * holds, and the save refuses it by name ({@see self::validateProperties()}) instead of letting it
	 * disappear from the form.
	 */
	private static function unavailableBranchName(string $value): string
	{
		$branch = StructureBranch::tryFrom($value);

		return Loc::getMessage(
			'BPGUN_BRANCH_UNAVAILABLE_OPTION',
			['#BRANCH#' => $branch === null ? $value : self::branchName($branch)],
		) ?? '';
	}

	/**
	 * The branch is read slot by slot and not by the type of the map: a slot holding a branch outside the
	 * dictionary of options is dropped by {@see \Bitrix\Bizproc\BaseType\Select::extractValueMultiple()},
	 * and the refusal it raises is overwritten by the fields extracted after it ({@see FieldType::extractValue()}),
	 * so the template would lose the branch of the author without a word. Read here, such a branch reaches
	 * the check that refuses it by name.
	 */
	protected static function extractPropertiesValues(PropertiesDialog $dialog, array $fieldsMap): Result
	{
		$branchField = $fieldsMap['StructureBranch'] ?? null;
		if ($branchField === null)
		{
			return parent::extractPropertiesValues($dialog, $fieldsMap);
		}

		$order = array_keys($fieldsMap);
		unset($fieldsMap['StructureBranch']);

		$result = parent::extractPropertiesValues($dialog, $fieldsMap);
		if (!$result->isSuccess())
		{
			return $result;
		}

		$values = $result->getData();
		$values['StructureBranch'] = self::readBranchSlots(
			$dialog->getCurrentValue((string)($branchField['FieldName'] ?? '')),
		);

		// the properties keep the order of the map: the branch is read apart from it, not saved apart from it
		$result->setData(array_replace(array_fill_keys($order, null), $values));

		return $result;
	}

	/**
	 * The branches of the slots in the order they were filled: an empty slot is nothing to walk and a
	 * branch named twice keeps its first place. A scalar answers for a list of one, so a draft saved
	 * before the property went multiple keeps its slot. A slot of another shape is kept as it is and
	 * refused by the check, because a slot dropped here would be a branch lost in silence.
	 *
	 * @return list<mixed>
	 */
	private static function readBranchSlots(mixed $raw): array
	{
		$slots = is_array($raw) ? $raw : [$raw];

		$branches = [];
		foreach ($slots as $slot)
		{
			if ($slot === null)
			{
				continue;
			}

			if (is_string($slot))
			{
				$slot = trim($slot);
				if ($slot === '')
				{
					continue;
				}
			}

			if (!in_array($slot, $branches, true))
			{
				$branches[] = $slot;
			}
		}

		return $branches;
	}

	public static function validateProperties($testProperties = [], ?CBPWorkflowTemplateUser $user = null)
	{
		$errors = parent::validateProperties($testProperties, $user);

		$depthError = self::validateChainDepth($testProperties);
		if ($depthError !== null)
		{
			$errors[] = $depthError;
		}

		$rawBranches = $testProperties['StructureBranch'] ?? null;
		if (CBPHelper::isEmptyValue($rawBranches))
		{
			// The required check above has already reported the empty value.
			return $errors;
		}

		$branches = StructureBranch::tryListFromProperty($rawBranches);
		if ($branches === [])
		{
			$errors[] = self::branchError();

			return $errors;
		}

		$gateway = static::createGateway();
		foreach ($branches as $branch)
		{
			if (!$gateway->isAvailable($branch))
			{
				$errors[] = self::branchError($branch);
			}
		}

		return $errors;
	}

	/**
	 * A branch the author may not walk. The refusal names the branch where there is one to name, because
	 * the list of the slots is refused slot by slot; a slot no branch answers for has no name to give.
	 */
	private static function branchError(?StructureBranch $branch = null): array
	{
		$message = $branch === null
			? Loc::getMessage('BPGUN_ERROR_STRUCTURE_UNAVAILABLE')
			: Loc::getMessage('BPGUN_ERROR_BRANCH_UNAVAILABLE', ['#BRANCH#' => self::branchName($branch)])
		;

		return [
			'code' => 'NotAvailable',
			'parameter' => 'StructureBranch',
			'message' => $message ?? '',
		];
	}

	private static function branchName(StructureBranch $branch): string
	{
		$messageId = match ($branch)
		{
			StructureBranch::Department => 'BPGUN_BRANCH_DEPARTMENT',
			StructureBranch::Team => 'BPGUN_BRANCH_TEAM',
		};

		return Loc::getMessage($messageId) ?? '';
	}

	/**
	 * The depth is refused at saving instead of being cut to the ceiling behind the back of the author:
	 * the hint of the field promises a range, and a template that kept fifty while it climbed twenty
	 * would say one thing and do another. The clamp of the run ({@see self::chainStepsLimit()}) stays
	 * the net under values that reached the template some other way.
	 */
	private static function validateChainDepth(array $testProperties): ?array
	{
		$rawDepth = $testProperties['MaxChainSteps'] ?? null;
		if (!is_scalar($rawDepth) || preg_match('/^\s*-?\d+\s*$/D', (string)$rawDepth) !== 1)
		{
			// an empty field is the default of the node, and a value of another shape is not a depth to read
			return null;
		}

		$depth = (int)$rawDepth;
		if ($depth >= 1 && $depth <= self::MAX_CHAIN_STEPS)
		{
			return null;
		}

		return [
			'code' => 'NotInRange',
			'parameter' => 'MaxChainSteps',
			'message' => Loc::getMessage(
				'BPGUN_ERROR_MAX_CHAIN_STEPS',
				['#LIMIT#' => (string)self::MAX_CHAIN_STEPS],
			) ?? '',
		];
	}

	protected function internalExecute(): ErrorCollection
	{
		$errors = new ErrorCollection();
		$selection = $this->createSelectionService();
		$this->setProperty('IsFailed', false);

		// A failure of the run closes the node with an empty result and the mark of the failure instead of
		// cancelling it: the process goes on, a node taking its executors from here gets nobody - its outcome
		// of "no executors" - and the rules tell the failure apart by IsFailed (ADR §3). The reserve and the
		// availability filters are under the same catch as the resolver.
		try
		{
			$documentId = $this->getRootActivity()->getDocumentId();
			$reserveUserIds = array_map(
				'intval',
				CBPHelper::extractUsers($this->ReserveUserParameter, $documentId),
			);

			[$userId, $branches, $step, $emptyReason] = $this->resolveFirstStep($selection);

			$available = $step === []
				? []
				: $selection->filterAvailable($step, (bool)$this->SkipAbsent, (bool)$this->SkipTimeman)
			;
			$filteredOut = count($step) - count($available);

			$fromReserve = false;
			if ($available === [])
			{
				$selected = $selection->selectWithReserve(
					[],
					$reserveUserIds,
					(bool)$this->SkipAbsent,
					(bool)$this->SkipTimeman,
					(bool)$this->SkipAbsentReserve,
					(bool)$this->SkipTimemanReserve,
				);

				$filteredOut += $selected['filteredOut'];
				$fromReserve = $selected['fromReserve'];
				$available = $selected['users'];
			}

			if ($filteredOut > 0)
			{
				$this->track('BPGUN_TRACK_FILTERED', ['#COUNT#' => (string)$filteredOut]);
			}
			if ($fromReserve)
			{
				$this->track('BPGUN_TRACK_RESERVE', ['#REASON#' => $emptyReason ?? self::REASON_ALL_FILTERED]);
			}
			if ($available === [])
			{
				$this->track('BPGUN_TRACK_EMPTY');
			}

			$this->setProperty(
				'GetUser',
				$available === []
					? null
					: array_map(static fn(int $id): string => 'user_' . $id, array_values($available)),
			);
			$this->setProperty('GetUserChain', $this->createChain($userId, $branches, $reserveUserIds));
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$this->logError((string)Loc::getMessage('BPGUN_ERROR_STRUCTURE_FAILURE'));
			$this->setProperty('GetUser', null);
			$this->setProperty('GetUserChain', null);
			$this->setProperty('IsFailed', true);

			return $errors;
		}

		return $errors;
	}

	/**
	 * The chain is the rule of the climb and not its steps: a step is computed when a consumer asks for it,
	 * with the availability of that moment (the structure source of {@see UserIteratorSourceRegistry}).
	 * Nothing is climbed here. A subject or a branch missing still gives a chain: one without a climb, whose
	 * only step is the reserve, as the former chain of the node was in that case.
	 *
	 * @param list<StructureBranch> $branches
	 * @param list<int> $reserveUserIds
	 */
	private function createChain(?int $userId, array $branches, array $reserveUserIds): UserIterator
	{
		if ($userId === null)
		{
			$branches = [];
		}

		return new UserIterator(UserIteratorSourceRegistry::KIND_STRUCTURE, [
			'userId' => $userId ?? 0,
			'branches' => array_map(static fn(StructureBranch $branch): string => $branch->value, $branches),
			'maxSteps' => $this->chainStepsLimit(),
			'reserve' => $reserveUserIds,
			'skipAbsent' => (bool)$this->SkipAbsent,
			'skipTimeman' => (bool)$this->SkipTimeman,
			'skipAbsentReserve' => (bool)$this->SkipAbsentReserve,
			'skipTimemanReserve' => (bool)$this->SkipTimemanReserve,
		]);
	}

	/**
	 * @return array{0: ?int, 1: list<StructureBranch>, 2: list<int>, 3: ?string} the subject, the branches
	 *   walkable today, the users of the first step before the filters, and the ERR code of the reason when
	 *   the step is empty. The step is the users the first authorized node of every link of the subject holds
	 *   in every branch of the author.
	 */
	private function resolveFirstStep(UserSelectionService $selection): array
	{
		$branches = $this->walkableBranches();
		if ($branches === [])
		{
			$this->track('BPGUN_TRACK_UNAVAILABLE');

			return [null, [], [], self::REASON_UNAVAILABLE];
		}

		$userId = $this->resolveSubjectUserId($selection);
		if ($userId === null)
		{
			$this->track('BPGUN_TRACK_NO_USER');

			return [null, $branches, [], self::REASON_NO_USER];
		}

		[$step, $reason] = $this->resolveSingleStep($userId, $branches);

		return [$userId, $branches, $step, $reason];
	}

	/**
	 * The branches of the author the portal answers for today, in the order of the settings. A branch that
	 * went unavailable after the template had been saved is skipped with a line of its own in the journal
	 * and the rest are walked; the former outcome of an unavailable structure is left to the case where
	 * no branch of the list is walkable at all.
	 *
	 * @return list<StructureBranch>
	 */
	private function walkableBranches(): array
	{
		$gateway = static::createGateway();

		$walkable = [];
		foreach (StructureBranch::tryListFromProperty($this->StructureBranch) as $branch)
		{
			if ($gateway->isAvailable($branch))
			{
				$walkable[] = $branch;

				continue;
			}

			$this->track('BPGUN_TRACK_BRANCH_SKIPPED', ['#BRANCH#' => self::branchName($branch)]);
		}

		return $walkable;
	}

	/**
	 * The first authorized node of every branch answers, and the branches are united into the single step
	 * the node has always given: an employee named by two branches is asked once, and the shape of the
	 * result does not depend on how many branches the author walked.
	 *
	 * @param list<StructureBranch> $branches
	 * @return array{0: list<int>, 1: ?string} the users of the step and the ERR code of the reason when empty
	 */
	private function resolveSingleStep(int $userId, array $branches): array
	{
		$resolver = $this->createResolver();

		$userIds = [];
		$appliedNodes = [];
		$isKnownInAnyBranch = false;
		foreach ($branches as $branch)
		{
			$resolution = $resolver->resolve($userId, $branch);
			$isKnownInAnyBranch = $isKnownInAnyBranch || $resolution->reason !== StructureResolution::REASON_NO_NODES;
			if ($resolution->isEmpty())
			{
				continue;
			}

			$userIds = array_merge($userIds, $resolution->userIds);
			$appliedNodes[$branch->value] = $resolution->appliedNodes;
		}

		$userIds = array_values(array_unique($userIds));
		if ($userIds === [])
		{
			$reason = $isKnownInAnyBranch
				? StructureResolution::REASON_NO_AUTHORIZED
				: StructureResolution::REASON_NO_NODES
			;
			$this->trackEmptyResolution($reason);

			return [[], $reason];
		}

		$this->trackResolved($userId, $appliedNodes);

		return [$userIds, null];
	}

	/**
	 * The depth of the climb the settings ask for. A value outside the range is refused at saving
	 * ({@see self::validateChainDepth()}), and this is the net under a value that reached the template
	 * some other way.
	 */
	private function chainStepsLimit(): int
	{
		$limit = (int)$this->MaxChainSteps;

		return min($limit > 0 ? $limit : self::DEFAULT_CHAIN_STEPS, self::MAX_CHAIN_STEPS);
	}

	private function trackEmptyResolution(?string $reason): void
	{
		$this->track(match ($reason)
		{
			StructureResolution::REASON_NO_NODES => 'BPGUN_TRACK_NO_NODES',
			default => 'BPGUN_TRACK_NO_AUTHORIZED',
		});
	}

	/**
	 * A line of the journal per branch of the climb, in the order the branches were walked.
	 *
	 * @param array<string, array<int, list<string>>> $appliedNodes branch value => nodeId => codes
	 */
	private function trackResolved(int $userId, array $appliedNodes): void
	{
		foreach ($appliedNodes as $branchValue => $branchNodes)
		{
			$branch = StructureBranch::tryFrom((string)$branchValue);
			$this->track('BPGUN_TRACK_RESOLVED', [
				'#BRANCH#' => $branch === null ? (string)$branchValue : self::branchName($branch),
				'#USER#' => (string)$userId,
				'#NODES#' => self::formatAppliedNodes($branchNodes),
			]);
		}
	}

	private function resolveSubjectUserId(UserSelectionService $selection): ?int
	{
		$documentId = $this->getRootActivity()->getDocumentId();
		$userIds = $selection->filterAvailable(
			CBPHelper::extractUsers($this->UserParameter, $documentId),
			false,
			false,
		);
		if ($userIds === [])
		{
			return null;
		}

		if (count($userIds) > 1)
		{
			$this->track('BPGUN_TRACK_EXTRA_USERS_DROPPED', ['#COUNT#' => (string)(count($userIds) - 1)]);
		}

		return (int)$userIds[0];
	}

	/** @param array<int, list<string>> $appliedNodes */
	private static function formatAppliedNodes(array $appliedNodes): string
	{
		$parts = [];
		foreach ($appliedNodes as $nodeId => $codes)
		{
			$parts[] = $nodeId . ': ' . implode(', ', $codes);
		}

		return implode('; ', $parts);
	}

	private function track(string $messageId, array $replacements = []): void
	{
		$this->log((string)Loc::getMessage($messageId, $replacements), 0, CBPTrackingType::Custom);
	}
}
