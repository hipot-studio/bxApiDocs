<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\ProcessControl;

use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessControlTrigger;
use Bitrix\Bizproc\Public\Activity\Trigger\ContextFields\ProcessPublishedTrigger;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEvent;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlEventKind;
use Bitrix\Bizproc\Public\Entity\ProcessControl\ProcessControlSubscription;
use Bitrix\Bizproc\Starter\Enum\Scenario;
use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Bizproc\Starter\Starter;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * The start of a handler its node put off till later
 * ({@see \Bitrix\Bizproc\Public\Activity\Trigger\ProcessControl\BaseProcessControlTrigger::deferStarts()}): a one-off
 * agent of bizproc due at the moment of the start.
 *
 * The name of an agent is evaluated as PHP, so it carries integers and one base64 string alone: the source, the
 * moment of the event, the handler and the number of the version a publication wrote, which are the key of the start,
 * and the JSON of the rest - the kind of the event, the type and the name of the node, the publisher and the fields
 * of the start, the snapshot of the event. No text of a template reaches the name in the open. The same start
 * scheduled twice is one agent, the name being the same; two publications of one second are told apart by their
 * versions. A key without a version (0) gives the name of the form before the version was in it.
 *
 * Due, the agent takes its own record off under a named lock of the key and goes on only if it did, so the start
 * runs at most once. Then the handler is checked once more - it is there, it is a template of the new designer and
 * it is switched on, it still listens to the source, its publisher may still watch the source - and started the
 * way the dispatcher starts it; a refusal is a line of the log of the refusals.
 */
class DeferredHandlerStart
{
	private const MODULE_ID = 'bizproc';
	private const DATA_PATTERN = '/^[A-Za-z0-9+\/]*={0,2}$/D';
	private const LOCK_PREFIX = 'bizproc_process_control_deferred_start_';
	private const LOCK_TIMEOUT = 10;
	/** The agent is called again after this many seconds when another hit holds the lock of its key. */
	private const RETRY_INTERVAL = 60;

	private readonly RefusalLogger $refusalLogger;

	/**
	 * @param ?SubscriptionRegistry $registry null - the one of the process
	 * @param ?PublisherAccessChecker $accessChecker null - a new one, with no memory of the refusals of others
	 */
	public function __construct(
		private ?SubscriptionRegistry $registry = null,
		private ?PublisherAccessChecker $accessChecker = null,
		?RefusalLogger $refusalLogger = null,
	)
	{
		$this->refusalLogger = $refusalLogger ?? new RefusalLogger();
	}

	/**
	 * Schedules the start of the handler for the moment.
	 *
	 * @param array<string, mixed> $fields the fields of the start, plain values
	 * @param int $startAt the moment of the start, Unix time
	 * @throws SystemException when the agent is not added
	 */
	public function schedule(
		ProcessControlEvent $event,
		int $handlerTemplateId,
		string $triggerType,
		?string $triggerName,
		int $publisherId,
		array $fields,
		int $startAt,
	): void
	{
		$name = self::makeAgentName(
			$event->sourceTemplateId,
			$event->occurredAt->getTimestamp(),
			$handlerTemplateId,
			base64_encode(Json::encode([
				'kind' => $event->kind->value,
				'triggerType' => $triggerType,
				'triggerName' => $triggerName,
				'publisherId' => $publisherId,
				'sourceWorkflowId' => $event->run?->workflowId,
				'fields' => $fields,
			])),
			self::readVersionNumber($event),
		);

		if (!$this->addAgent($name, $startAt))
		{
			throw new SystemException('The deferred start of a process control handler is not scheduled.');
		}
	}

	/**
	 * The agent of a deferred start.
	 *
	 * @return string empty - the agent is done; its own name - another hit is busy with the start, it is tried later
	 */
	public static function run(
		int $sourceTemplateId,
		int $eventAt,
		int $handlerTemplateId,
		string $data,
		int $versionNumber = 0,
	): string
	{
		try
		{
			return (new self())->fire($sourceTemplateId, $eventAt, $handlerTemplateId, $data, $versionNumber);
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return '';
		}
	}

