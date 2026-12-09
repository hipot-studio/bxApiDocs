<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger;

use Bitrix\Bizproc\Internal\Service\Debugger\Dto\NodePropertyNames;

/**
 * Which properties of a node the debug journal shows as its inputs, which as what it returned and which as
 * service settings of the unified panel.
 *
 * Every source of the verdict is handed in: the RETURN map of the activity and the closed list of service
 * names belong to their own providers, and the classifier neither asks them nor copies them. The caption of
 * the node is the single exception - it is service wherever the closed list comes from.
 *
 * An overlap is settled by the first match in the order of ADR §3 - service, then outputs, then inputs - so
 * a service property the activity also declares among RETURN never reaches the journal as data of the node.
 */
final class NodePropertyClassifier
{
	private const TITLE_PROPERTY = 'Title';

	/**
	 * @param list<string> $propertyNames names the template gave the node
	 * @param array<string, mixed> $returnProperties RETURN map of the activity, keyed by property name
	 * @param list<string> $serviceNames closed list of the service properties of the panel
	 */
	public function classify(array $propertyNames, array $returnProperties, array $serviceNames): NodePropertyNames
	{
		$closedServiceList = array_fill_keys($serviceNames, true);
		$closedServiceList[self::TITLE_PROPERTY] = true;

		$inputs = [];
		$outputs = [];
		$service = [];
		foreach ($propertyNames as $name)
		{
			if (isset($closedServiceList[$name]))
			{
				$service[] = $name;
			}
			elseif (array_key_exists($name, $returnProperties))
			{
				$outputs[] = $name;
			}
			else
			{
				$inputs[] = $name;
			}
		}

		return new NodePropertyNames($inputs, $outputs, $service);
	}
}
