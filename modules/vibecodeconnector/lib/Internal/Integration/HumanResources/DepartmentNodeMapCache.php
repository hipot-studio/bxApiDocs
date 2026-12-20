<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\HumanResources;

use Bitrix\Main\Application;
use Bitrix\Main\Security\Random;
use Bitrix\Vibecodeconnector\Internal\Config\ModuleOptions;

/**
 * Cross-request map of D/DR access codes to structure nodes, keyed by the structure generation and the candidate
 * codes. Structure events of humanresources reset it by changing the generation.
 */
class DepartmentNodeMapCache
{
	public const TTL = 3600;
	public const TABLE_ID = 'vibecodeconnector_department_node_map';
	public const GENERATION_OPTION = 'department_node_map_generation';
	private const CACHE_ID_PREFIX = 'vibecodeconnector_department_node_map_';

	/** Whether the generation was changed in this hit and nothing was stored since. */
	private static bool $forgottenInHit = false;

	public function __construct(
		private readonly ModuleOptions $moduleOptions = new ModuleOptions(),
	)
	{
	}

	/**
	 * @param string[] $candidateCodes
	 * @param callable(): array<string, int[]> $compute
	 *
	 * @return array<string, int[]>
	 */
	public function remember(array $candidateCodes, callable $compute): array
	{
		$managedCache = Application::getInstance()->getManagedCache();
		$cacheId = $this->cacheId($candidateCodes);
		if ($managedCache->read(self::TTL, $cacheId, self::TABLE_ID))
		{
			$cached = $managedCache->get($cacheId);
			if ($this->isNodeMap($cached))
			{
				return $cached;
			}
		}

		$value = $compute();
		if ($this->isNodeMap($value))
		{
			$managedCache->set($cacheId, $value);
			self::$forgottenInHit = false;
		}

		return $value;
	}

	public function forget(): void
	{
		if (self::$forgottenInHit)
		{
			return;
		}

		$this->moduleOptions->set(self::GENERATION_OPTION, Random::getString(16));
		self::$forgottenInHit = true;
	}

	private function isNodeMap(mixed $value): bool
	{
		if (!is_array($value))
		{
			return false;
		}

		foreach ($value as $code => $nodeIds)
		{
			if (
				!is_string($code)
				|| preg_match('/^DR?[1-9][0-9]*$/D', $code) !== 1
				|| !is_array($nodeIds)
				|| !array_is_list($nodeIds)
			)
			{
				return false;
			}

			foreach ($nodeIds as $nodeId)
			{
				if (!is_int($nodeId))
				{
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param string[] $candidateCodes
	 */
	private function cacheId(array $candidateCodes): string
	{
		$candidateCodes = array_values(array_unique(array_map('strval', $candidateCodes)));
		sort($candidateCodes, SORT_STRING);

		return self::CACHE_ID_PREFIX
			. $this->moduleOptions->get(self::GENERATION_OPTION)
			. '_'
			. md5(implode(',', $candidateCodes))
		;
	}
}
