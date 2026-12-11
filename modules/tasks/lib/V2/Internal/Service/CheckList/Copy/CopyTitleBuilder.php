<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList\Copy;

use Bitrix\Main\Localization\Loc;

class CopyTitleBuilder
{
	/**
	 * @param string[] $takenTitles
	 */
	public function build(?string $sourceTitle, array $takenTitles): string
	{
		$base = $this->stripSuffix(trim((string)$sourceTitle));
		$taken = $this->indexTitles($takenTitles);

		$number = 1;
		while (true)
		{
			$title = $this->compose($base, $number);

			if (!isset($taken[$this->normalize($title)]))
			{
				return $title;
			}

			$number++;
		}
	}

	private function compose(string $base, int $number): string
	{
		$suffix = $this->getSuffix();

		if ($number > 1)
		{
			$suffix .= ' ' . $number;
		}

		return $base === '' ? $suffix : $base . ' ' . $suffix;
	}

	private function stripSuffix(string $title): string
	{
		$pattern = '/(?:^|\s+)' . preg_quote($this->getSuffix(), '/') . '(\s+\d+)?$/iu';

		return trim(preg_replace($pattern, '', $title) ?? $title);
	}

	/**
	 * @param string[] $titles
	 *
	 * @return array<string, true>
	 */
	private function indexTitles(array $titles): array
	{
		$indexed = [];
		foreach ($titles as $title)
		{
			$indexed[$this->normalize((string)$title)] = true;
		}

		return $indexed;
	}

	private function normalize(string $title): string
	{
		return mb_strtolower(trim($title));
	}

	private function getSuffix(): string
	{
		return (string)Loc::getMessage('TASKS_CHECKLIST_COPY_TITLE_SUFFIX');
	}
}
