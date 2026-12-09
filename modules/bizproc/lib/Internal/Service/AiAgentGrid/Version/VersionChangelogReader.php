<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\AiAgentGrid\Version;

use Bitrix\Bizproc\Public\Service\Template\NodesInstallerService;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\IO;
use Bitrix\Main\Localization\LanguageTable;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Localization\Translation;
use Bitrix\Main\Web\Json;

/**
 * ALG-11: reads the changelog file (DTO-12) shipped inside a node package and returns its items
 * localized for the requested language.
 *
 * Everything that can go wrong is an empty list and never an error: the file is optional, a dialog
 * without a changelog block is a legal outcome, and the author of the file is not always bizproc -
 * packages also arrive from other modules through bizproc::onGetExternalNodesDirs. For the same
 * reason the reader caps what it is willing to read.
 *
 * The lines are returned as data: escaping belongs to whoever renders them.
 */
final class VersionChangelogReader
{
	private const FILE_NAME = 'changelog.json';
	private const LOC_FILE_NAME = 'changelog.json.php';
	private const CURRENT_SECTION = 'CURRENT';
	private const ITEMS_KEY = 'ITEMS';
	/**
	 * Same character class {@see NodesInstallerService::syncSection()} allows, and never empty.
	 * Anchored with \z and not with $: the latter also matches before a trailing newline, and a code
	 * ending with one would pass here to be rejected a layer below.
	 */
	private const CODE_PATTERN = '/^[a-z0-9_-]+\z/i';
	private const PLACEHOLDER_WRAPPER = '###';
	private const MAX_FILE_BYTES = 65536;
	private const MAX_ITEMS = 50;
	private const MAX_ITEM_LENGTH = 500;

	public function __construct(
		private readonly NodesInstallerService $nodesInstallerService = new NodesInstallerService(),
	) {}

	/**
	 * @return list<string> Lines in the order of the package; empty when there is nothing to show.
	 */
	public function read(string $sectionId, string $systemCode, string $langId): array
	{
		if (!preg_match(self::CODE_PATTERN, $sectionId) || !preg_match(self::CODE_PATTERN, $systemCode))
		{
			return [];
		}

		// The language is a directory key, not a string: the kernel puts it into the path of an
		// included PHP file (Loc::includeLangFiles()) without sanitizing it. Hence an allowlist of the
		// languages installed on the portal, checked before anything touches the file system.
		if (!$this->isLanguageInstalled($langId))
		{
			return [];
		}

		// The search validates the codes once more and throws on its own character class: an input
		// the two classes judge differently must still be an empty list here, never an error.
		try
		{
			$packageDir = $this->nodesInstallerService->findPackageDir($sectionId, $systemCode);
		}
		catch (ArgumentException)
		{
			return [];
		}

		if ($packageDir === null)
		{
			return [];
		}

		$placeholders = $this->readPlaceholders($packageDir);
		if (!$placeholders)
		{
			return [];
		}

		$messages = $this->loadMessages($packageDir, $langId);
		if (!$messages)
		{
			return [];
		}

		return $this->resolveItems($placeholders, $messages);
	}

	/**
	 * @return list<mixed> Raw items of the CURRENT section, capped at MAX_ITEMS.
	 */
	private function readPlaceholders(IO\Directory $packageDir): array
	{
		$file = new IO\File($packageDir->getPhysicalPath() . '/' . self::FILE_NAME);
		if (!$file->isExists() || $file->getSize() > self::MAX_FILE_BYTES)
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($file->getContents());
		}
		catch (ArgumentException)
		{
			return [];
		}

		$items = is_array($decoded) ? ($decoded[self::CURRENT_SECTION][self::ITEMS_KEY] ?? null) : null;
		if (!is_array($items))
		{
			return [];
		}

		return array_slice(array_values($items), 0, self::MAX_ITEMS);
	}

	/**
	 * @return array<string, string>
	 */
	private function loadMessages(IO\Directory $packageDir, string $langId): array
	{
		// No language substitution, and the file of the language being there does not prevent it: Loc
		// loads the default language of the requested one first (kz -> ru, de -> en) and merges the
		// requested one over it, so a partially translated package would show its untranslated lines
		// in a foreign language. Only the codes the requested language declares itself are kept.
		$declaredCodes = $this->readDeclaredCodes($packageDir, $langId);
		if (!$declaredCodes)
		{
			return [];
		}

		// The lang directory is found by the kernel; we only hand it the file of the package. The
		// values are taken from there and not from the include above, so that the phrases a portal
		// redefines for itself are respected.
		$messages = Loc::loadLanguageFile($packageDir->getPath() . '/' . self::LOC_FILE_NAME, $langId);

		return array_intersect_key($messages, $declaredCodes);
	}

	/**
	 * @return array<string, true> Codes the language file of the package declares, as a lookup.
	 */
	private function readDeclaredCodes(IO\Directory $packageDir, string $langId): array
	{
		// convertLangPath, the way the kernel does it before including a lang file: on a portal with a
		// developer or translation repository the file that is really read lies outside the package.
		$langFile = new IO\File(Translation::convertLangPath(
			$packageDir->getPath() . '/lang/' . $langId . '/' . self::LOC_FILE_NAME,
			$langId,
		));

		if (!$langFile->isExists())
		{
			return [];
		}

		$MESS = [];

		include $langFile->getPhysicalPath();

		return is_array($MESS) ? array_fill_keys(array_keys($MESS), true) : [];
	}

	/**
	 * @param list<mixed> $placeholders
	 * @param array<string, string> $messages
	 * @return list<string>
	 */
	private function resolveItems(array $placeholders, array $messages): array
	{
		$items = [];

		foreach ($placeholders as $placeholder)
		{
			if (!is_string($placeholder))
			{
				continue;
			}

			$text = trim($this->resolveMessage($placeholder, $messages));
			if ($text === '')
			{
				continue;
			}

			$items[] = mb_substr($text, 0, self::MAX_ITEM_LENGTH);
		}

		return $items;
	}

	/**
	 * A ###CODE### placeholder becomes its message, anything else is taken as it is. An unknown code
	 * resolves to nothing: the code of a phrase is not a text to show to a user.
	 *
	 * @param array<string, string> $messages
	 */
	private function resolveMessage(string $placeholder, array $messages): string
	{
		if (
			!str_starts_with($placeholder, self::PLACEHOLDER_WRAPPER)
			|| !str_ends_with($placeholder, self::PLACEHOLDER_WRAPPER)
		)
		{
			return $placeholder;
		}

		$wrapperLength = strlen(self::PLACEHOLDER_WRAPPER);
		$code = substr($placeholder, $wrapperLength, -$wrapperLength);

		return (string)($messages[$code] ?? '');
	}

	private function isLanguageInstalled(string $langId): bool
	{
		if ($langId === '')
		{
			return false;
		}

		$language = LanguageTable::getList([
			'select' => ['LID'],
			'filter' => ['=LID' => $langId],
			'limit' => 1,
		])->fetch();

		// The match is confirmed in PHP, not left to the query: the collation compares padded values,
		// so "ru\0" comes back as the row of ru - and a null byte in a path truncates it.
		return is_array($language) && $language['LID'] === $langId;
	}
}
