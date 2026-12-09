<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\TemplateInstances;

use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowStateTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\ORM\Query\Query;
use CBPCanUserOperateOperation;
use CBPDocument;
use CBPWorkflowTemplateUser;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Instances of a template a user may see: those the user takes part in plus a set of other instances
 * whose view the document allowed. The set is checked for the earliest instances only, so it is fixed
 * for the user and the template, and paging by offset walks one and the same sequence.
 */
class TemplateInstancesAccessService
{
	public const VIEW_CHECK_LIMIT = 5;

	private const LOGGER_ID = 'bizproc.template_instances';
	private const INSTANCE_FIELD = 'ACCESS_INSTANCE';
	private const PARTICIPANT_FIELD = 'ACCESS_PARTICIPANT';
	private const STATE_FIELD = 'ACCESS_STATE';

	private ?LoggerInterface $logger = null;

	/** @var array<string, string[]> */
	private array $viewableIds = [];

	/**
	 * For a restricted user the instances are a union of two branches, each read by its own index:
	 * the participations of the user and the checked ids. The query returned is over that union,
	 * so the select, limit and offset the caller sets apply to the union as a whole.
	 * A known $limit is put into each branch as $offset + $limit: the branches share the order,
	 * so the union of their heads holds the requested slice.
	 *
	 * Contract for a restricted user: the query is over the union with the fields ID, STARTED, STARTED_BY;
	 * a limit and offset the caller sets on it must not exceed the ones passed here, as the branches
	 * are cut at $offset + $limit. With $limit 0 the branches are not cut.
	 */
	public function buildQuery(
		int $templateId,
		int $userId,
		bool $onlyHuman = false,
		int $viewCheckLimit = self::VIEW_CHECK_LIMIT,
		int $limit = 0,
		int $offset = 0,
	): Query
	{
		if ($this->isUnrestricted($userId))
		{
			$query = $this->createInstancesQuery($templateId);
			if ($onlyHuman)
			{
				$query->whereNotNull('STARTED_BY');
			}

			return $query;
		}

		$limit = max($limit, 0);
		$offset = max($offset, 0);
		$branchLimit = $limit > 0 ? min($offset, PHP_INT_MAX - $limit) + $limit : 0;

		$accessible = $this->createParticipationQuery($templateId, $userId, $onlyHuman, $branchLimit);

		$viewableIds = $this->getViewableIds($templateId, $userId, $viewCheckLimit);
		if ($viewableIds)
		{
			$accessible->union($this->createViewableQuery($templateId, $viewableIds, $onlyHuman, $branchLimit));
		}

		$query = (new Query(Entity::getInstanceByQuery($accessible)))
			->setOrder(['STARTED' => 'ASC', 'ID' => 'ASC'])
		;
		if ($limit > 0)
		{
			$query->setLimit($limit)->setOffset($offset);
		}

		return $query;
	}

	public function isUnrestricted(int $userId): bool
	{
		return $userId > 0 && (new CBPWorkflowTemplateUser($userId))->isAdmin();
	}