	/**
	 * @return string {@see self::run()}
	 */
	public function fire(
		int $sourceTemplateId,
		int $eventAt,
		int $handlerTemplateId,
		string $data,
		int $versionNumber = 0,
	): string
	{
		$name = self::makeAgentName($sourceTemplateId, $eventAt, $handlerTemplateId, $data, $versionNumber);
		$lockName = self::LOCK_PREFIX . $sourceTemplateId . '_' . $eventAt . '_' . $handlerTemplateId;
		if ($versionNumber > 0)
		{
			$lockName .= '_' . $versionNumber;
		}

		$connection = Application::getConnection();
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $name;
		}

		try
		{
			if ($this->removeAgent($name))
			{
				$this->startChecked($sourceTemplateId, $handlerTemplateId, self::decode($data));
			}
		}
		finally
		{
			$connection->unlock($lockName);
		}

		return '';
	}

	/**
	 * @param string $data base64 alone: the name is evaluated as PHP
	 * @param int $versionNumber the number of the version the publication wrote, 0 - none: not put into the name
	 */
	public static function makeAgentName(
		int $sourceTemplateId,
		int $eventAt,
		int $handlerTemplateId,
		string $data,
		int $versionNumber = 0,
	): string
	{
		if (preg_match(self::DATA_PATTERN, $data) !== 1)
		{
			throw new SystemException('The data of a deferred start is not base64.');
		}

		return sprintf(
			"%s::run(%d, %d, %d, '%s'%s);",
			self::class,
			$sourceTemplateId,
			$eventAt,
			$handlerTemplateId,
			$data,
			$versionNumber > 0 ? ', ' . $versionNumber : '',
		);
	}

	/**
	 * @return bool whether the agent is there, added now or before
	 */
	protected function addAgent(string $name, int $startAt): bool
	{
		// the moment is written in the time of the server, the way the agents are compared with the time of the base
		\CTimeZone::Disable();
		try
		{
			$agentId = \CAgent::AddAgent(
				$name,
				self::MODULE_ID,
				'N',
				self::RETRY_INTERVAL,
				next_exec: DateTime::createFromTimestamp($startAt),
				existError: false,
			);
		}
		finally
		{
			\CTimeZone::Enable();
		}

		return (int)$agentId > 0;
	}

	/**
	 * Called under the lock of the key, so the reading and the removal are not split by another hit.
	 *
	 * @return bool whether the record of the agent was there and this hit took it off
	 */
	protected function removeAgent(string $name): bool
	{
		$removed = false;
		$agents = \CAgent::GetList([], ['MODULE_ID' => self::MODULE_ID, '=NAME' => $name]);
		while ($agent = $agents->Fetch())
		{
			$removed = \CAgent::Delete((int)$agent['ID']) || $removed;
		}

		return $removed;
	}

	/**
	 * The handler is started by the queue of the starts, on behalf of its publisher, the way the dispatcher starts
	 * it ({@see ProcessControlDispatcher::startHandler()}).
	 */
	protected function startHandler(
		int $handlerTemplateId,
		string $triggerType,
		array $fields,
		int $publisherId,
		?string $triggerName,
	): StartResult
	{
		return Starter::getByScenario(Scenario::onEvent)
			->setTemplateIds([$handlerTemplateId])
			->setDelay(0)
			->addEvent($triggerType, [], $fields, \CBPDocumentEventType::Trigger, $publisherId, $triggerName)
			->start()
		;
	}

	/**
	 * @param array{
	 *     kind: ProcessControlEventKind,
	 *     triggerType: string,
	 *     triggerName: ?string,
	 *     sourceWorkflowId: ?string,
	 *     fields: array,
	 * } $start
	 */
	private function startChecked(int $sourceTemplateId, int $handlerTemplateId, array $start): void
	{
		$context = [
			'handlerTemplateId' => $handlerTemplateId,
			'triggerName' => $start['triggerName'],
			'sourceWorkflowId' => $start['sourceWorkflowId'],
			'sourceTemplateId' => $sourceTemplateId,
			'kind' => $start['kind']->value,
		];

		$subscriptions = $this->isHandlerAvailable($handlerTemplateId)
			? $this->findSubscriptions($start, $sourceTemplateId, $handlerTemplateId)
			: []
		;
		if ($subscriptions === [])
		{
			$this->refusalLogger->log(ProcessControlTrigger::REFUSAL_HANDLER_UNAVAILABLE, $context);

			return;
		}

		$decisions = $this->getAccessChecker()->check($subscriptions, false, $sourceTemplateId);
		$admitted = [];
		foreach ($subscriptions as $index => $subscription)
		{
			$decision = $decisions[$index] ?? null;
			if ($decision === null || !$decision->isAllowedFor($sourceTemplateId))
			{
				$this->refusalLogger->log(
					$decision?->refusal ?? ProcessControlTrigger::REFUSAL_ACCESS_DENIED,
					['triggerName' => $subscription->triggerName] + $context,
				);

				continue;
			}

			$admitted[$subscription->triggerName] = (int)$decision->publisherId;
		}

		if (count($admitted) === count($subscriptions))
		{
			$this->startHandler(
				$handlerTemplateId,
				$start['triggerType'],
				$start['fields'],
				reset($admitted),
				$start['triggerName'],
			);

			return;
		}

		// a node refused is never started along with the admitted ones
		foreach ($admitted as $triggerName => $publisherId)
		{
			$this->startHandler(
				$handlerTemplateId,
				$start['triggerType'],
				$start['fields'],
				$publisherId,
				(string)$triggerName,
			);
		}
	}

	private function isHandlerAvailable(int $handlerTemplateId): bool
	{
		$row = WorkflowTemplateTable::getByPrimary($handlerTemplateId, ['select' => ['TYPE', 'ACTIVE']])->fetch();

		return
			is_array($row)
			&& $row['TYPE'] === WorkflowTemplateType::Nodes->value
			&& in_array($row['ACTIVE'], [true, 'Y'], true)
		;
	}

	/**
	 * The nodes of the handler that still listen to the source: the ones of the start, by its type and, when it
	 * names one, by its name.
	 *
	 * @return list<ProcessControlSubscription>
	 */
	private function findSubscriptions(array $start, int $sourceTemplateId, int $handlerTemplateId): array
	{
		$this->registry ??= ServiceLocator::getInstance()->get(SubscriptionRegistry::class);

		$found = [];
		foreach ($this->registry->getSubscriptions($start['kind'], $sourceTemplateId) as $subscription)
		{
			if (
				$subscription->handlerTemplateId === $handlerTemplateId
				&& $subscription->triggerType === $start['triggerType']
				&& ($start['triggerName'] === null || $subscription->triggerName === $start['triggerName'])
			)
			{
				$found[] = $subscription;
			}
		}

		return $found;
	}

	/**
	 * The number of the version the publication of the event wrote into the journal of its template
	 * ({@see \Bitrix\Bizproc\Public\Entity\WorkflowTemplate\TemplatePublication::toArray()}), 0 - none.
	 */
	private static function readVersionNumber(ProcessControlEvent $event): int
	{
		$publication = $event->payload[ProcessPublishedTrigger::PAYLOAD_PUBLICATION] ?? null;
		$versionNumber = is_array($publication) ? ($publication['versionNumber'] ?? null) : null;

		return is_int($versionNumber) && $versionNumber > 0 ? $versionNumber : 0;
	}

	private function getAccessChecker(): PublisherAccessChecker
	{
		return $this->accessChecker ??= new PublisherAccessChecker(refusalLogger: $this->refusalLogger);
	}

	/**
	 * @return array{
	 *     kind: ProcessControlEventKind,
	 *     triggerType: string,
	 *     triggerName: ?string,
	 *     sourceWorkflowId: ?string,
	 *     fields: array,
	 * }
	 * @throws SystemException when the data is broken
	 */
	private static function decode(string $data): array
	{
		$decoded = base64_decode($data, true);
		$start = is_string($decoded) ? Json::decode($decoded) : null;
		$kind = ProcessControlEventKind::tryFrom((string)($start['kind'] ?? ''));
		$triggerType = $start['triggerType'] ?? null;
		$triggerName = $start['triggerName'] ?? null;
		$sourceWorkflowId = $start['sourceWorkflowId'] ?? null;
		$fields = $start['fields'] ?? null;

		if (
			$kind === null
			|| !is_string($triggerType)
			|| $triggerType === ''
			|| ($triggerName !== null && !is_string($triggerName))
			|| ($sourceWorkflowId !== null && !is_string($sourceWorkflowId))
			|| !is_array($fields)
		)
		{
			throw new SystemException('The data of a deferred start is broken.');
		}

		return [
			'kind' => $kind,
			'triggerType' => $triggerType,
			'triggerName' => $triggerName,
			'sourceWorkflowId' => $sourceWorkflowId,
			'fields' => $fields,
		];
	}
}
