<?php

declare(strict_types=1);

namespace Bitrix\Disk\Infrastructure\Agent;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeSessionTerminator;
use Bitrix\Disk\Internal\Service\Rights\RightsRevokeTerminationCursor;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Type\DateTime;

/**
 * Ends the editing sessions of a public link left without a right once the lifetime of the link has run out.
 *
 * An editor opened by a link is let in while the link lives, and nothing asks the link again while the editor stays
 * open: the callbacks of the editor server carry no right. So a link with a lifetime somebody opens a document for
 * editing by gets an agent at its death time, which goes over the documents of the sessions of the link the way
 * a revoke of rights does: an expired link lets nobody edit, and the people the portal lets edit the file stay in
 * the editor (Bitrix24 task 794271).
 *
 * A link has one agent at most, named by the link alone: opening the document again puts no second one, a new
 * lifetime moves it, and taking the lifetime away takes it away; deleting the link runs it at once. An agent which
 * finds the lifetime moved further waits for it. Two editors opened at the same moment may put two agents, which
 * do the same work: taking the agent away takes both.
 */
final class ExternalLinkExpirySessionTerminationAgent
{
	/**
	 * Seconds the agent waits at least before looking at a lifetime moved further.
	 */
	private const MIN_WAIT = 60;

	public static function scheduleIfAbsent(int $linkId, DateTime $deathTime): void
	{
		if ($linkId <= 0)
		{
			return;
		}

		// an agent of the same name is found by CAgent::AddAgent() itself and left as it is
		\CAgent::AddAgent(
			self::getName($linkId),
			'disk',
			'N',
			self::MIN_WAIT,
			next_exec: self::formatNextExec($deathTime),
			existError: false,
		);
	}

	/**
	 * Moves the agent of the link to the new lifetime. A link without an agent gets one when a document is being
	 * edited by it: the editor was opened while the link had no lifetime. A link nobody edits by is left so.
	 */
	public static function reschedule(int $linkId, DateTime $deathTime): void
	{
		if (self::findAgentId($linkId) !== null)
		{
			self::replace($linkId, $deathTime);

			return;
		}

		if (self::hasEditingSessions($linkId))
		{
			self::scheduleIfAbsent($linkId, $deathTime);
		}
	}

	/**
	 * The filter of the editing sessions of the editor server not ended yet; an agent is put for the links of these.
	 */
	public static function getEditingSessionFilter(): array
	{
		return [
			'=TYPE' => DocumentSession::TYPE_EDIT,
			'@STATUS' => [DocumentSession::STATUS_ACTIVE, DocumentSession::STATUS_NON_ACTIVE],
			'=SERVICE' => DocumentService::OnlyOffice->value,
		];
	}

	public static function unschedule(int $linkId): void
	{
		$agents = \CAgent::GetList(['ID' => 'ASC'], ['MODULE_ID' => 'disk', '=NAME' => self::getName($linkId)]);
		while ($agent = $agents->Fetch())
		{
			\CAgent::Delete((int)$agent['ID']);
		}
	}

	/**
	 * Puts the agent of a deleted link to run at once: a deleted link lets nobody edit, and its editors must not
	 * outlive the lifetime they had. A link nobody edits by has no agent and is left so.
	 */
	public static function runSoon(int $linkId): void
	{
		if (self::findAgentId($linkId) !== null)
		{
			self::replace($linkId, new DateTime());
		}
	}

	/**
	 * Puts the agent of the link into a row of its own: the row of a run going on is updated or deleted by its ID when
	 * the run ends, by CAgent::ExecuteAgents(), and a time put into that row would be lost with it. While a run goes
	 * on, the new row waits a minute at least: the run ends within its time budget, and no second run goes over the
	 * link beside it.
	 */
	private static function replace(int $linkId, DateTime $runAfter): void
	{
		$isRunGoingOn = false;
		$agents = \CAgent::GetList(['ID' => 'ASC'], ['MODULE_ID' => 'disk', '=NAME' => self::getName($linkId)]);
		while ($agent = $agents->Fetch())
		{
			// the scheduler locks a row when it takes it and marks it running when it starts it
			$isRunGoingOn = $isRunGoingOn || $agent['RUNNING'] === 'Y' || (string)$agent['DATE_CHECK'] !== '';
			\CAgent::Delete((int)$agent['ID']);
		}

		$earliest = time() + self::MIN_WAIT;
		if ($isRunGoingOn && $runAfter->getTimestamp() < $earliest)
		{
			$runAfter = DateTime::createFromTimestamp($earliest);
		}
		self::scheduleIfAbsent($linkId, $runAfter);
	}

