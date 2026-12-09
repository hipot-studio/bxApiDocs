<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Internal\Access\AccessController;
use Bitrix\Bizproc\Internal\Access\Model\UserModel;
use Bitrix\Bizproc\Internal\Access\Permission\PermissionDictionary;
use Bitrix\Bizproc\Internal\Container;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlAccessDecision;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Public\Service\TemplateAccessService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\UserTable;

/**
 * Whether the publishers of the handlers may still watch what their nodes are subscribed to. Decided for a
 * whole list of subscriptions at once, before anything of the sources is read: the templates of the
 * handlers, their journal and the activity of the publishers are read by one query each, the access codes of
 * the publishers once for the whole set, and the edit right is asked once per watched template and publisher.
 *
 * A refusal of a whole subscription is remembered in the memory of the process no longer than the registry trusts
 * its own copy ({@see SubscriptionRegistry::MEMO_TTL}): an inactive publisher for the pair of the handler and its
 * publisher, a denied access for the node of the handler and its publisher, since the other nodes of the same
 * handler are decided by their own scope.
 */
class PublisherAccessChecker
{
	/** @var array<string, array{refusal: string, until: int}> by the key of the refusal ({@see self::refusalKeys}) */
	private array $refusals = [];

	public function __construct(
		private readonly PublisherResolver $publisherResolver = new PublisherResolver(),
		private readonly TemplateAccessService $templateAccess = new TemplateAccessService(),
		private readonly RefusalLogger $refusalLogger = new RefusalLogger(),
	)
	{
	}

	/**
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @param bool $logRefusals false when the caller logs the refusals it cares about by itself
	 * @param ?int $onlySourceTemplateId the right is asked for this watched template alone: the denied sources
	 *     of a decision then name it or nothing
	 * @return list<ProcessControlAccessDecision> a decision per subscription, in the order of the input
	 */
	public function check(array $subscriptions, bool $logRefusals = true, ?int $onlySourceTemplateId = null): array
	{
		if ($subscriptions === [])
		{
			return [];
		}

		$subscriptions = array_values($subscriptions);
		$publishers = $this->resolvePublishers($subscriptions);
		$remembered = $this->recallRefusals($subscriptions, $publishers);
		$pending = array_diff_key($subscriptions, $remembered);

		$activePublishers = $this->findActiveUsers(array_map(
			static fn(ProcessControlSubscription $subscription): int
				=> $publishers[$subscription->handlerTemplateId] ?? 0,
			array_values($pending),
		));
		$deniedSources = $this->findDeniedSources($pending, $publishers, $activePublishers, $onlySourceTemplateId);

		$decisions = [];
		foreach ($subscriptions as $index => $subscription)
		{
			$publisherId = $publishers[$subscription->handlerTemplateId] ?? 0;
			$decision
				= isset($remembered[$index])
					? $this->refuse($subscription, $publisherId, $remembered[$index])
					: $this->decide($subscription, $publisherId, $activePublishers, $deniedSources)
			;
			$this->rememberRefusal($subscription, $publisherId, $decision);
			if ($logRefusals)
			{
				$this->logDecision($subscription, $decision);
			}
			$decisions[] = $decision;
		}

		return $decisions;
	}

	/**
	 * The current time in seconds; the tests move it.
	 */
	protected function now(): int
	{
		return time();
	}

	/**
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @param array<int, int> $publishers
	 * @return array<int, string> the remembered refusals by the index of the subscription
	 */
	private function recallRefusals(array $subscriptions, array $publishers): array
	{
		$now = $this->now();
		$remembered = [];
		foreach ($subscriptions as $index => $subscription)
		{
			$keys = self::refusalKeys($subscription, $publishers[$subscription->handlerTemplateId] ?? 0);
			foreach ($keys as $key)
			{
				$refusal = $this->refusals[$key] ?? null;
				if ($refusal === null)
				{
					continue;
				}

				if ($refusal['until'] <= $now)
				{
					unset($this->refusals[$key]);

					continue;
				}

				$remembered[$index] = $refusal['refusal'];

				break;
			}
		}

		return $remembered;
	}

