<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * Maps activity names of a `TYPE=Nodes` template to the top level node that owns them.
 * A top level node is a direct child of the template root; inner activities of complex nodes
 * and loops are lifted to their node.
 */
final class ActivityOwnerMap
{
	/**
	 * @param array<string, string> $owners activity name => node name
	 */
	private function __construct(
		private readonly ?string $rootName,
		private readonly array $owners,
	)
	{
	}

	public static function fromTemplate(array $rootActivity): self
	{
		if (array_is_list($rootActivity))
		{
			$rootActivity = is_array($rootActivity[0] ?? null) ? $rootActivity[0] : [];
		}

		$rootName = (string)($rootActivity['Name'] ?? '');
		$owners = [];
		foreach ((array)($rootActivity['Children'] ?? []) as $node)
		{
			$nodeName = is_array($node) ? (string)($node['Name'] ?? '') : '';
			if ($nodeName === '' || $nodeName === $rootName)
			{
				continue;
			}
			self::collect($node, $nodeName, $rootName, $owners);
		}

		return new self($rootName === '' ? null : $rootName, $owners);
	}

	public function ownerOf(string $activityName): ?string
	{
		return $this->owners[$activityName] ?? null;
	}

	public function isRoot(string $activityName): bool
	{
		return $this->rootName !== null && $activityName === $this->rootName;
	}

	private static function collect(array $activity, string $nodeName, string $rootName, array &$owners): void
	{
		$name = (string)($activity['Name'] ?? '');
		if ($name !== '' && $name !== $rootName && !isset($owners[$name]))
		{
			$owners[$name] = $nodeName;
		}

		foreach ((array)($activity['Children'] ?? []) as $child)
		{
			if (is_array($child))
			{
				self::collect($child, $nodeName, $rootName, $owners);
			}
		}
	}
}
