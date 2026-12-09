<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service;

use Bitrix\Main\Loader;

final class IntegrationClassLocator
{
	public const CONVENTIONS = [
		'Bitrix\\%s\\Integration\\BizProc\\%s',
		'Bitrix\\%s\\Internal\\Integration\\Bizproc\\%s',
	];

	public function __construct(private readonly array $conventions = self::CONVENTIONS)
	{
	}

	public function candidates(string $module, string $tail): array
	{
		$moduleNamespace = ucfirst(mb_strtolower($module));

		$candidates = [];
		foreach ($this->conventions as $convention)
		{
			$candidates[] = sprintf($convention, $moduleNamespace, $tail);
		}

		return $candidates;
	}

	public function candidateFiles(string $module, string $tail): array
	{
		$directory = 'modules/' . mb_strtolower($module) . '/lib/';

		$files = [];
		foreach ($this->candidates($module, $tail) as $className)
		{
			$path = implode('/', array_slice(explode('\\', $className), 2)) . '.php';

			$files[] = $directory . $path;
			$files[] = $directory . mb_strtolower($path);
		}

		return $files;
	}

	public function locate(string $module, string $tail, string $contract): ?object
	{
		if ($module === '' || !Loader::includeModule($module))
		{
			return null;
		}

		foreach ($this->candidates($module, $tail) as $className)
		{
			if (!class_exists($className))
			{
				continue;
			}

			$instance = new $className();

			return $instance instanceof $contract ? $instance : null;
		}

		return null;
	}

	public function hasConventionFile(string $module, string $tail): bool
	{
		foreach ($this->candidateFiles($module, $tail) as $path)
		{
			if (Loader::getLocal($path) !== false)
			{
				return true;
			}
		}

		return false;
	}
}