	private function rememberRefusal(
		ProcessControlSubscription $subscription,
		int $publisherId,
		ProcessControlAccessDecision $decision,
	): void
	{
		$key = self::refusalKeys($subscription, $publisherId)[$decision->refusal ?? ''] ?? null;
		if ($key === null || isset($this->refusals[$key]))
		{
			return;
		}

		$this->refusals[$key] = [
			'refusal' => $decision->refusal,
			'until' => $this->now() + SubscriptionRegistry::MEMO_TTL,
		];
	}

	/**
	 * @return array<string, string> the key under which each refusal of the subscription is remembered
	 */
	private static function refusalKeys(ProcessControlSubscription $subscription, int $publisherId): array
	{
		$publisherKey = $subscription->handlerTemplateId . '|' . $publisherId;

		return [
			ProcessControlTrigger::REFUSAL_PUBLISHER_INACTIVE => $publisherKey,
			ProcessControlTrigger::REFUSAL_ACCESS_DENIED => $publisherKey . '|' . $subscription->triggerName,
		];
	}

	/**
	 * @param array<int, true> $activePublishers
	 * @param array<int, array<int, true>> $deniedSources publisher id => watched templates he may not edit
	 */
	private function decide(
		ProcessControlSubscription $subscription,
		int $publisherId,
		array $activePublishers,
		array $deniedSources,
	): ProcessControlAccessDecision
	{
		if ($publisherId <= 0 || !isset($activePublishers[$publisherId]))
		{
			return $this->refuse($subscription, $publisherId, ProcessControlTrigger::REFUSAL_PUBLISHER_INACTIVE);
		}

		if ($subscription->isAnyScope)
		{
			return AccessController::getInstance($publisherId)->isAdmin()
				? new ProcessControlAccessDecision(
					$subscription->handlerTemplateId,
					$subscription->triggerName,
					$publisherId,
					null,
				)
				: $this->refuse($subscription, $publisherId, ProcessControlTrigger::REFUSAL_ACCESS_DENIED);
		}

		$denied = [];
		foreach ($subscription->sourceTemplateIds as $sourceTemplateId)
		{
			if (isset($deniedSources[$publisherId][(int)$sourceTemplateId]))
			{
				$denied[] = (int)$sourceTemplateId;
			}
		}

		return new ProcessControlAccessDecision(
			$subscription->handlerTemplateId,
			$subscription->triggerName,
			$publisherId,
			null,
			$denied,
		);
	}

	private function refuse(
		ProcessControlSubscription $subscription,
		int $publisherId,
		string $refusal,
	): ProcessControlAccessDecision
	{
		return new ProcessControlAccessDecision(
			$subscription->handlerTemplateId,
			$subscription->triggerName,
			$publisherId > 0 ? $publisherId : null,
			$refusal,
		);
	}

	/**
	 * @param list<ProcessControlSubscription> $subscriptions
	 * @return array<int, int> handler template id => publisher id
	 */
	private function resolvePublishers(array $subscriptions): array
	{
		$handlerIds = array_values(array_unique(array_map(
			static fn(ProcessControlSubscription $subscription): int => $subscription->handlerTemplateId,
			$subscriptions,
		)));

		$rows
			= WorkflowTemplateTable::query()
				->setSelect(['ID', 'UPDATED_BY', 'USER_ID'])
				->whereIn('ID', $handlerIds)
				->exec()
		;

		$templates = [];
		while ($row = $rows->fetch())
		{
			$templates[(int)$row['ID']] = [
				'UPDATED_BY' => isset($row['UPDATED_BY']) ? (int)$row['UPDATED_BY'] : null,
				'USER_ID' => isset($row['USER_ID']) ? (int)$row['USER_ID'] : null,
			];
		}

		return $this->publisherResolver->resolve($templates);
	}

