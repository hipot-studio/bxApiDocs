<?php

namespace Bitrix\Sender\Segment;

use Bitrix\Sender\Connector;
use Bitrix\Sender\Integration\Sender\Connectors\Contact;

/**
 * Filter sources of the segment form as its final post should save them.
 *
 * The form keeps the fields of a filter source in a hidden input, which only the answer of
 * getFilterData fills, while getFilterData itself has already saved the applied filter and
 * started the snapshot. A post sent before that answer, or after an answer that never came,
 * carries the fields as they were before the filter was applied, and saving them would put
 * an older filter into the source than the one its snapshot is built from. So a filter source
 * the segment already has under the same filter identifier keeps its saved fields.
 *
 * The contact sets are a filter connector too, but the form posts them from the tile selector,
 * not from a filter, and getFilterData never saves them: their posted fields are kept.
 */
final class FormFilterEndpoints
{
	/** @var callable(array): bool */
	private $isFilter;

	/**
	 * @param callable(array): bool|null $isFilter Whether the source is a filter of getFilterData.
	 */
	public function __construct(?callable $isFilter = null)
	{
		$this->isFilter = $isFilter ?? static function (array $endpoint): bool {
			$connector = Connector\Manager::getConnector($endpoint);

			return $connector instanceof Connector\BaseFilter && !($connector instanceof Contact);
		};
	}

	/**
	 * @param array $postedEndpoints Sources of the post, as Connector\Manager::getEndpointFromFields returns them.
	 * @param array $savedEndpoints Sources of the segment, as Entity\Segment::getData returns them.
	 * @return array The posted sources, filter sources saved under the same filter taking the saved fields.
	 */
	public function withSavedFields(array $postedEndpoints, array $savedEndpoints): array
	{
		foreach ($postedEndpoints as $key => $endpoint)
		{
			if (!is_array($endpoint))
			{
				continue;
			}

			$saved = $this->findSaved($savedEndpoints, $endpoint);
			if ($saved === null || !($this->isFilter)($endpoint))
			{
				continue;
			}

			$postedEndpoints[$key]['FIELDS'] = $saved['FIELDS'] ?? null;
		}

		return $postedEndpoints;
	}

	/**
	 * The last match wins: getFilterData appends the source it saves after the others.
	 */
	private function findSaved(array $savedEndpoints, array $endpoint): ?array
	{
		$filterId = (string)($endpoint['FILTER_ID'] ?? '');
		if ($filterId === '')
		{
			return null;
		}

		$found = null;
		foreach ($savedEndpoints as $saved)
		{
			if (
				is_array($saved)
				&& (string)($saved['FILTER_ID'] ?? '') === $filterId
				&& (string)($saved['CODE'] ?? '') === (string)($endpoint['CODE'] ?? '')
				&& (string)($saved['MODULE_ID'] ?? '') === (string)($endpoint['MODULE_ID'] ?? '')
			)
			{
				$found = $saved;
			}
		}

		return $found;
	}
}
