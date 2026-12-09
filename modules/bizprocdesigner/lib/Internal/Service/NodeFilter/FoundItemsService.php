<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\NodeFilter;

use Bitrix\Bizproc\FieldType;
use Bitrix\Bizproc\Public\Service\LastValues\LastValuesService;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;
use Bitrix\Main\Application;
use Bitrix\Main\Security\Random;

/**
 * The only place the server contour of the found items knows about the snapshot of the last run and
 * about the documents it lists. Three operations: the available items of a node's filter result, the
 * values of one of them, and the removal of the filter-result entries from a snapshot map.
 *
 * Identifiers of the found documents never leave the server: an item is addressed by its position in
 * the very list this service handed out, and the position is resolved back to a document here.
 */
final class FoundItemsService
{
	/** The snapshot is missing or outdated by the template version. */
	private const STATE_NO_SNAPSHOT = 'no-snapshot';

	/** The filter ran with an empty result, or no result remains available after document ACL checks. */
	private const STATE_EMPTY = 'empty';

	private const STATE_READY = 'ready';

	/**
	 * Property the filter block of a node saves its result projections into; the keys of the map are the
	 * property names the snapshot addresses those results by.
	 *
	 * @see \Bitrix\Bizproc\Public\Activity\Mixins\NodeFilterResultProperties::FILTER_RETURN_PROPERTIES_MAP
	 */
	private const FILTER_RETURN_PROPERTIES_MAP = 'FilterReturnPropertiesMap';

	private const FILTER_RESULT_ALL_SUFFIX = '_all';

	private const CHECK_SESSION = 'bizprocdesigner_node_filter_check';
	private const CHECK_ID_LENGTH = 32;
	private const KEPT_CHECKS_LIMIT = 10;

	public function __construct(
		private readonly FoundDocumentReader $documentReader = new FoundDocumentReader(),
	)
	{
	}

	/**
	 * Available items of the filter result, numbered from one along the filtered list. An unknown
	 * expression, an expression outside the filter results of the template and an entry of another type
	 * are answered with an empty list: the data block must open in any case.
	 *
	 * @return array{
	 *     state: string,
	 *     items: list<array{id: string, title: string, url: string}>,
	 *     hasMore: bool,
	 * }
	 */
	public function getFoundItems(int $templateId, string $expression, int $userId): array
	{
		$collection = $this->collectAvailableDocuments($templateId, $expression, $userId);

		$items = [];
		foreach ($collection['documents'] as $index => $document)
		{
			// numbering follows the filtered list: gaps would disclose the existence of documents the
			// user may not see
			$items[] = [
				'id' => (string)($index + 1),
				'title' => $document['title'],
				'url' => $document['url'],
			];
		}

		return [
			'state' => $collection['state'],
			'items' => $items,
			'hasMore' => $collection['hasMore'],
		];
	}

	/**
	 * Values of the requested fields of one item. Null is the single refusal of the surface - no such
	 * position, no right on the document, no document any more - so the caller cannot tell the reasons
	 * apart. An empty list of fields is an empty map, not a refusal. With $checkId the position addresses the
	 * list of that check, and a check id unknown for the template and the expression is the same refusal.
	 *
	 * @param list<string> $fields
	 * @return array<string, array{
	 *     value: mixed,
	 *     type: string,
	 *     multiple: bool,
	 *     truncated: bool,
	 *     totalCount: int|null,
	 * }>|null
	 */
	public function getItemValues(
		int $templateId,
		string $expression,
		string $itemId,
		array $fields,
		int $userId,
		?string $checkId = null,
	): ?array
	{
		$position = $this->parsePosition($itemId);
		if ($position === null)
		{
			return null;
		}

		if ($checkId !== null)
		{
			$document = $this->findCheckedDocument($templateId, $expression, $checkId, $position, $userId);
		}
		else
		{
			// the list is rebuilt so the position is resolved against the very same filtered list, and the
			// right on the document is checked again on this request. The walk stops at the position asked
			// for: the rights and the title of every document past it are reads nobody needs here
			$collection = $this->collectAvailableDocuments($templateId, $expression, $userId, $position);
			$document = $collection['documents'][$position - 1] ?? null;
		}
		if ($document === null)
		{
			return null;
		}

		try
		{
			return $this->documentReader->readValues($document['documentId'], $fields);
		}
		catch (\Throwable)
		{
			// the same single refusal as a missing position: a provider throwing on a document that has
			// just been removed must not send its message to the client
			return null;
		}
	}