	/**
	 * @param list<int> $userIds
	 * @return array<int, true>
	 */
	private function findActiveUsers(array $userIds): array
	{
		$userIds = array_values(array_unique(array_filter($userIds, static fn(int $id): bool => $id > 0)));
		if ($userIds === [])
		{
			return [];
		}

		$rows
			= UserTable::query()
				->setSelect(['ID'])
				->whereIn('ID', $userIds)
				->where('ACTIVE', true)
				->exec()
		;

		$active = [];
		while ($row = $rows->fetch())
		{
			$active[(int)$row['ID']] = true;
		}

		return $active;
	}

	/**
	 * The edit right is asked once per watched template for every publisher watching it. The access codes of
	 * the publishers are read once for the whole set, the authorship of the watched templates in a batch per
	 * publisher.
	 *
	 * @param array<int, ProcessControlSubscription> $subscriptions
	 * @param array<int, int> $publishers
	 * @param array<int, true> $activePublishers
	 * @return array<int, array<int, true>> publisher id => watched templates he may not edit
	 */
	private function findDeniedSources(
		array $subscriptions,
		array $publishers,
		array $activePublishers,
		?int $onlySourceTemplateId,
	): array
	{
		$watched = [];
		foreach ($subscriptions as $subscription)
		{
			$publisherId = $publishers[$subscription->handlerTemplateId] ?? 0;
			if ($subscription->isAnyScope || !isset($activePublishers[$publisherId]))
			{
				continue;
			}

			foreach ($subscription->sourceTemplateIds as $sourceTemplateId)
			{
				$sourceTemplateId = (int)$sourceTemplateId;
				if ($onlySourceTemplateId === null || $sourceTemplateId === $onlySourceTemplateId)
				{
					$watched[$publisherId][$sourceTemplateId] = $sourceTemplateId;
				}
			}
		}

		if ($watched === [])
		{
			return [];
		}

		foreach ($watched as $publisherId => $sourceTemplateIds)
		{
			$this->templateAccess->warmupAuthorshipForPermission(
				array_values($sourceTemplateIds),
				PermissionDictionary::BIZPROC_TEMPLATE_EDIT,
				$publisherId,
			);
		}

		$denied = [];
		$this->preloadAccessCodes(array_keys($watched));
		try
		{
			foreach ($watched as $publisherId => $sourceTemplateIds)
			{
				foreach ($sourceTemplateIds as $sourceTemplateId)
				{
					if (!$this->templateAccess->canEdit($sourceTemplateId, $publisherId))
					{
						$denied[$publisherId][$sourceTemplateId] = true;
					}
				}
			}
		}
		finally
		{
			UserModel::forgetPreloadedAccessCodes();
		}

		return $denied;
	}

	/**
	 * @param list<int> $userIds
	 */
	private function preloadAccessCodes(array $userIds): void
	{
		$repository = Container::getAccessRepository();
		if ($repository !== null)
		{
			UserModel::preloadAccessCodes($repository->getUserAccessCodes($userIds));
		}
	}

	private function logDecision(ProcessControlSubscription $subscription, ProcessControlAccessDecision $decision): void
	{
		$context = [
			'handlerTemplateId' => $subscription->handlerTemplateId,
			'triggerName' => $subscription->triggerName,
			'sourceWorkflowId' => null,
			'sourceTemplateId' => null,
			'kind' => $subscription->kind->value,
		];

		if ($decision->refusal !== null)
		{
			$this->refusalLogger->log($decision->refusal, $context);

			return;
		}

		foreach ($decision->deniedSourceTemplateIds as $sourceTemplateId)
		{
			$this->refusalLogger->log(
				ProcessControlTrigger::REFUSAL_ACCESS_DENIED,
				['sourceTemplateId' => $sourceTemplateId] + $context,
			);
		}
	}
}
