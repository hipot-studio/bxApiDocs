<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Disk\Document\Contract\CloudImportFolderPageInterface;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\FilePicker\FileTypeClassifier;
use Bitrix\Disk\FilePicker\Filter;
use Bitrix\Main\Result;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;

final class ExternalBrowser
{
	private const MAX_ID_LENGTH = 2048;
	private const MAX_PATH_LENGTH = 1024;
	private const MAX_CURSOR_LENGTH = 16384;

	public function __construct(private readonly ExternalSourceProvider $sources)
	{
	}

	public function listChildren(
		string $provider,
		string $connectionId,
		?string $folderId,
		?string $path,
		Filter $filter,
		?string $cursor = null,
	): Result
	{
		$isRoot = $folderId === null && $path === null;
		if (!$isRoot
			&& ($folderId === null || !self::isValidId($provider, $folderId)
				|| ($provider === 'dropbox' ? !self::isValidPath($path) : $path !== null))
		)
		{
			return ExternalSourceProvider::error('invalid_external_id');
		}

		try
		{
			$signer = new Signer();
			$contextHash = hash('sha256', serialize([$provider, $connectionId, $folderId, $path]));
			$salt = 'disk.picker.page.' . substr($contextHash, 0, 32);
			$providerCursor = null;
			if ($cursor !== null)
			{
				if ($cursor === '' || strlen($cursor) > self::MAX_CURSOR_LENGTH)
				{
					return ExternalSourceProvider::error('invalid_external_cursor');
				}

				$providerCursor = base64_decode($signer->unsign($cursor, $salt), true);
				if ($providerCursor === false || $providerCursor === '')
				{
					return ExternalSourceProvider::error('invalid_external_cursor');
				}
			}

			$result = $this->sources->runForConnectedHandler(
				$provider,
				$connectionId,
				function (DocumentHandler $handler, callable $authorize) use (
					$provider, $folderId, $path, $filter, $isRoot, $providerCursor, $signer, $salt,
				) {
					$supportsPaging = $handler instanceof CloudImportFolderPageInterface;
					if (!$supportsPaging && $providerCursor !== null)
					{
						return ExternalSourceProvider::error('invalid_external_cursor');
					}

					if (!$authorize())
					{
						return ExternalSourceProvider::error('authorization_required');
					}

					$folderPath = $isRoot ? '/' : ($path ?? '');
					$handlerFolderId = $provider === 'dropbox' ? '' : ($folderId ?? '');
					$page = $supportsPaging
						? $handler->listPickerFolderPage($folderPath, $handlerFolderId, $providerCursor)
						: ['items' => $handler->listFolder($folderPath, $handlerFolderId), 'nextCursor' => null]
					;
					$items = $page['items'] ?? null;
					if (!is_array($items))
					{
						return ExternalSourceProvider::error(
							$handler->isRequiredAuthorization() ? 'authorization_required' : 'external_request_failed',
						);
					}

					$nextCursor = $page['nextCursor'] ?? null;
					if ($nextCursor !== null)
					{
						if (!is_string($nextCursor) || $nextCursor === '' || $nextCursor === $providerCursor)
						{
							return ExternalSourceProvider::error('external_request_failed');
						}

						$nextCursor = $signer->sign(base64_encode($nextCursor), $salt);
						if (strlen($nextCursor) > self::MAX_CURSOR_LENGTH)
						{
							return ExternalSourceProvider::error('external_request_failed');
						}
					}

					return (new Result())->setData([
						'provider' => $provider,
						'folderId' => $folderId,
						'path' => $path,
						'items' => $this->normalizeItems($items, $provider, $path, $filter),
						'capabilities' => ['search' => false, 'pagination' => $supportsPaging],
						'nextCursor' => $nextCursor,
					]);
				},
			);

			return ($result->getErrors()[0] ?? null)?->getCode() === 'operation_in_progress'
				? ExternalSourceProvider::error('external_request_failed')
				: $result
			;
		}
		catch (BadSignatureException)
		{
			return ExternalSourceProvider::error('invalid_external_cursor');
		}
		catch (\Throwable)
		{
			return ExternalSourceProvider::error('external_request_failed');
		}
	}

	public static function isValidId(string $provider, string $id): bool
	{
		if ($id === '' || $id === '.' || $id === '..' || strlen($id) > self::MAX_ID_LENGTH)
		{
			return false;
		}

		return match ($provider)
		{
			'box' => preg_match('/\A[0-9]+\z/', $id) === 1,
			'gdrive' => preg_match('/\A[A-Za-z0-9_-]+\z/', $id) === 1,
			'onedrive', 'office365' => preg_match('/\A[A-Za-z0-9_.!-]+\z/', $id) === 1,
			'dropbox' => preg_match('/\A[A-Za-z0-9_:-]+\z/', $id) === 1,
			'yandexdisk' => ($path = base64_decode($id, true)) !== false
				&& base64_encode($path) === $id
				&& self::isValidPath($path),
			default => false,
		};
	}

	private static function isValidPath(?string $path): bool
	{
		return $path !== null
			&& strlen($path) <= self::MAX_PATH_LENGTH
			&& str_starts_with($path, '/')
			&& preg_match('~[[:cntrl:]]|/(?:\\.{1,2})(?:/|$)~u', $path) === 0
		;
	}

	private function normalizeItems(array $items, string $provider, ?string $path, Filter $filter): array
	{
		$classifier = new FileTypeClassifier();
		$allowedTypes = $filter->getEffectiveFileTypes();
		$normalized = [];
		foreach ($items as $item)
		{
			$id = $item['id'] ?? null;
			$name = $item['name'] ?? null;
			$type = $item['type'] ?? null;
			if (!is_string($id) || !self::isValidId($provider, $id)
				|| !is_string($name) || $name === '' || !mb_check_encoding($name, 'UTF-8')
				|| !in_array($type, ['folder', 'file'], true)
			)
			{
				continue;
			}

			$isFile = $type === 'file';
			$extension = $isFile ? mb_strtolower(getFileExtension($name)) : '';
			$fileType = $isFile ? $classifier->classifyByName($name) : null;
			$childPath = !$isFile && $provider === 'dropbox' ? rtrim($path ?? '/', '/') . '/' . $name : null;
			if ($childPath !== null && (str_contains($name, '/') || !self::isValidPath($childPath)))
			{
				continue;
			}
			$size = filter_var($item['sizeInt'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
			$updatedAt = filter_var($item['modifyDateInt'] ?? null, FILTER_VALIDATE_INT);
			$normalized[$id] = [
				'externalId' => $id,
				'path' => $childPath,
				'type' => $type,
				'name' => $name,
				'extension' => $extension !== '' ? $extension : null,
				'size' => $isFile && $size !== false ? $size : null,
				'updateTime' => $updatedAt !== false && $updatedAt > 0 ? gmdate(DATE_ATOM, $updatedAt) : null,
				'selectable' => $isFile && in_array($fileType, $allowedTypes, true),
				'fileType' => $fileType,
			];
		}

		$normalized = array_values($normalized);
		usort($normalized, static fn (array $a, array $b): int =>
			($b['type'] <=> $a['type']) ?: strnatcasecmp($a['name'], $b['name'])
		);

		return $normalized;
	}
}
