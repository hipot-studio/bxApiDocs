<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\Folder;

use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Mailbox;
use Bitrix\Mail\Internals\Entity\MailboxDirectory;
use Bitrix\Mail\MailboxDirectory as MailboxDirectoryRepository;

/**
 * Builds the folder tree of a mailbox in the nodes the left menu of the message list is built from on page load,
 * so an answer of a folder action rebuilds the menu with the same keys: the encoded path, the id of the folder,
 * the escaped name and the counter of unread letters.
 *
 * The click handler and the markup of the context menu of the message list are not part of the node:
 * they belong to the component of the list.
 */
final class FolderTreeBuilder
{
	/**
	 * @param int $userId the user whose personal order of folders is applied
	 * @return array[] nodes {id, path, dirId, isSystem, delimiter, name, dataset, count, unseen, items}
	 */
	public function build(int $mailboxId, int $userId): array
	{
		MailboxDirectoryRepository::invalidateCache($mailboxId);

		$engine = Mailbox::createInstance($mailboxId, false);
		if (!$engine instanceof Mailbox)
		{
			return [];
		}

		$sortUserId = Feature::isFolderManualSortingAvailable() ? $userId : null;
		$dirs = $engine->getDirsHelper($sortUserId)->getSyncDirsOrdered();

		return self::assemble(
			$dirs,
			$engine->getDirsMd5WithCounter($mailboxId),
			NamespaceFolderView::forMailbox($mailboxId, array_values($dirs)),
		);
	}

	/**
	 * @param MailboxDirectory[] $dirs the folders in the order of the menu
	 * @param array<string, array{UNSEEN?: int}> $counters dir hash => counters
	 * @param NamespaceFolderView|null $view where the folders are shown, as they are stored when not given
	 * @return array[]
	 */
	public static function assemble(array $dirs, array $counters, ?NamespaceFolderView $view = null): array
	{
		$view ??= NamespaceFolderView::off();
		$dirs = array_filter($dirs, static fn (MailboxDirectory $dir): bool => !$dir->isVirtualFolder());

		$nodes = [];
		foreach ($dirs as $dir)
		{
			$path = $dir->getPath(true);
			$unseen = (int)($counters[$dir->getDirMd5()]['UNSEEN'] ?? 0);

			$nodes[(int)$dir->getId()] = [
				'id' => $path,
				'path' => $path,
				'dirId' => (int)$dir->getId(),
				'isSystem' => $dir->isSystem(),
				'delimiter' => $dir->getDelimiter(),
				'name' => htmlspecialcharsbx($dir->getName()),
				'dataset' => [
					'path' => $path,
					'dirMd5' => $dir->getDirMd5(),
					'isDisabled' => $dir->isDisabled(),
					'hasChild' => !$view->isNamespaceDir($dir)
						&& (bool)preg_match('/(HasChildren)/ix', (string)$dir->getFlags()),
					'isCounted' => !($dir->isTrash() || $dir->isSpam()),
				],
				'count' => $unseen,
				'unseen' => $unseen,
				'items' => [],
			];
		}

		// Nesting is attached in a second pass: a child may be ordered before its parent
		$tree = [];
		foreach ($dirs as $dir)
		{
			$parentId = $view->visibleParentId($dir);
			if (isset($nodes[$parentId]))
			{
				$nodes[$parentId]['items'][] = &$nodes[(int)$dir->getId()];
			}
			else
			{
				$tree[] = &$nodes[(int)$dir->getId()];
			}
		}

		return self::detach($tree);
	}

	/**
	 * Copies the nodes out of the references they were assembled with.
	 */
	private static function detach(array $nodes): array
	{
		$result = [];
		foreach ($nodes as $node)
		{
			$node['items'] = self::detach($node['items']);
			$result[] = $node;
		}

		return $result;
	}
}
