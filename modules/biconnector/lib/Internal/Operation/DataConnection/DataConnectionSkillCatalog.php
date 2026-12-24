<?php

namespace Bitrix\BIConnector\Internal\Operation\DataConnection;

final class DataConnectionSkillCatalog
{
	public const PREFIX = 'BICONNECTOR_DATA_CONNECTION_SKILL_';
	public const RULES = self::PREFIX . 'RULES';
	public const SHIPPED_LANGUAGES = ['ru', 'en', 'de', 'kz'];

	private const SECTIONS = [
		['id' => 'start', 'parts' => 1],
		['id' => 'readiness', 'parts' => 1],
		['id' => 'source', 'parts' => 1],
		['id' => 'input', 'parts' => 1],
		['id' => 'selection', 'parts' => 1],
		['id' => 'confirmation', 'parts' => 1],
		['id' => 'descriptions', 'parts' => 1],
		['id' => 'verify', 'parts' => 1],
		['id' => 'resume', 'parts' => 1],
		['id' => 'errors', 'parts' => 1],
	];

	public function __construct(private readonly string $sourceFile = __FILE__)
	{
	}

	public function sections(): array
	{
		return self::SECTIONS;
	}

	public function keys(): array
	{
		$keys = [self::RULES];
		foreach (self::SECTIONS as $section)
		{
			$keys[] = self::PREFIX . strtoupper($section['id']) . '_SUMMARY';
			$keys[] = self::PREFIX . strtoupper($section['id']) . '_1';
		}

		return $keys;
	}

	public function ownPhrases(string $language): array
	{
		if (!in_array($language, self::SHIPPED_LANGUAGES, true))
		{
			return [];
		}

		$directory = dirname($this->sourceFile);
		while ($directory !== '/' && $directory !== '.' && $directory !== '')
		{
			if (is_dir($directory . '/lang'))
			{
				$file = $directory . '/lang/' . $language . substr($this->sourceFile, strlen($directory));
				if (!is_file($file))
				{
					return [];
				}
				$MESS = [];
				include $file;

				return array_filter($MESS, 'is_string');
			}
			$directory = dirname($directory);
		}

		return [];
	}
}