	/**
	 * @return string[]
	 */
	private function getViewableIds(int $templateId, int $userId, int $limit): array
	{
		$key = $templateId . '|' . $userId . '|' . $limit;
		if (isset($this->viewableIds[$key]))
		{
			return $this->viewableIds[$key];
		}

		$query = $this->createInstancesQuery($templateId);
		$this->joinParticipant($query, $userId);
		$query
			->registerRuntimeField(
				(new Reference(
					self::STATE_FIELD,
					WorkflowStateTable::class,
					Join::on('this.ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER)
			)
			->whereNull(self::PARTICIPANT_FIELD . '.USER_ID')
			->setSelect([
				'ID',
				'STATE_MODULE_ID' => self::STATE_FIELD . '.MODULE_ID',
				'STATE_ENTITY' => self::STATE_FIELD . '.ENTITY',
				'STATE_DOCUMENT_ID' => self::STATE_FIELD . '.DOCUMENT_ID',
			])
			->setLimit($limit)
		;

		$ids = [];
		foreach ($query->exec()->fetchAll() as $row)
		{
			$workflowId = (string)$row['ID'];
			$documentId = [$row['STATE_MODULE_ID'], $row['STATE_ENTITY'], $row['STATE_DOCUMENT_ID']];

			if ($this->canViewWorkflow($userId, $documentId, $workflowId))
			{
				$ids[] = $workflowId;
			}
		}

		return $this->viewableIds[$key] = $ids;
	}

	protected function canViewWorkflow(int $userId, array $documentId, string $workflowId): bool
	{
		try
		{
			return (bool)CBPDocument::canUserOperateDocument(
				CBPCanUserOperateOperation::ViewWorkflow,
				$userId,
				$documentId,
				['WorkflowId' => $workflowId],
			);
		}
		catch (Throwable $error)
		{
			$this->warn('Bizproc: the view of a workflow was not confirmed and the instance is hidden', [
				'workflowId' => $workflowId,
				'documentType' => $documentId[0] . '@' . $documentId[1],
				'error' => $error->getMessage(),
				'errorClass' => get_class($error),
			]);

			return false;
		}
	}

	protected function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}

	private function createInstancesQuery(int $templateId): Query
	{
		return WorkflowInstanceTable::query()
			->where('WORKFLOW_TEMPLATE_ID', $templateId)
			->setOrder(['STARTED' => 'ASC', 'ID' => 'ASC'])
		;
	}

	private function createParticipationQuery(int $templateId, int $userId, bool $onlyHuman, int $limit): Query
	{
		$query = WorkflowUserTable::query()
			->registerRuntimeField(
				(new Reference(
					self::INSTANCE_FIELD,
					WorkflowInstanceTable::class,
					Join::on('this.WORKFLOW_ID', 'ref.ID'),
				))->configureJoinType(Join::TYPE_INNER)
			)
			->where('USER_ID', $userId)
			->where(self::INSTANCE_FIELD . '.WORKFLOW_TEMPLATE_ID', $templateId)
			->setSelect([
				'ID' => self::INSTANCE_FIELD . '.ID',
				'STARTED' => self::INSTANCE_FIELD . '.STARTED',
				'STARTED_BY' => self::INSTANCE_FIELD . '.STARTED_BY',
			])
			->setOrder([
				self::INSTANCE_FIELD . '.STARTED' => 'ASC',
				self::INSTANCE_FIELD . '.ID' => 'ASC',
			])
		;
		if ($onlyHuman)
		{
			$query->whereNotNull(self::INSTANCE_FIELD . '.STARTED_BY');
		}
		if ($limit > 0)
		{
			$query->setLimit($limit);
		}

		return $query;
	}

	/**
	 * @param string[] $ids
	 */
	private function createViewableQuery(int $templateId, array $ids, bool $onlyHuman, int $limit): Query
	{
		$query = $this->createInstancesQuery($templateId)
			->whereIn('ID', $ids)
			->setSelect(['ID', 'STARTED', 'STARTED_BY'])
		;
		if ($onlyHuman)
		{
			$query->whereNotNull('STARTED_BY');
		}
		if ($limit > 0)
		{
			$query->setLimit($limit);
		}

		return $query;
	}

	private function joinParticipant(Query $query, int $userId): void
	{
		$query->registerRuntimeField(
			(new Reference(
				self::PARTICIPANT_FIELD,
				WorkflowUserTable::class,
				Join::on('this.ID', 'ref.WORKFLOW_ID')->where('ref.USER_ID', $userId),
			))->configureJoinType(Join::TYPE_LEFT)
		);
	}

	private function warn(string $message, array $context): void
	{
		try
		{
			$this->getLogger()->warning($message, $context);
		}
		catch (Throwable)
		{
			// a log nobody could write is no reason to take the list down
		}
	}
}
