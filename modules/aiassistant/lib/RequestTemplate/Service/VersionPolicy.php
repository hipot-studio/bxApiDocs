<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RequestTemplate\Service;

/**
 * When the version of a record grows.
 *
 * The version is part of the launch triple of the contract, and a deferred message carrying an old
 * one is refused. So it grows on the one change that makes the refusal right - the text of the
 * instruction - and not on a renaming, a re-sorting, a new cluster or a label. What is compared is
 * the hash of the instructions of every language, so a record whose text did not change keeps its
 * version through any number of reloads of the system set.
 *
 * One version for all the languages: an edit of a single language raises it for the rest as well,
 * which is a rare harmless refusal, while a version per language would break the triple "one id -
 * one version" of the contract (ADR 5).
 */
final class VersionPolicy
{
	public const INITIAL_VERSION = 1;

	/**
	 * @param array<string, string> $instructionsByLanguage language -> the text of the instruction
	 */
	public function hash(array $instructionsByLanguage): string
	{
		$instructions = [];
		foreach ($instructionsByLanguage as $language => $instruction)
		{
			$instructions[(string)$language] = (string)$instruction;
		}

		// The order the languages arrive in is not part of the text.
		ksort($instructions);

		$parts = [];
		foreach ($instructions as $language => $instruction)
		{
			$parts[] = $language . "\0" . $instruction;
		}

		return md5(implode("\n", $parts));
	}

	/**
	 * @param string|null $storedHash the hash written beside the current version; null for a record
	 *                                that predates the hash, whose text is therefore unknown
	 */
	public function nextVersion(int $currentVersion, ?string $storedHash, string $newHash): int
	{
		$current = max($currentVersion, self::INITIAL_VERSION);

		return $storedHash === $newHash ? $current : $current + 1;
	}
}
