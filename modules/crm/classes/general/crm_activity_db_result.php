<?php

use Bitrix\Crm\Activity\LightCounter\ActCounterLightTimeRepo;
use Bitrix\Crm\V2\Internal\Service\Activity\Read\FormActivityConcealment;
use Bitrix\Main\DI\ServiceLocator;

class CCrmActivityDbResult extends CDBResult
{
	private $selectFields = null;
	private $selectCommunications = false;

	private ?array $records = null;
	private int $currentRecordsIndex = 0;

	/** The rows the cut of the communications reads ahead and cuts at once. */
	private const CONCEALMENT_BATCH_SIZE = 100;

	/** The cut of the communications of the page; null when nothing may be closed to its reader. */
	private ?FormActivityConcealment $communicationsConcealment = null;

	/** @var list<array>|null the rows read ahead and cut, not handed over yet; null while nothing is read ahead */
	private ?array $concealmentBatch = null;
	private bool $isStreamOver = false;

	/**
	 * @param FormActivityConcealment|null $concealment the cut of the reader of a selection under the check
	 * of the permissions, when something may be closed to him; the rows are then read ahead by batches of
	 * {@see self::CONCEALMENT_BATCH_SIZE} and every batch is cut at once
	 */
	public function __construct($res, $selectFields = [], ?FormActivityConcealment $concealment = null)
	{
		parent::__construct($res);

		if (!is_array($selectFields))
		{
			$selectFields = [];
		}
		$this->selectFields = $selectFields;
		$this->selectCommunications = in_array('COMMUNICATIONS', $selectFields, true);
		if ($this->selectCommunications && $concealment?->mayClose())
		{
			$this->communicationsConcealment = $concealment;
		}
	}

	public function Fetch()
	{
		$additionalFields = [
			'LIGHT_COUNTER_AT',
			'IS_INCOMING_CHANNEL'
		];

		if (
			!empty(array_intersect($additionalFields, $this->selectFields))
			&& in_array('ID', $this->selectFields, true)
		)
		{
			return $this->getNextFetchedRecord();
		}

		if ($this->communicationsConcealment !== null)
		{
			return $this->getNextRecordOfTheBatch();
		}

		return $this->fetchOneRecord();
	}

	/**
	 * The next row of the batch the cut read ahead; the next batch is read once the batch is handed over. Rows
	 * are handed over in the order of the stream, every one of them, with the identifier or without it.
	 */
	private function getNextRecordOfTheBatch()
	{
		if ($this->concealmentBatch === null || $this->concealmentBatch === [])
		{
			$this->concealmentBatch = $this->readTheNextBatch();
		}

		return $this->concealmentBatch === [] ? false : array_shift($this->concealmentBatch);
	}

	/** @return list<array> */
	private function readTheNextBatch(): array
	{
		$records = [];
		while (!$this->isStreamOver && count($records) < self::CONCEALMENT_BATCH_SIZE)
		{
			$record = $this->fetchOneRecord();
			if (!$record)
			{
				$this->isStreamOver = true;
				break;
			}
			$records[] = $record;
		}

		return $records === [] ? [] : array_values($this->withoutClosedClients($records));
	}

	/**
	 * The communications of the rows a user reads, with the clients closed to him named as hidden ones: asked
	 * about all the rows given at once - a batch read ahead, or the whole page the additional fields keep.
	 */
	private function withoutClosedClients(array $records): array
	{
		$communications = [];
		foreach ($records as $record)
		{
			if (isset($record['ID']) && is_array($record['COMMUNICATIONS'] ?? null))
			{
				$communications[(int)$record['ID']] = $record['COMMUNICATIONS'];
			}
		}

		$cut = $this->communicationsConcealment->communicationsOfActivities($communications);
		foreach ($records as $index => $record)
		{
			if (isset($record['ID'], $cut[(int)$record['ID']]))
			{
				$records[$index]['COMMUNICATIONS'] = $cut[(int)$record['ID']];
			}
		}

		return $records;
	}

