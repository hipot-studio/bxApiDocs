<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Approval;

use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureBranch;
use Bitrix\Bizproc\Integration\HumanResources\Structure\StructureGateway;
use Bitrix\Bizproc\Internal\Model\Approval\RuleSetTable;
use Bitrix\Bizproc\Internal\Model\Approval\RuleSetUserTable;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Who may write a rule set, what it may be written about and to whom it may be handed.
 *
 * A set belongs to the employee who wrote it: nobody else writes it, and a subordinate the set was handed
 * to only reads it. Subordination here is the direct one - the employees of the very departments the user
 * leads, without descending into their children, which is what \CBPHelper::checkUserSubordination() does
 * and why it is not used. It is asked anew on every hand-out and again on every task, so a head who lost
 * an employee stops acting on them; the assignment row is left where the head can see and remove it.
 */
class RuleSetAccessService
{
	/** @var int[]|null memoized for the instance: one task asks for the subordinates several times */
	private ?array $directSubordinates = null;

	/**
	 * The same subordinates as a lookup. A task of a department is asked about performer by performer,
	 * and a department is as long as it is: a scan of the list per performer costs the product of the two.
	 *
	 * @var array<int, true>|null
	 */
	private ?array $subordinateLookup = null;

	/** @var array<string, bool> memoized per type: a set of rules asks about the same type once per rule */
	private array $operableTypes = [];

	private readonly StructureGateway $structure;

	public function __construct(private readonly int $userId, ?StructureGateway $structure = null)
	{
		$this->structure = $structure ?? ServiceLocator::getInstance()->get(StructureGateway::class);
	}

	/**
	 * Whether the employee may be shown a document type of the portal at all - its name in the list of
	 * the editor, and the fields a rule is written by.
	 *
	 * Neither the signature of a type nor the reading of its fields asks anything about access: the
	 * signature says the type came from the server and not that the employee was ever meant to see it,
	 * and \CBPDocumentService::getDocumentFields() answers whoever asks. So the question is asked here,
	 * the way the rest of the module asks it, and it is asked on both sides - the list the types are
	 * picked from and every place a signed type comes back to.
	 *
	 * Two rights over the type answer it, and either of them is enough, because what a rule is written
	 * about is the type an approval task of the employee comes from. Looking at the processes of a type
	 * is the first; starting one is the second, and it is the one that answers for the lists a whole
	 * company works by - an employee who starts the leave request of their own is not given the right to
	 * look at the list behind it, and it is exactly their task the automation is written for. Both are
	 * rights over that very type, so a type the employee has nothing to do with is refused by both.
	 *
	 * @param string[] $documentType the complex type: module, entity, type
	 */
	public function canOperateDocumentType(array $documentType): bool
	{
		$key = implode('@', $documentType);
		if (isset($this->operableTypes[$key]))
		{
			return $this->operableTypes[$key];
		}

		$can = $this->hasOperation(\CBPCanUserOperateOperation::ViewWorkflow, $documentType)
			|| $this->hasOperation(\CBPCanUserOperateOperation::StartWorkflow, $documentType)
		;

		return $this->operableTypes[$key] = $can;
	}

	public function canEditSet(int $setId): bool
	{
		return $this->ownerOf($setId) === $this->userId;
	}

	public function canAssignTo(int $subordinateId): bool
	{
		$this->subordinateLookup ??= array_fill_keys($this->getDirectSubordinates(), true);

		return isset($this->subordinateLookup[$subordinateId]);
	}

	public function canViewAssignedSet(int $setId): bool
	{
		if ($this->ownerOf($setId) === $this->userId)
		{
			return true;
		}

		return (int)RuleSetUserTable::getCount(['=SET_ID' => $setId, '=USER_ID' => $this->userId]) > 0;
	}

	/**
	 * @return int[]
	 */
	public function getDirectSubordinates(): array
	{
		return $this->directSubordinates ??= $this->readDirectSubordinates();
	}

	/**
	 * A module that answers about no such type at all refuses, and so does one that breaks over it: the
	 * question is asked of foreign code about types of a portal nobody promised anything about.
	 *
	 * @param string[] $documentType
	 */
	private function hasOperation(int $operation, array $documentType): bool
	{
		try
		{
			return (bool)\CBPDocument::canUserOperateDocumentType($operation, $this->userId, $documentType);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function ownerOf(int $setId): ?int
	{
		$row = RuleSetTable::getList([
			'select' => ['OWNER_ID'],
			'filter' => ['=ID' => $setId],
			'limit' => 1,
		])->fetch();

		return $row ? (int)$row['OWNER_ID'] : null;
	}

	/**
	 * The employees of the departments the user leads themselves. Only those: the employees of a child
	 * department report to its own head, and a set of the grandparent is not theirs to receive.
	 *
	 * @return int[]
	 */
	private function readDirectSubordinates(): array
	{
		$nodeIds = $this->structure->getHeadedNodeIds($this->userId, StructureBranch::Department);
		if (!$nodeIds)
		{
			return [];
		}

		$memberIds = $this->structure->getActiveMemberIds($nodeIds);

		return array_values(array_diff($memberIds, [$this->userId]));
	}
}