	/**
	 * Readable documents of one check of a filter, in the order of its items: the values of a checked
	 * item are resolved against this list, as the values of the last run are against the snapshot. Each check
	 * is kept apart under the returned id, so checks of the same filter in other tabs do not replace it; only
	 * the latest checks are kept.
	 *
	 * @param list<array{string, string, string}> $documentIds
	 */
	public function rememberCheckedDocuments(
		int $templateId,
		string $blockId,
		string $filterId,
		array $documentIds,
	): string
	{
		$checkId = Random::getString(self::CHECK_ID_LENGTH, true);
		$session = Application::getInstance()->getLocalSession(self::CHECK_SESSION);
		$checks = $session->getData();
		$checks[$checkId] = [
			'templateId' => $templateId,
			'expression' => '{=' . $blockId . ':' . $filterId . self::FILTER_RESULT_ALL_SUFFIX . '}',
			'documentIds' => array_values($documentIds),
		];
		$session->setData(array_slice($checks, -self::KEPT_CHECKS_LIMIT, null, true));

		return $checkId;
	}

	/**
	 * Snapshot map without the entries of the node filter results: their identifiers of found documents
	 * are not handed to the client. The removal is narrow on purpose - document entries of the other
	 * groups of the data block keep their values.
	 *
	 * @param array<string, array> $values
	 * @return array<string, array>
	 */
	public function excludeFilterResults(int $templateId, array $values): array
	{
		if ($values === [])
		{
			return $values;
		}

		$filterResults = $this->collectFilterResultExpressions($templateId);

		return $filterResults === [] ? $values : array_diff_key($values, $filterResults);
	}

	/**
	 * Documents of the collection the caller may read, in the order of the snapshot. With $stopAfter the
	 * walk ends once that many are collected, and the list is a prefix; the state stays truthful either
	 * way, because a prefix is only cut short after something was found, and hasMore is read off the
	 * snapshot entry rather than off the walk.
	 *
	 * @return array{
	 *     documents: list<array{documentId: array, title: string, url: string}>,
	 *     state: string,
	 *     hasMore: bool,
	 * }
	 */
	private function collectAvailableDocuments(
		int $templateId,
		string $expression,
		int $userId,
		?int $stopAfter = null,
	): array
	{
		$filterResults = $this->collectFilterResultExpressions($templateId);
		if (!isset($filterResults[$expression]))
		{
			// narrow surface: an expression the filters of the template do not publish tells nothing,
			// not even whether a snapshot exists
			return $this->emptyCollection(self::STATE_NO_SNAPSHOT);
		}

		$snapshot = (new LastValuesService())->getInspectorSnapshot($templateId, $userId);
		if ($snapshot === null)
		{
			return $this->emptyCollection(self::STATE_NO_SNAPSHOT);
		}

		$entry = $snapshot->values[$expression] ?? null;
		if ($entry === null && $snapshot->captureKind === 'trigger' && $snapshot->completedAt === null)
		{
			return $this->emptyCollection(self::STATE_NO_SNAPSHOT);
		}
		if (!$this->isDocumentCollection($entry))
		{
			return $this->emptyCollection(self::STATE_EMPTY);
		}

		$documents = [];
		foreach ($entry['value'] as $rawDocumentId)
		{
			$document = $this->documentReader->read($rawDocumentId, $userId);
			if ($document === null)
			{
				continue;
			}

			$documents[] = $document;
			if ($stopAfter !== null && count($documents) >= $stopAfter)
			{
				break;
			}
		}

		return [
			'documents' => $documents,
			// a list emptied by the rights answers the same way as a filter that found nothing
			'state' => $documents === [] ? self::STATE_EMPTY : self::STATE_READY,
			// only a cut snapshot raises the flag; the difference made by the rights stays inside. An
			// empty list never raises it: the cut part is unchecked by the rights, and telling about it
			// where nothing is shown would tell of documents the user may not see
			'hasMore' => $documents !== [] && $this->isSnapshotTruncated($entry),
		];
	}