	private function getNextFetchedRecord()
	{
		return $this->getAllRecords()[$this->currentRecordsIndex++] ?? false;
	}
	private function getAllRecords()
	{
		if (is_array($this->records))
		{
			return $this->records;
		}

		$this->records = [];
		$this->currentRecordsIndex = 0;
		while ($record = $this->fetchOneRecord())
		{
			// A selection without the identifier keeps every row: the rows are not told apart by a key they lack.
			if (isset($record['ID']))
			{
				$this->records[$record['ID']] = $record;
			}
			else
			{
				$this->records[] = $record;
			}
		}
		if (empty($this->records))
		{
			return $this->records;
		}

		if (in_array('IS_INCOMING_CHANNEL', $this->selectFields, true))
		{
			$this->records = $this->appendIncomingChannelFieldToRecords($this->records);
		}

		if (in_array('LIGHT_COUNTER_AT', $this->selectFields, true))
		{
			$this->records = $this->appendLightTimeFieldToRecords($this->records);
		}

		if ($this->communicationsConcealment !== null)
		{
			$this->records = $this->withoutClosedClients($this->records);
		}

		// The rows are handed over by their place in the page.
		return $this->records = array_values($this->records);
	}

	private function appendIncomingChannelFieldToRecords(array $records): array
	{
		$incomingChannelRecords = array_column(
			\Bitrix\Crm\Activity\Entity\IncomingChannelTable::query()
				->whereIn('ACTIVITY_ID', array_keys($records))
				->setSelect(['ACTIVITY_ID'])
				->fetchAll()
			,
			'ACTIVITY_ID'
		);
		foreach ($records as $id => $record)
		{
			$records[$id]['IS_INCOMING_CHANNEL'] = (in_array($id, $incomingChannelRecords, false) ? 'Y' : 'N');
		}
		return array_values($records);
	}

	private function appendLightTimeFieldToRecords(array $records): array
	{
		/** @var ActCounterLightTimeRepo $lightCounterRepo */
		$lightCounterRepo = ServiceLocator::getInstance()->get('crm.activity.actcounterlighttimerepo');
		$ids = array_column($records, 'ID');

		$arrLightTimeAt = $lightCounterRepo->queryLightTimeByActivityIds($ids);

		foreach ($records as &$record)
		{
			$actId = $record['ID'];
			$record['LIGHT_COUNTER_AT'] = $arrLightTimeAt[$actId] ?? null;
		}
		return $records;
	}

	private function fetchOneRecord()
	{
		if ($result = parent::Fetch())
		{
			if (array_key_exists('SETTINGS', $result))
			{
				$result['SETTINGS'] = is_string($result['SETTINGS']) ? unserialize($result['SETTINGS'],
					['allowed_classes' => false]) : [];
			}

			if (array_key_exists('PROVIDER_PARAMS', $result))
			{
				$result['PROVIDER_PARAMS'] = is_string($result['PROVIDER_PARAMS'])
					? unserialize($result['PROVIDER_PARAMS'], ['allowed_classes' => false]) : [];
			}

			if ($this->selectCommunications)
			{
				$result['COMMUNICATIONS'] = CCrmActivity::GetCommunications($result['ID']);
			}

			if (isset($result['SUBJECT']))
			{
				$result['SUBJECT'] = \Bitrix\Main\Text\Emoji::decode($result['SUBJECT']);
			}
			if (isset($result['DESCRIPTION']))
			{
				$result['DESCRIPTION'] = \Bitrix\Main\Text\Emoji::decode($result['DESCRIPTION']);
			}

			foreach (CCrmActivity::getDateTimeFields() as $dateTimeField)
			{
				$rawDateTimeField = $dateTimeField . '_RAW';
				if (isset($result[$rawDateTimeField]) && !empty([$rawDateTimeField]))
				{
					$result[$dateTimeField] =
						(new \Bitrix\Main\Type\DateTime($result[$rawDateTimeField], 'Y-m-d H:i:s'))->toString(); // date become string in user timezone
				}
				unset($result[$rawDateTimeField]);
			}
		}
		return $result;
	}
}
