<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Public\Command\Activity;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Access\Activity\ActivityAccess;
use Bitrix\Crm\V2\Internal\Access\Activity\BindingOwnerAccess;
use Bitrix\Crm\V2\Internal\Entity\Activity\Activity;
use Bitrix\Crm\V2\Internal\Entity\Activity\ActivityBinding;
use Bitrix\Crm\V2\Internal\Entity\Activity\ProviderPayload;
use Bitrix\Crm\V2\Internal\Entity\Activity\StorageFieldTransit;
use Bitrix\Crm\V2\Internal\Repository\Activity\ActivityBindingRepository;
use Bitrix\Crm\V2\Internal\Service\Activity\ActivityLifecycleService;
use Bitrix\Crm\V2\Internal\Service\Activity\ActivityOperationContext;
use Bitrix\Crm\V2\Internal\Service\Activity\Binding\BindingSetPlanner;
use Bitrix\Crm\V2\Public\Command\Item\Scope;
use Bitrix\Crm\V2\Public\OwnerType;
use Bitrix\Main\Command\CommandInterface;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use CCrmOwnerType;

/**
 * What every write of the activity domain has in common: the user it is performed as, the scope it is performed in
 * and the shape of its answer.
 *
 * A command is run once through {@see self::run()} and always answers a {@see Result}: a successful one, empty but for
 * the stored set of a write of the bindings, or a failed one carrying an {@see ActivityCommandError} code or the code
 * the pipeline of the operation refused with.
 *
 * PERMISSIONS. Every command checks the right of its user on the activity before anything is written, and there is
 * no way to ask it not to. The operation then goes straight to the lifecycle service, past the legacy facade, so the
 * position of `Feature_ActivityV2` changes nothing about the answer. An activity that does not exist and one the user
 * may not touch are one answer, {@see ActivityCommandError::NOT_FOUND}.
 */
abstract class AbstractActivityCommand implements CommandInterface
{
	/** The key of the set of bindings in the answer of a successful write of the set. */
	public const DATA_BINDINGS = 'bindings';

	/**
	 * Not localized on purpose: the transport answers each code with an exception carrying a phrase of its own.
	 */
	private const MESSAGES = [
		ActivityCommandError::NOT_FOUND => 'Activity not found',
		ActivityCommandError::PARENT_ACCESS_DENIED => 'Access denied to the parent of the binding',
		ActivityCommandError::BINDING_NOT_FOUND => 'The activity is not bound to the parent',
		ActivityCommandError::ACCESS_DENIED => 'Access denied to the activity',
		ActivityCommandError::COMPLETED => 'The activity is completed and is not changed any more',
	];

	private Scope $scope = Scope::Manual;

	public function __construct(
		private readonly int $userId,
	)
	{
	}

	abstract protected function execute(): Result;

	public function run(): Result
	{
		return $this->execute();
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getScope(): Scope
	{
		return $this->scope;
	}

	public function setScope(Scope $scope): static
	{
		$this->scope = $scope;

		return $this;
	}

	/**
	 * The operation as this command performs it: as its user, in its scope, with the checks of the pipeline on.
	 */
	protected function operationContext(): ActivityOperationContext
	{
		return new ActivityOperationContext(
			new ProviderPayload(),
			new StorageFieldTransit(),
			currentUserId: $this->userId,
			scope: $this->scope,
			entrySource: ActivityOperationContext::ENTRY_SOURCE_PUBLIC_COMMAND,
			checkPermissions: true,
		);
	}

	/**
	 * The access model of the hit, with everything it remembers about this activity forgotten: a write decides on
	 * the stored state, not on what an earlier question of the hit found.
	 */
	protected function accessTo(int $activityId): ActivityAccess
	{
		$access = Container::getInstance()->getActivityAccess();
		if ($activityId > 0)
		{
			$access->forgetActivity($activityId);
		}

		return $access;
	}

	protected function lifecycleService(): ActivityLifecycleService
	{
		return Container::getInstance()->getActivityLifecycleService();
	}

	/**
	 * Whether the activity is bound to at least one object of the type of the context; any activity is, when there is
	 * no context.
	 */
	protected function isBoundToType(int $activityId, ?int $contextEntityTypeId): bool
	{
		if ($contextEntityTypeId === null)
		{
			return true;
		}

		foreach (Container::getInstance()->getActivityAccess()->getBindings($activityId) as $binding)
		{
			if ($binding->getOwnerType()->getId() === $contextEntityTypeId)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the user may bind the activity to this object or unbind it from it; an object that cannot be addressed
	 * is answered as an absent one.
	 */
	protected function canChangeParent(ActivityAccess $access, int $entityTypeId, int $entityId): bool
	{
		$parent = self::bindingOf($entityTypeId, $entityId);

		return $parent !== null && (new BindingOwnerAccess($access))->canChange($this->userId, $parent);
	}

	/**
	 * Stores the planned set of bindings with one update carrying the bindings alone; a set equal to the current one
	 * is not written at all.
	 *
	 * A success answers the set as stored, in the order of its rows, under {@see self::DATA_BINDINGS}: the right to
	 * change the set is already checked, and the set it leaves may be one the user is not allowed to read.
	 *
	 * @param ActivityBinding[] $current
	 * @param ActivityBinding[] $planned
	 */
	protected function storeBindings(int $activityId, array $current, array $planned): Result
	{
		if (!BindingSetPlanner::isSame($current, $planned))
		{
			$result = self::answerOf(
				$this->lifecycleService()->update(
					$activityId,
					(new Activity())->setBindings(...$planned),
					$this->operationContext(),
				),
			);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}

		return (new Result())->setData([
			self::DATA_BINDINGS => (new ActivityBindingRepository())->getByActivityId($activityId),
		]);
	}

	/**
	 * The binding to an object, or null when no object can be addressed so.
	 */
	protected static function bindingOf(int $entityTypeId, int $entityId): ?ActivityBinding
	{
		if ($entityId <= 0 || !CCrmOwnerType::IsDefined($entityTypeId))
		{
			return null;
		}

		return new ActivityBinding(OwnerType::fromId($entityTypeId), $entityId);
	}

	/**
	 * The answer of an operation of the lifecycle service: its errors as they came, and nothing of its data.
	 */
	protected static function answerOf(Result $serviceResult): Result
	{
		return (new Result())->addErrors($serviceResult->getErrors());
	}

	protected static function refusal(string $code): Result
	{
		return (new Result())->addError(new Error(self::MESSAGES[$code] ?? $code, $code));
	}
}
