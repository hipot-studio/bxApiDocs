<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval;

use Bitrix\Bizproc\Internal\Entity\Document\DocumentComplexType;
use Bitrix\Bizproc\Internal\Service\Approval\Dto\RuleSet;
use Bitrix\Bizproc\Public\Service\Approval\RuleSetAccessService;

/**
 * Whether a set handed by a head may decide a task of this type of document at all.
 *
 * A rule is written either about one type of document or about any of them, and only the first kind is
 * asked about access when it is written: a rule without a type names no type to ask about, and it then
 * acts on every task of everybody the set was handed to. That is the whole question here - a head who
 * may not look at the processes of a type and may not start one would still be deciding the approval
 * tasks of their subordinates coming from it, while for a type they did name the module asks.
 *
 * So the question the editor asks of a named type is asked again of the type the task actually came
 * from, and it is asked of the head who handed the set, not of the employee whose task it is. The set
 * the employee wrote themselves is not asked about: their own rules decide their own task.
 *
 * The answer costs a right per pair of a head and a type and no more: a head is asked about once for the
 * whole stage {@see self::$accessServices}, and the service of that head remembers the types it was
 * asked about {@see RuleSetAccessService::canOperateDocumentType()}.
 */
class HandedSetAccess
{
	/** @var array<int, RuleSetAccessService> memoized per head: a chain may hold several sets of one head */
	private array $accessServices = [];

	public function allowsDocumentType(RuleSet $set, DocumentComplexType $documentType): bool
	{
		if ($set->assignedBy === null || $set->assignedBy <= 0)
		{
			return true;
		}

		return $this->accessServiceOf($set->assignedBy)->canOperateDocumentType($documentType->toArray());
	}

	private function accessServiceOf(int $headId): RuleSetAccessService
	{
		return $this->accessServices[$headId] ??= $this->createAccessService($headId);
	}

	protected function createAccessService(int $headId): RuleSetAccessService
	{
		return new RuleSetAccessService($headId);
	}
}
