<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Install;

use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\RequestTemplate\Enum\TemplateType;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateClusterTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTable;
use Bitrix\AiAssistant\RequestTemplate\Model\RequestTemplateTextTable;
use Bitrix\AiAssistant\RequestTemplate\Repository\Transaction;
use Bitrix\AiAssistant\RequestTemplate\Service\VersionPolicy;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Data\AddResult;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;

/**
 * Inserts the start set into the catalog. Only the records whose zone rule lets the zone of the portal
 * in are taken, and only the clusters at least one of them points to. Clusters and records that are
 * already there, by CODE and TEMPLATE_KEY, are skipped and never rewritten: this guards against a
 * second run, it is not a reload.
 *
 * The whole set goes in one transaction, so a failure halfway leaves no part of it behind and the
 * next run starts over. Nothing is thrown: the installer and the agent only get a result.
 */
final class StartSetInstaller
{
	/** The zone of a portal that reports none. */
	private const DEFAULT_ZONE = 'ru';

	private readonly array $clusters;
	private readonly array $items;
	private readonly VersionPolicy $versionPolicy;

	/**
	 * @param list<array{code: string, sort: int, titles: array<string, string>}>|null $clusters
	 * @param list<array<string, mixed>>|null $items in the shape of {@see StartSet::items()}
	 */
	public function __construct(?array $clusters = null, ?array $items = null, ?VersionPolicy $versionPolicy = null)
	{
		$this->clusters = $clusters ?? StartSet::clusters();
		$this->items = $items ?? StartSet::items();
		$this->versionPolicy = $versionPolicy ?? new VersionPolicy();
	}

	/**
	 * @param string|null $zone the zone of the portal by default
	 * @return Result data: array{created: int, skipped: int}, counted over the records of the zone
	 */
	public function install(?string $zone = null): Result
	{
		try
		{
			$zone = strtolower(trim($zone ?? PortalDetails::getPortalZone()));
			$zone = $zone === '' ? self::DEFAULT_ZONE : $zone;

			return Transaction::run(fn(): Result => $this->write($zone));
		}
		catch (\Throwable $exception)
		{
			return (new Result())->addError(new Error(
				'The start set of request templates was not installed: ' . $exception->getMessage(),
			));
		}
	}

	private function write(string $zone): Result
	{
		$result = new Result();

		$items = array_values(array_filter(
			$this->items,
			fn(array $item): bool => $this->isAllowedIn($zone, $item['zones'] ?? []),
		));
		$usedClusters = array_fill_keys(array_column($items, 'cluster'), true);
		$clusters = array_values(array_filter(
			$this->clusters,
			static fn(array $cluster): bool => isset($usedClusters[$cluster['code']]),
		));

		$existingCodes = $this->existingValues(
			RequestTemplateClusterTable::query(),
			'CODE',
			array_column($clusters, 'code'),
		);
		foreach ($clusters as $cluster)
		{
			if (isset($existingCodes[$cluster['code']]))
			{
				continue;
			}

			$added = RequestTemplateClusterTable::add([
				'CODE' => $cluster['code'],
				'SORT' => $cluster['sort'],
				'TITLES' => Json::encode($cluster['titles']),
			]);
			if (!$this->isWritten($added, 'cluster ' . $cluster['code'], $result))
			{
				return $result;
			}
		}

		$existingKeys = $this->existingValues(
			RequestTemplateTable::query(),
			'TEMPLATE_KEY',
			array_column($items, 'key'),
		);
		$counters = ['created' => 0, 'skipped' => 0];
		foreach ($items as $item)
		{
			if (isset($existingKeys[$item['key']]))
			{
				$counters['skipped']++;

				continue;
			}

			if (!$this->insertItem($item, $result))
			{
				return $result;
			}
			$counters['created']++;
		}

		return $result->setData($counters);
	}

	/**
	 * A record without a well-formed rule is left out: a forgotten rule must not open it to every zone.
	 *
	 * @param array{only?: list<string>, except?: list<string>} $zones
	 */
	private function isAllowedIn(string $zone, array $zones): bool
	{
		if (isset($zones['only']))
		{
			return in_array($zone, $zones['only'], true);
		}

		if (isset($zones['except']))
		{
			return !in_array($zone, $zones['except'], true);
		}

		return false;
	}

	/** @param array<string, mixed> $item */
	private function insertItem(array $item, Result $result): bool
	{
		$key = (string)$item['key'];
		$instructions = array_map(
			static fn(array $text): string => $text['instruction'],
			$item['texts'],
		);

		$added = RequestTemplateTable::add([
			'TEMPLATE_KEY' => $key,
			'TYPE' => TemplateType::System->value,
			'OWNER_ID' => 0,
			'VERSION' => VersionPolicy::INITIAL_VERSION,
			'INSTRUCTION_HASH' => $this->versionPolicy->hash($instructions),
			'CLUSTER_CODE' => $item['cluster'],
			'SORT' => (int)$item['sort'],
			'IS_NEW' => (bool)$item['isNew'],
			'IS_ACTIVE' => (bool)$item['active'],
			'IS_RECOMMENDED' => (bool)$item['recommended'],
			'SURFACES' => $this->packList($item['surfaces']),
			'DATE_CREATE' => new DateTime(),
		]);
		if (!$this->isWritten($added, 'record ' . $key, $result))
		{
			return false;
		}

		foreach ($item['texts'] as $language => $text)
		{
			$addedText = RequestTemplateTextTable::add([
				'TEMPLATE_ID' => (int)$added->getId(),
				'LANGUAGE_ID' => (string)$language,
				'TITLE' => $text['title'],
				'INSTRUCTION' => $text['instruction'],
			]);
			if (!$this->isWritten($addedText, 'text ' . $language . ' of the record ' . $key, $result))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string[] $values
	 * @return array<string, true>
	 */
	private function existingValues(Query $query, string $field, array $values): array
	{
		if ($values === [])
		{
			return [];
		}

		$rows = $query
			->setSelect([$field])
			->whereIn($field, $values)
			->fetchAll()
		;

		return array_fill_keys(array_map(static fn(array $row): string => (string)$row[$field], $rows), true);
	}

	/**
	 * Stored wrapped in commas (",chat_main,chat_sidebar,"), the shape a LIKE matches a whole element by.
	 *
	 * @param list<string> $values
	 */
	private function packList(array $values): ?string
	{
		return $values === [] ? null : ',' . implode(',', $values) . ',';
	}

	private function isWritten(AddResult $added, string $place, Result $result): bool
	{
		if ($added->isSuccess())
		{
			return true;
		}

		foreach ($added->getErrorMessages() as $message)
		{
			$result->addError(new Error('The ' . $place . ' of the start set was not written: ' . $message));
		}

		return false;
	}
}
