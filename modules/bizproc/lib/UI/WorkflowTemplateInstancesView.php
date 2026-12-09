<?php

namespace Bitrix\Bizproc\UI;

use Bitrix\Bizproc\Api\Data\UserService\UsersToGet;
use Bitrix\Bizproc\Api\Service\UserService;
use Bitrix\Bizproc\Internal\Service\TemplateInstances\TemplateInstancesAccessService;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Entity\ReferenceField;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;

class WorkflowTemplateInstancesView implements \JsonSerializable
{
	private int $tplId;
	private int $allCount;
	private array $usersView = [];
	private ?DateTime $lastActivity;
	private int $userId;
	private TemplateInstancesAccessService $accessService;

	public function __construct(
		int $tplId,
		bool $onlyHuman = false,
		?int $userId = null,
		?TemplateInstancesAccessService $accessService = null,
	)
	{
		$this->tplId = $tplId;
		$this->userId = $userId ?? (int)CurrentUser::get()->getId();
		$this->accessService = $accessService ?? new TemplateInstancesAccessService();
		$this->loadInstances($onlyHuman);
	}

	protected function loadInstances(bool $onlyHuman): void
	{
		$isUnrestricted = $this->accessService->isUnrestricted($this->userId);
		if ($isUnrestricted)
		{
			$query = WorkflowInstanceTable::query();
			$query->addFilter('WORKFLOW_TEMPLATE_ID', $this->tplId)
				->setOrder(['STARTED' => 'ASC'])
			;
			if ($onlyHuman)
			{
				$query->whereNotNull('STARTED_BY');
			}
		}
		else
		{
			$query = $this->accessService->buildQuery($this->tplId, $this->userId, $onlyHuman, limit: 3);
		}
		$query
			->addSelect('STARTED_BY')
			->addSelect('STARTED')
			->setLimit(3)
		;
		$result = $query->exec();
		$rows = $result->fetchAll();

		if ($result->getSelectedRowsCount() < 3)
		{
			$this->allCount = $result->getSelectedRowsCount();
		}
		else
		{
			$this->allCount = $isUnrestricted ? $this->countFirstHundred() : $this->countFirstHundredAccessible();
		}

		$userIds = array_column($rows, 'STARTED_BY');
		$this->lastActivity = $rows[0]['STARTED'] ?? null;
		if ($userIds)
		{
			$this->loadUsersView($userIds);
		}
	}

	public function getTplId(): int
	{
		return $this->tplId;
	}

	public function getLastActivity(): ?DateTime
	{
		return $this->lastActivity;
	}

	public function jsonSerialize(): array
	{
		return [
			'tplId' => $this->tplId,
			'allCount' => $this->allCount,
			'users' => $this->usersView,
		];
	}

	private function loadUsersView(array $userIds): void
	{
		$userService = new UserService();
		$response = $userService->getUsersView(new UsersToGet($userIds));

		if (!$response->isSuccess())
		{
			return;
		}

		$userViews = [];
		foreach ($response->getUserViews() as $user)
		{
			$userId = $user->getUserId();
			$userViews[$userId] = [
				'id' => $userId,
				'avatarUrl' => $user->getUserAvatar(),
			];
		}

		$this->usersView = array_map(
			static fn($userId) => $userViews[$userId] ?? ['id' => 0],
			$userIds,
		);
	}

	private function countFirstHundred(): int
	{
		$subQuery = WorkflowInstanceTable::query();
		$subQuery->addSelect('ID');
		$subQuery->addFilter('WORKFLOW_TEMPLATE_ID', $this->tplId);
		$subQuery->setLimit(100);

		return $this->countBySubQuery($subQuery);
	}

	/**
	 * The limit is put on the query that already checks access,
	 * so the first hundred accessible instances are counted, not the accessible ones among the first hundred.
	 */
	private function countFirstHundredAccessible(): int
	{
		$subQuery = $this->accessService->buildQuery($this->tplId, $this->userId, limit: 100);
		$subQuery->addSelect('ID');
		$subQuery->setLimit(100);

		return $this->countBySubQuery($subQuery);
	}

	private function countBySubQuery(Query $subQuery): int
	{
		$query = WorkflowInstanceTable::query();
		$query->addSelect(new ExpressionField('CNT', 'COUNT(1)'));

		$query->registerRuntimeField('',
			new ReferenceField('M',
				\Bitrix\Main\ORM\Entity::getInstanceByQuery($subQuery),
				['=this.ID' => 'ref.ID'],
				['join_type' => 'INNER']
			)
		);

		$result = $query->exec()->fetch();

		return (int)$result['CNT'];
	}
}
