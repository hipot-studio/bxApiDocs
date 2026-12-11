<?php

namespace Bitrix\Crm\Integration\UI\EntityEditor;

final class ReturningLeadSections
{
	private const SHOW_ALWAYS_FLAG = 1;
	private const PROJECTED_SECTIONS = 'crmReturningLeadSections';

	public function apply(array $config, array $source, array $defaults, array $availableFields): array
	{
		$sections = $this->getSections($config);
		$sectionNames = array_fill_keys(array_column($sections, 'name'), true);
		$standardNames = array_fill_keys(array_column($this->getSections($defaults), 'name'), true);
		$projectedSections = $this->getProjectedSections($config);
		$usedFields = [];
		foreach ($sections as $section)
		{
			$usedFields += array_fill_keys(array_column($section['elements'] ?? [], 'name'), true);
		}

		foreach ($this->getSections($source) as $section)
		{
			$name = $section['name'] ?? '';
			if (
				$name === ''
				|| isset($standardNames[$name])
				|| isset($sectionNames[$name])
				|| isset($projectedSections[$name])
			)
			{
				continue;
			}

			$elements = [];
			$hasShownAlways = false;
			foreach ($section['elements'] ?? [] as $field)
			{
				$fieldName = $field['name'] ?? '';
				if ($fieldName === '' || !isset($availableFields[$fieldName]) || isset($usedFields[$fieldName]))
				{
					continue;
				}

				$elements[$fieldName] = $field;
				$hasShownAlways = $hasShownAlways || ((int)($field['optionFlags'] ?? 0) & self::SHOW_ALWAYS_FLAG);
			}
			if (!$hasShownAlways)
			{
				continue;
			}

			$section['elements'] = array_values($elements);
			$columnIndex = $this->getFirstColumnIndex($config);
			if ($columnIndex === null)
			{
				$config = [['name' => 'default_column', 'type' => 'column', 'elements' => $config]];
				$columnIndex = 0;
			}
			$config[$columnIndex]['elements'][] = $section;

			$sectionNames[$name] = true;
			$projectedSections[$name] = true;
			$usedFields += array_fill_keys(array_keys($elements), true);
		}

		if ($projectedSections !== [])
		{
			foreach ($config as &$column)
			{
				if (($column['type'] ?? '') === 'column')
				{
					// Column data survives native section removal and is saved only when the layout is edited.
					$column['data'][self::PROJECTED_SECTIONS] = array_keys($projectedSections);
				}
			}
			unset($column);
		}

		return $config;
	}

	private function getProjectedSections(array $config): array
	{
		$result = [];
		foreach ($config as $column)
		{
			if (($column['type'] ?? '') !== 'column')
			{
				continue;
			}
			$names = $column['data'][self::PROJECTED_SECTIONS] ?? [];
			foreach (is_array($names) ? $names : [] as $name)
			{
				if (is_string($name) && $name !== '')
				{
					$result[$name] = true;
				}
			}
		}

		return $result;
	}

	private function getSections(array $config): array
	{
		$sections = [];
		foreach ($config as $element)
		{
			if (($element['type'] ?? '') === 'column')
			{
				$sections = array_merge($sections, $this->getSections($element['elements'] ?? []));
			}
			elseif (($element['type'] ?? '') === 'section')
			{
				$sections[] = $element;
			}
		}

		return $sections;
	}

	private function getFirstColumnIndex(array $config): int|string|null
	{
		foreach ($config as $index => $element)
		{
			if (($element['type'] ?? '') === 'column')
			{
				return $index;
			}
		}

		return null;
	}
}
