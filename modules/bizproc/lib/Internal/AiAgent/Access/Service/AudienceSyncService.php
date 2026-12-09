<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\AiAgent\Access\Service;

use Bitrix\Bizproc\Api\Enum\ErrorMessage;
use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\AiAgentRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepository;
use Bitrix\Bizproc\Internal\Repository\AiAgent\AgentMembershipRepositoryInterface;
use Bitrix\Bizproc\Internal\Service\Pilot\SettingsFreezeGate;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\Result;

/**
 * The effect a membership has on the work of the agent: the member is written into the audience of the
 * launched copy, and his leave takes the value back out of it.
 *
 * The snapshot of the constants is written back the way it was read. It is not translated into the format of
 * a request and does not go through {@see \Bitrix\Bizproc\Api\Service\WorkflowTemplateService::setConstants()}:
 * that path fills every constant from the request and would blank the ones it was not given, while a file
 * constant carries a raw identifier there and would not pass the signature check at all - the avatar of the
 * bot would die with it.
 *
 * Concurrency is closed by a named lock of the template and not by an atomicity the write path does not
 * have: the lock covers reading, changing and writing, and the wizard of the agents takes the very same lock
 * for its own write. The constants are read again under it, because the reader of the kernel remembers them
 * for a week and the write of another process has only dropped the cache of that process.
 *
 * The write belongs to the owner of the copy: it goes through the ordinary policy of the settings, and the
 * journal of the template names him even when the leave of a member caused it. Who did cause it is written
 * in the table of the composition and in the journal of membership.
 */
class AudienceSyncService
{
	public const LOCK_TIMEOUT_SECONDS = 10;

	private const LOCK_NAME_PREFIX = 'bizproc_ai_agent_template_constants_';
	private const USER_VALUE_PREFIX = 'user_';

	public function __construct(
		private readonly AgentAudienceService $audience = new AgentAudienceService(),
		private readonly AiAgentRepository $agents = new AiAgentRepository(),
		private readonly SettingsFreezeGate $freezeGate = new SettingsFreezeGate(),
		private readonly AgentMembershipRepositoryInterface $members = new AgentMembershipRepository(),
	)
	{
	}

	/**
	 * Lists the users in every addressable constant of the copy. A value already there is left alone, so a
	 * repeated call writes nothing at all.
	 *
	 * @param list<int> $userIds
	 */
	public function apply(int $templateId, array $userIds): Result
	{
		return $this->write($templateId, $userIds, true);
	}

	/**
	 * Takes only the proven membership-owned values out of the addressable constants, and leaves whatever
	 * else addresses the agent - another user, a group, a department - exactly as it was.
	 *
	 * A legacy applied flag without constant provenance never authorizes removal of a matching manual value.
	 *
	 * @param list<int> $userIds
	 */
	public function revoke(int $templateId, array $userIds): Result
	{
		return $this->write($templateId, $userIds, false);
	}

