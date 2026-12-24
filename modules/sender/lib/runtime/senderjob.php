<?php
/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage sender
 * @copyright 2001-2018 Bitrix
 */

namespace Bitrix\Sender\Runtime;

use Bitrix\Main\Config\Option;
use Bitrix\Sender\Internals\Model\LetterTable;

/**
 * Class SenderJob
 * @package Bitrix\Sender\Runtime
 */
class SenderJob extends Job
{
	/** @var  int $letterId Letter ID. */
	protected $letterId;

	/** @var  int $campaignId Campaign ID. */
	protected $campaignId;

	/**
	 * Set campaign ID.
	 *
	 * @param int $campaignId Campaign ID.
	 * @return $this
	 */
	public function withCampaignId($campaignId)
	{
		$this->campaignId = $campaignId;
		return $this;
	}

	/**
	 * Set letter ID.
	 *
	 * @param int $letterId Letter ID.
	 * @return $this
	 */
	public function withLetterId($letterId)
	{
		$this->letterId = $letterId;
		return $this;
	}

	/**
	 * Actualize jobs.

	 * @return $this
	 */
	public function actualize()
	{
		$filter = [];
		if ($this->campaignId)
		{
			$filter['=CAMPAIGN_ID'] = $this->campaignId;
		}
		if ($this->letterId)
		{
			$filter['=ID'] = $this->letterId;
		}

		$list = LetterTable::getList(array(
			'select' => ['ID', 'POSTING_ID', 'STATUS', 'AUTO_SEND_TIME', 'CAMPAIGN_ACTIVE' => 'CAMPAIGN.ACTIVE'],
			'filter' => $filter
		));

		$data = [];

		foreach ($list as $row)
		{
			$data[] = $row;
		}

		foreach ($data as $row)
		{
			$letterId = (int)$row['ID'];
			$agentName = static::getAgentName($letterId);
			if (!$agentName)
			{
				continue;
			}

			$allowedStatuses = [LetterTable::STATUS_SEND, LetterTable::STATUS_PLAN];
			$needsAgent = !Env::isSenderJobCron()
				&& !empty($row['AUTO_SEND_TIME'])
				&& $row['CAMPAIGN_ACTIVE'] === 'Y'
				&& in_array($row['STATUS'], $allowedStatuses, true)
			;
			$interval = (int)Option::get('sender', 'auto_agent_interval');
			$scheduledAt = $needsAgent && $row['STATUS'] === LetterTable::STATUS_PLAN
				? $row['AUTO_SEND_TIME']->getTimestamp()
				: null
			;
			$preserved = $this->actualizeScheduledAgents($letterId, $scheduledAt, $interval);
			$this->removeAgent($agentName);
			if (!$needsAgent || $preserved)
			{
				continue;
			}

			$this->addAgent(
				$scheduledAt === null ? $agentName : self::getScheduledAgentName($letterId, $scheduledAt),
				$interval,
				$row['AUTO_SEND_TIME'],
			);
		}

		return $this;
	}

	public static function getRunningAgent(int $letterId): ?array
	{
		$agent = self::getActiveSendingAgent($letterId);

		return $agent && $agent['RUNNING'] === 'Y' ? $agent : null;
	}

	public static function hasSendingAgent(int $letterId): bool
	{
		return self::getActiveSendingAgent($letterId) !== null;
	}

	private static function getActiveSendingAgent(int $letterId): ?array
	{
		$name = self::getAgentName($letterId);
		if ($name === '')
		{
			return null;
		}

		$agent = \CAgent::GetList(['ID' => 'DESC'], [
			'MODULE_ID' => 'sender',
			'=NAME' => $name,
			'ACTIVE' => 'Y',
		])->Fetch();

		return $agent ?: null;
	}

	public static function getScheduledAgentName(int $letterId, int $scheduledAt, int $rejectedStarts = 0): string
	{
		return self::getScheduledAgentPrefix($letterId) . "$scheduledAt, $rejectedStarts);";
	}

	public static function hasScheduledAgent(int $letterId): bool
	{
		return (bool)self::getScheduledAgents($letterId)->Fetch();
	}

	private static function getScheduledAgentPrefix(int $letterId): string
	{
		return '\Bitrix\Sender\MailingManager::chainSend(' . $letterId . ', ';
	}

	private static function getScheduledAgents(int $letterId): \CDBResult
	{
		return \CAgent::GetList(['ID' => 'DESC'], [
			'MODULE_ID' => 'sender',
			'NAME' => self::getScheduledAgentPrefix($letterId) . '%',
		]);
	}

	private function actualizeScheduledAgents(int $letterId, ?int $scheduledAt, int $interval): bool
	{
		$prefix = self::getScheduledAgentPrefix($letterId) . "$scheduledAt, ";
		$agents = self::getScheduledAgents($letterId);
		$preserved = false;
		while ($agent = $agents->Fetch())
		{
			if (
				$scheduledAt === null
				|| $preserved
				|| $agent['ACTIVE'] !== 'Y'
				|| !str_starts_with($agent['NAME'], $prefix)
			)
			{
				\CAgent::Delete((int)$agent['ID']);
				continue;
			}

			if ((int)$agent['AGENT_INTERVAL'] !== $interval)
			{
				\CAgent::Update((int)$agent['ID'], ['AGENT_INTERVAL' => $interval]);
			}
			$preserved = true;
		}

		return $preserved;
	}

	/**
	 * Get agent name.
	 *
	 * @param int $letterId Letter ID.
	 * @param bool|int $threadId
	 *
	 * @return string
	 */
	public static function getAgentName($letterId, $threadId = false)
	{
		$letterId = (int) $letterId;
		if (!$letterId)
		{
			return '';
		}

		return '\Bitrix\Sender\MailingManager::chainSend('. $letterId. ');';
	}
}