	private function findCheckedDocument(
		int $templateId,
		string $expression,
		string $checkId,
		int $position,
		int $userId,
	): ?array
	{
		$check = Application::getInstance()->getLocalSession(self::CHECK_SESSION)->getData()[$checkId] ?? null;
		if (
			!is_array($check)
			|| ($check['templateId'] ?? null) !== $templateId
			|| ($check['expression'] ?? null) !== $expression
		)
		{
			return null;
		}

		$documentId = $check['documentIds'][$position - 1] ?? null;

		return $documentId === null ? null : $this->documentReader->read($documentId, $userId);
	}

	/**
	 * @return array{documents: list<never>, state: string, hasMore: bool}
	 */
	private function emptyCollection(string $state): array
	{
		return ['documents' => [], 'state' => $state, 'hasMore' => false];
	}

	private function isDocumentCollection(mixed $entry): bool
	{
		return is_array($entry)
			&& ($entry['type'] ?? '') === FieldType::DOCUMENT
			&& ($entry['multiple'] ?? false) === true
			&& is_array($entry['value'] ?? null);
	}

	private function isSnapshotTruncated(array $entry): bool
	{
		if (($entry['truncated'] ?? false) === true)
		{
			return true;
		}

		$totalCount = $entry['totalCount'] ?? null;

		return is_int($totalCount) && count($entry['value']) < $totalCount;
	}

	/**
	 * Position of the item in the list handed out by getFoundItems(): the client passes the id back as
	 * it got it, so anything but a positive decimal number is not a position of that list.
	 */
	private function parsePosition(string $itemId): ?int
	{
		return preg_match('/^[1-9][0-9]*$/D', $itemId) === 1 ? (int)$itemId : null;
	}

	/**
	 * Expressions the filter results of the template are addressed by, in the shape the snapshot keys
	 * them. This is the whole surface the actions accept and the whole set excludeFilterResults() cuts.
	 *
	 * @return array<string, true>
	 */
	private function collectFilterResultExpressions(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		$row = WorkflowTemplateTable::query()
			->where('ID', $templateId)
			->setSelect(['TEMPLATE'])
			->setLimit(1)
			->exec()
			->fetch()
		;

		$activities = is_array($row) ? ($row['TEMPLATE'] ?? null) : null;

		return is_array($activities) ? $this->walkFilterResults($activities) : [];
	}

	/**
	 * @return array<string, true>
	 */
	private function walkFilterResults(array $activities): array
	{
		$expressions = [];

		foreach ($activities as $activity)
		{
			if (!is_array($activity))
			{
				continue;
			}

			$blockId = (string)($activity['Name'] ?? '');
			$returnPropertiesMap = $activity['Properties'][self::FILTER_RETURN_PROPERTIES_MAP] ?? null;

			if ($blockId !== '' && is_array($returnPropertiesMap))
			{
				foreach (array_keys($returnPropertiesMap) as $property)
				{
					$expressions['{=' . $blockId . ':' . $property . '}'] = true;
				}
			}

			if (is_array($activity['Children'] ?? null))
			{
				$expressions += $this->walkFilterResults($activity['Children']);
			}
		}

		return $expressions;
	}
}