	/**
	 * The lock the write of the constants of this copy runs under, taken by this service and by the wizard
	 * of the agents alike ({@see \Bitrix\Bizproc\Internal\Service\SetupTemplate\SetupTemplateConstantsService}).
	 *
	 * A refused lock stops the write. Both MySQL and PostgreSQL implement the named lock API.
	 */
	public function lockTemplate(int $templateId): bool
	{
		try
		{
			return Application::getConnection()->lock(self::buildLockName($templateId), self::LOCK_TIMEOUT_SECONDS);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * The release belongs to the finally block of its caller, therefore a failed one is swallowed: a lock
	 * that could not be released dies with the connection at the end of the request anyway.
	 */
	public function unlockTemplate(int $templateId): void
	{
		try
		{
			Application::getConnection()->unlock(self::buildLockName($templateId));
		}
		catch (\Throwable)
		{
		}
	}

	public static function buildLockName(int $templateId): string
	{
		return self::LOCK_NAME_PREFIX . $templateId;
	}

	/**
	 * @param list<int> $userIds
	 */
	private function write(int $templateId, array $userIds, bool $listed): Result
	{
		$result = new Result();

		$values = $this->userValues($userIds);
		if ($templateId <= 0 || $values === [])
		{
			return $result;
		}

		$constantIds = $this->audience->getAudienceConstantIds($templateId);
		if ($constantIds === [])
		{
			return $result;
		}

		$ownerId = $this->agents->getActivatedBy($templateId);
		if ($ownerId === null)
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError());
		}

		// asked before the write produces any effect: the files of the constants are deleted physically,
		// and the write cannot be taken back
		$refusal = $this->freezeGate->findRefusal($templateId);
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$locked = $this->lockTemplate($templateId);
		if (!$locked)
		{
			return $result->addError(ErrorMessage::AI_AGENT_ACCESS_AUDIENCE_SYNC_FAILED->getCodedError());
		}

		try
		{
			$constants = $this->readConstants($templateId);
			if ($constants === null)
			{
				return $result->addError(ErrorMessage::AI_AGENT_ACCESS_TEMPLATE_STALE->getCodedError());
			}

			$ownedByUser = $listed ? [] : $this->members->getAudienceConstantIdsByUser($templateId, $userIds);
			[$changed, $addedByConstant] = $this->changeAudience(
				$constants,
				$constantIds,
				$values,
				$listed,
				$ownedByUser,
			);
			if (!$changed)
			{
				return $result->setData(['addedByConstant' => []]);
			}

			if (!$this->store($templateId, $ownerId, $constants, $addedByConstant))
			{
				return $result->addError(ErrorMessage::AI_AGENT_ACCESS_AUDIENCE_SYNC_FAILED->getCodedError());
			}

			$result->setData(['addedByConstant' => $addedByConstant]);
		}
		finally
		{
			if ($locked)
			{
				$this->unlockTemplate($templateId);
			}
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $constants
	 * @param list<string> $constantIds
	 * @param list<string> $values
	 */
	private function changeAudience(
		array &$constants,
		array $constantIds,
		array $values,
		bool $listed,
		array $ownedByUser,
	): array
	{
		$changed = false;
		$addedByConstant = [];

		foreach ($constantIds as $constantId)
		{
			if (!isset($constants[$constantId]) || !is_array($constants[$constantId]))
			{
				continue;
			}

			$current = $this->valueList($constants[$constantId]['Default'] ?? null);
			$constantValues = $values;
			if (!$listed)
			{
				$constantValues = [];
				foreach ($ownedByUser as $userId => $ownedConstants)
				{
					if (in_array($constantId, $ownedConstants, true))
					{
						$constantValues[] = self::USER_VALUE_PREFIX . $userId;
					}
				}
			}
			$inserted = array_values(array_diff($constantValues, $current));
			$next = $listed
				? [...$current, ...$inserted]
				: array_values(array_diff($current, $constantValues));

			if ($next === $current)
			{
				continue;
			}

			$constants[$constantId]['Default'] = $next;
			$changed = true;
			if ($listed)
			{
				$addedByConstant[$constantId] = array_map(
					static fn(string $value): int => (int)substr($value, strlen(self::USER_VALUE_PREFIX)),
					$inserted,
				);
			}
		}

		return [$changed, $addedByConstant];
	}

	/**
	 * The snapshot of the live row and not of the reader of the kernel: a cache filled before the lock was
	 * taken would carry the constants as they were before a competing write.
	 *
	 * @return array<string, mixed>|null null for a template that is gone
	 */
	private function readConstants(int $templateId): ?array
	{
		$row = WorkflowTemplateTable::query()
			->setSelect(['CONSTANTS'])
			->where('ID', $templateId)
			->setLimit(1)
			->fetch()
		;

		if (!is_array($row))
		{
			return null;
		}

		return is_array($row['CONSTANTS'] ?? null) ? $row['CONSTANTS'] : [];
	}

	/**
	 * @param array<string, mixed> $constants
	 * @param array<string, list<int>> $addedByConstant
	 */
	private function store(int $templateId, int $ownerId, array $constants, array $addedByConstant): bool
	{
		$user = new \CBPWorkflowTemplateUser($ownerId);
		$events = EventManager::getInstance();
		$originSaved = $addedByConstant === [];
		$handlerId = null;

		try
		{
			if (!$originSaved)
			{
				// The loader sends this event inside its existing template transaction, before commit.
				$handlerId = $events->addEventHandler(
					'bizproc',
					'onAfterWorkflowTemplateUpdate',
					function (Event $event) use ($templateId, $constants, $addedByConstant, &$originSaved): void {
						if ((int)$event->getParameter('ID') !== $templateId)
						{
							return;
						}

						$fields = $event->getParameter('FIELDS');
						if (($fields['CONSTANTS'] ?? null) !== $constants
							|| !$this->members->addAudienceConstantIds($templateId, $addedByConstant))
						{
							throw new \RuntimeException('Unable to save agent audience provenance');
						}

						$originSaved = true;
					},
					sort: PHP_INT_MIN,
				);
			}

			\CBPWorkflowTemplateLoader::update(
				$templateId,
				[
					'CONSTANTS' => $constants,
					'USER_ID' => $user->getId(),
					'MODIFIER_USER' => $user,
				],
				actorId: $user->getId(),
			);
		}
		catch (\Throwable)
		{
			return false;
		}
		finally
		{
			if ($handlerId !== null)
			{
				$events->removeEventHandler('bizproc', 'onAfterWorkflowTemplateUpdate', $handlerId);
			}
		}

		return $originSaved;
	}

	/**
	 * @param list<int> $userIds
	 * @return list<string>
	 */
	private function userValues(array $userIds): array
	{
		$values = [];
		foreach ($userIds as $userId)
		{
			$userId = (int)$userId;
			if ($userId > 0)
			{
				$value = self::USER_VALUE_PREFIX . $userId;
				$values[$value] = $value;
			}
		}

		return array_values($values);
	}

	/**
	 * The values of a constant as the runtime addresses them: a multiple constant holds a list of tokens,
	 * and an untouched one comes as an empty string.
	 *
	 * @return list<string>
	 */
	private function valueList(mixed $default): array
	{
		if (is_array($default))
		{
			$values = [];
			foreach ($default as $value)
			{
				if (is_scalar($value) && (string)$value !== '')
				{
					$values[] = (string)$value;
				}
			}

			return $values;
		}

		if (is_scalar($default) && (string)$default !== '')
		{
			return [(string)$default];
		}

		return [];
	}
}
