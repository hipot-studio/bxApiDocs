<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Internal\Service\Directory\Settings\MailboxDirectorySettingsService;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;

/**
 * Checks a folder name and its place against the tree of the portal before the mail server is asked.
 *
 * The server compares names case-sensitively, so two folders that differ only by case may come from another
 * client; the portal keeps both and lets neither name be taken once more in any case.
 */
final class FolderTreeValidator
{
	/**
	 * Control characters and the marks that change the direction of the text: such a name would look different
	 * from what it is to the other users of the mailbox. Other format characters (the joiner of an emoji, the soft
	 * hyphen) are allowed.
	 */
	private const FORBIDDEN_CHARACTERS = '/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

	private readonly FolderManagementPolicy $policy;

	public function __construct(?FolderManagementPolicy $policy = null)
	{
		$this->policy = $policy ?? new FolderManagementPolicy();
	}

	public function validateName(string $name, string $delimiter): ?FolderErrorCode
	{
		$name = trim($name);
		if ($name === '')
		{
			return FolderErrorCode::NameEmpty;
		}

		if (mb_strlen($name) > MailboxDirectorySettingsService::FOLDER_MAX_NAME_LENGTH)
		{
			return FolderErrorCode::NameTooLong;
		}

		if ($delimiter !== '' && str_contains($name, $delimiter))
		{
			return FolderErrorCode::NameDelimiter;
		}

		// false for a name that is no valid UTF-8
		if (preg_match(self::FORBIDDEN_CHARACTERS, $name) !== 0)
		{
			return FolderErrorCode::NameDelimiter;
		}

		return null;
	}

	/**
	 * @param MailboxDirectory[] $tree the folders of the mailbox
	 * @param int|null $parentId the parent of the new folder, null or 0 for the root
	 * @param int|null $namespaceDirId the folder whose path is the namespace of the personal folders of the
	 *     server: it takes children although it is a system one
	 * @param NamespaceFolderView|null $view the limit of nesting counts the levels the tree shows
	 */
	public function validatePlacement(
		array $tree,
		?int $parentId,
		string $name,
		?int $namespaceDirId = null,
		?NamespaceFolderView $view = null,
	): ?FolderErrorCode
	{
		$view ??= NamespaceFolderView::off();
		$byId = [];
		foreach ($tree as $dir)
		{
			$byId[(int)$dir->getId()] = $dir;
		}

		$parent = null;
		if ($parentId !== null && $parentId > 0)
		{
			$parent = $byId[$parentId] ?? null;
			if ($parent === null)
			{
				return FolderErrorCode::ParentInvalid;
			}

			if ($parentId !== $namespaceDirId && !$this->policy->checkDir($parent)->isSuccess())
			{
				return FolderErrorCode::ParentInvalid;
			}
		}

		$candidate = mb_strtolower(trim($name));
		foreach ($tree as $dir)
		{
			if (!self::isChildOf($dir, $parent))
			{
				continue;
			}

			$names = [mb_strtolower((string)$dir->getName()), mb_strtolower(self::lastSegment($dir))];
			if (in_array($candidate, $names, true))
			{
				return FolderErrorCode::Duplicate;
			}
		}

		$level = $parent === null || $view->isNamespaceDir($parent) ? 1 : $view->visibleLevel($parent) + 1;
		if ($level > MailboxDirectorySettingsService::FOLDER_MAX_LEVEL)
		{
			return FolderErrorCode::DepthLimit;
		}

		return null;
	}

	private static function isChildOf(MailboxDirectory $dir, ?MailboxDirectory $parent): bool
	{
		$delimiter = (string)$dir->getDelimiter();
		$path = (string)$dir->getPath();

		if ($parent === null)
		{
			return $delimiter === '' || !str_contains($path, $delimiter);
		}

		$prefix = $parent->getPath() . ($delimiter !== '' ? $delimiter : (string)$parent->getDelimiter());
		if ($prefix === (string)$parent->getPath() || !str_starts_with($path, $prefix))
		{
			return false;
		}

		return !str_contains(substr($path, strlen($prefix)), $delimiter);
	}

	private static function lastSegment(MailboxDirectory $dir): string
	{
		$delimiter = (string)$dir->getDelimiter();
		$path = (string)$dir->getPath();
		if ($delimiter === '')
		{
			return $path;
		}

		$position = strrpos($path, $delimiter);

		return $position === false ? $path : substr($path, $position + strlen($delimiter));
	}
}
