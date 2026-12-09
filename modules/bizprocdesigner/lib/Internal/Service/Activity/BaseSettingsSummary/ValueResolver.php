<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service\Activity\BaseSettingsSummary;

/**
 * Item of the summary for a field whose value the property map can not name by itself: a call line, a schedule.
 */
interface ValueResolver
{
	/**
	 * @param array $property The map entry of the field the catalog lists.
	 * @param array $values Values of the base settings of the node, keyed by property name.
	 * @param array $documentType Document type the node works in.
	 * @param array $map The whole property map of the node: a field may be shown by the settings of others.
	 * @return ?SummaryItem Null leaves the item out of the summary.
	 */
	public function resolve(array $property, array $values, array $documentType, array $map = []): ?SummaryItem;
}
