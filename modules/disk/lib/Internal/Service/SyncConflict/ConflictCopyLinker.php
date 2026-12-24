<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\SyncConflict;

use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Repository\SyncConflictCopyRepository;
use Bitrix\Main\Type\DateTime;

/**
 * Links the copy the desktop uploads after a sync conflict the history could not keep to its original.
 * The old API answers old_version for such a conflict, and the desktop then uploads its change as a new file
 * «Name (Full name).ext» next to the original: the conflict is remembered as an expectation, and the first
 * upload of the user named so in that folder within the window is taken for the copy.
 */
final class ConflictCopyLinker
{
	public const WINDOW_SECONDS = 600;

	private readonly SyncConflictCopyRepository $repository;

	public function __construct(?SyncConflictCopyRepository $repository = null)
	{
		$this->repository = $repository ?? new SyncConflictCopyRepository();
	}

	public function expect(File $original, int $userId): void
	{
		if ($userId <= 0 || (int)$original->getId() <= 0)
		{
			return;
		}

		[$baseName, $extension] = self::splitName((string)$original->getName());
		$this->repository->addExpectation(
			(int)$original->getId(),
			$userId,
			(int)$original->getParentId(),
			$baseName,
			$extension,
		);
	}

	/**
	 * @return File|null the original the new file is the copy of
	 */
	public function linkIfExpected(File $newFile, int $userId): ?File
	{
		if ($userId <= 0 || (int)$newFile->getId() <= 0)
		{
			return null;
		}

		$since = (new DateTime())->add('-' . self::WINDOW_SECONDS . ' seconds');
		$expectations = $this->repository->findOpenExpectations($userId, (int)$newFile->getParentId(), $since);
		$name = (string)$newFile->getName();
		foreach ($expectations as $expectation)
		{
			if (
				$expectation['originalId'] === (int)$newFile->getId()
				|| !self::isCopyName($name, $expectation['baseName'], $expectation['extension'])
			)
			{
				continue;
			}

			$original = File::loadById($expectation['originalId']);
			if (!$original)
			{
				continue;
			}

			if ($this->repository->claim($expectation['id'], (int)$newFile->getId()))
			{
				return $original;
			}
		}

		return null;
	}

	/**
	 * The caller checks that the user may read the original.
	 */
	public function findOriginalOf(File $copy): ?File
	{
		$originalId = $this->repository->findOriginalIdByCopyId((int)$copy->getId());

		return $originalId === null ? null : File::loadById($originalId);
	}

	/**
	 * @return array{0: string, 1: string} the name without the extension and the extension, '' if there is none
	 */
	private static function splitName(string $name): array
	{
		$extension = (string)getFileExtension($name);
		if ($extension === '')
		{
			return [$name, ''];
		}

		return [mb_substr($name, 0, mb_strlen($name) - mb_strlen($extension) - 1), $extension];
	}

	/**
	 * The copy is named «<name> (<anything>)» with the extension of the original, case aside; the desktop adds
	 * « (1)» and so on to a name already taken, so «Name (Full name) (1).ext» is a copy too.
	 */
	private static function isCopyName(string $name, string $baseName, string $extension): bool
	{
		$name = self::fold($name);
		if ($extension !== '')
		{
			$suffix = '.' . self::fold($extension);
			if (!str_ends_with($name, $suffix))
			{
				return false;
			}
			$name = substr($name, 0, -strlen($suffix));
		}

		$prefix = self::fold($baseName) . ' (';

		return strlen($name) > strlen($prefix) + 1
			&& str_starts_with($name, $prefix)
			&& str_ends_with($name, ')')
		;
	}

	private static function fold(string $value): string
	{
		return mb_convert_case($value, MB_CASE_FOLD_SIMPLE, 'UTF-8');
	}
}
