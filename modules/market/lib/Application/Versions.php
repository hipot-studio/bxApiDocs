<?php

namespace Bitrix\Market\Application;

class Versions
{
	public static function getTextChanges(array $versions): array
	{
		$result = [];

		if (!empty($versions)) {
			ksort($versions);
		}

		$index = 0;
		foreach ($versions as $version => $text) {
			$result[] = [
				'INDEX' => $index++,
				'VERSION' => $version,
				'TEXT' => $text,
			];
		}

		return $result;
	}

	public static function sanitizeText(string $text): string
	{
		$sanitizer = new \CBXSanitizer();
		$sanitizer->SetLevel(\CBXSanitizer::SECURE_LEVEL_MIDDLE);
		$sanitizer->DelTags(['img']);
		$sanitizer->AddTags(['a' => ['href', 'title', 'name', 'alt', 'target']]);
		$sanitizer->ApplyDoubleEncode(false);

		return (string)$sanitizer->SanitizeHtml($text);
	}

	public static function getHistory(array $versionsFormat, array $versionDates = []): array
	{
		$history = [];

		foreach ($versionsFormat as $item) {
			$version = (int)$item['VERSION'];

			$history[] = [
				'VERSION' => $version,
				'DATE' => isset($versionDates[$version]) ? (string)$versionDates[$version] : null,
				'TEXT' => (string)($item['TEXT'] ?? ''),
			];
		}

		usort($history, static fn(array $a, array $b): int => $b['VERSION'] <=> $a['VERSION']);

		return $history;
	}
}
