<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Debugger\Dto;

/**
 * Names of the properties of one node, split into what the debug journal shows as the inputs of the node,
 * as what it returned and as service settings of the panel. The three sets never intersect
 * ({@see \Bitrix\Bizproc\Internal\Service\Debugger\NodePropertyClassifier}).
 */
final class NodePropertyNames
{
	/**
	 * @param list<string> $inputs
	 * @param list<string> $outputs
	 * @param list<string> $service
	 */
	public function __construct(
		public readonly array $inputs,
		public readonly array $outputs,
		public readonly array $service,
	)
	{
	}
}