	/**
	 * @param int $timeBudget seconds after which the pass starts no new document: the documents left are handed to
	 *     the agent of the revoke, which goes on with them shortly. The first document is gone over whatever the time.
	 */
	public static function run(
		int $linkId,
		int $timeBudget = RightsRevokeSessionTerminator::AGENT_PASS_TIME_BUDGET,
	): string
	{
		$link = ExternalLink::loadById($linkId);
		if ($link !== null)
		{
			if ($link->getDeathTime() === null)
			{
				return '';
			}

			if (self::isLiving($link))
			{
				return self::waitFor($link);
			}
		}

		// The documents are taken from the sessions of the link and not from the object of the link: a file opened
		// by the link of its folder may have been moved out of it since.
		$terminator = ServiceLocator::getInstance()->get(RightsRevokeSessionTerminator::class);
		$deadline = microtime(true) + $timeBudget;
		$isFirst = true;
		foreach (self::findObjectIdsOfEditingSessions($linkId) as $objectId)
		{
			$timeLeft = (int)ceil($deadline - microtime(true));
			if (!$isFirst && $timeLeft <= 0)
			{
				RightsRevokeSessionTerminationAgent::schedule($objectId, self::startRoundCursor());

				continue;
			}
			$isFirst = false;

			$object = BaseObject::loadById($objectId);
			if (!$object instanceof BaseObject)
			{
				continue;
			}

			// what the pass leaves open is gone on with by the agent of the revoke, with its retries
			$cursor = $terminator->terminateAll($object, null, max(0, $timeLeft));
			if ($cursor !== null)
			{
				RightsRevokeSessionTerminationAgent::schedule($objectId, $cursor);
			}
		}

		// The lifetime may have been moved while the pass went, and the editors the moved lifetime kept wait for it.
		// The move put the agent into a new row, which the end of this run leaves alone.
		$link = ExternalLink::loadById($linkId);
		if ($link !== null && self::isLiving($link))
		{
			return self::waitFor($link);
		}

		return '';
	}

	/**
	 * Whether the link still lets in: it does in the second of its lifetime, see ExternalLink::isExpired().
	 */
	private static function isLiving(ExternalLink $link): bool
	{
		$deathTime = $link->getDeathTime();

		return $deathTime !== null && $deathTime->getTimestamp() >= time();
	}

	private static function waitFor(ExternalLink $link): string
	{
		// the interval of the next run, read by CAgent::ExecuteAgents() after this one
		global $pPERIOD;
		$pPERIOD = max(self::MIN_WAIT, $link->getDeathTime()->getTimestamp() + 1 - time());

		return self::getName((int)$link->getId());
	}

	/**
	 * A round over a document from its start, gone on with as a continuation: a minute later, not after the pause of
	 * a round repeated for a failed drop.
	 */
	private static function startRoundCursor(): RightsRevokeTerminationCursor
	{
		return new RightsRevokeTerminationCursor(0, false, true, 0, time());
	}

	public static function getName(int $linkId): string
	{
		return self::class . "::run({$linkId});";
	}

	/**
	 * @return int[]
	 */
	private static function findObjectIdsOfEditingSessions(int $linkId): array
	{
		$rows = DocumentSessionTable::getList([
			'select' => ['OBJECT_ID'],
			'filter' => ['=EXTERNAL_LINK_ID' => $linkId] + self::getEditingSessionFilter(),
			'group' => ['OBJECT_ID'],
			'order' => ['OBJECT_ID' => 'ASC'],
		]);

		$objectIds = [];
		while ($row = $rows->fetch())
		{
			$objectIds[] = (int)$row['OBJECT_ID'];
		}

		return $objectIds;
	}

	private static function hasEditingSessions(int $linkId): bool
	{
		return DocumentSessionTable::getRow([
			'select' => ['ID'],
			'filter' => ['=EXTERNAL_LINK_ID' => $linkId] + self::getEditingSessionFilter(),
			'limit' => 1,
		]) !== null;
	}

	private static function findAgentId(int $linkId): ?int
	{
		$agent = \CAgent::GetList(['ID' => 'ASC'], ['MODULE_ID' => 'disk', '=NAME' => self::getName($linkId)])->Fetch();

		return $agent ? (int)$agent['ID'] : null;
	}

	/**
	 * The second after the lifetime: the link lets in through its last second.
	 */
	private static function formatNextExec(DateTime $deathTime): string
	{
		return \ConvertTimeStamp($deathTime->getTimestamp() + 1 + \CTimeZone::GetOffset(), 'FULL');
	}
}
