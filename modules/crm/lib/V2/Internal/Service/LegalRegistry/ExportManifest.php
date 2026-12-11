<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\LegalRegistry;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Result;
use Bitrix\Main\Security\Random;

require_once __DIR__ . '/ExportWindowsPrivateStorage.php';

/** Finite ID membership; only an opaque locator is retained in the server session. */
final class ExportManifest
{
	private const TTL = 86400;
	private const SESSION = 'crmLegalRegistryExport';
	private const MEMBERSHIP = 'membership';
	private const METADATA = 'metadata.json';
	private const DATA = 'data';
	private const FORMAT = 2;
	private const RECORD_BYTES = 22;
	private const CLEANUP_ENTRIES = 64;
	private const CLEANUP_JOBS = 16;

	private static bool $cleanupRegistered = false;

	private ?string $directory = null;
	private ?string $id = null;
	private array $metadata = [];
	private mixed $stream = null;
	private bool $retained = false;
	private int $count = 0;

	private function __construct()
	{
	}

	/** Fully consumes exactly one native result, even when private storage is unavailable. */
	public static function materialize(Result $rows): self
	{
		$manifest = new self();
		try
		{
			if (($root = self::privateRoot()) !== null)
			{
				$manifest->directory = self::createDirectory($root);
				$manifest->stream = $manifest->openFile(self::MEMBERSHIP, 'x+b');
				if ($manifest->stream === false || !flock($manifest->stream, LOCK_EX))
				{
					throw new \RuntimeException('STORAGE_ERROR');
				}
			}
			while ($row = $rows->fetch())
			{
				$id = (int)$row['ID'];
				if ($id <= 0 || $id > 2147483647
					|| $manifest->count >= min(2147483647, intdiv(PHP_INT_MAX, self::RECORD_BYTES)))
				{
					throw new \RuntimeException('STORAGE_ERROR');
				}
				$manifest->count++;
				if (is_resource($manifest->stream))
				{
					$record = sprintf("%010d\t%010d\n", $manifest->count, $id);
					if (fwrite($manifest->stream, $record) !== strlen($record))
					{
						throw new \RuntimeException('STORAGE_ERROR');
					}
				}
			}
			if (is_resource($manifest->stream) && !fflush($manifest->stream))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}

			return $manifest;
		}
		catch (\Throwable $exception)
		{
			$manifest->delete();
			throw $exception;
		}
	}

	/** Owner and token are authenticated before expiry, authorization or destructive operations. */
	public static function open(int $userId, array $job): self
	{
		if ($userId <= 0 || count($job) !== 2 || !isset($job['id'], $job['token'])
			|| !is_string($job['id']) || !is_string($job['token'])
			|| preg_match('/^[a-zA-Z0-9]{48}$/D', $job['id']) !== 1
			|| preg_match('/^[a-zA-Z0-9]{64}$/D', $job['token']) !== 1)
		{
			throw new \RuntimeException('NOT_FOUND_OR_DENIED');
		}
		$session = Application::getInstance()->getLocalSession(self::SESSION);
		$directory = $session[$job['id']] ?? null;
		$root = self::privateRoot();
		if ($root === null && DIRECTORY_SEPARATOR === '\\')
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		if ($root !== null && is_string($directory) && defined('BX_TEMPORARY_FILES_DIRECTORY'))
		{
			$configured = rtrim(\CTempFile::GetAbsoluteRoot(), '/');
			if (str_starts_with($directory, $configured . '/'))
			{
				$directory = $root . substr($directory, strlen($configured));
			}
		}
		if ($root === null || !is_string($directory) || !self::isPrivateDirectory($directory, $root))
		{
			throw new \RuntimeException('NOT_FOUND_OR_DENIED');
		}
		$manifest = new self();
		try
		{
			$manifest->directory = $directory;
			$manifest->retained = true;
			$manifest->stream = $manifest->openFile(self::MEMBERSHIP, 'rb');
			if ($manifest->stream === false || !flock($manifest->stream, LOCK_EX))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			$file = $manifest->openFile(self::METADATA, 'rb');
			try
			{
				$json = stream_get_contents($file, 65537);
			}
			finally
			{
				fclose($file);
			}
			if ($json === false || strlen($json) > 65536)
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			$metadata = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
			if (!is_array($metadata) || ($metadata['id'] ?? null) !== $job['id']
				|| ($metadata['ownerId'] ?? null) !== $userId || !is_string($metadata['token'] ?? null)
				|| !hash_equals($metadata['token'], $job['token']))
			{
				throw new \RuntimeException('NOT_FOUND_OR_DENIED');
			}
			$manifest->directory = $directory;
			$manifest->id = $job['id'];
			$manifest->metadata = $metadata;
			$manifest->retained = false;
			if (!is_int($metadata['count'] ?? null) || $metadata['count'] <= 0
				|| $metadata['count'] > min(2147483647, intdiv(PHP_INT_MAX, self::RECORD_BYTES))
				|| ($metadata['format'] ?? null) !== self::FORMAT || ($metadata['status'] ?? null) !== 'ready')
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			$manifest->count = $metadata['count'];
			$manifest->checkMembershipSize();
			$manifest->retained = true;

			return $manifest;
		}
		catch (\Throwable $exception)
		{
			$manifest->close();
			throw $exception;
		}
	}

	public function getCount(): int
	{
		return $this->count;
	}

	public function getSettings(): array
	{
		return $this->metadata['settings'];
	}

	public function isExpired(): bool
	{
		return !is_int($this->metadata['expiresAt'] ?? null) || $this->metadata['expiresAt'] <= time();
	}

	public function getDescription(): array
	{
		$settings = $this->getSettings();

		return ['count' => $this->count, 'list' => $settings['list'], 'fields' => $settings['fields'],
			'format' => $settings['format'], 'order' => $settings['order'], 'status' => 'ready',
			'expiresAt' => $this->metadata['expiresAt']];
	}

	/** The original selected array is replaced by finite disk records, never copied into session metadata. */
	public function accept(int $userId, array $settings): array
	{
		if ($this->directory === null || !is_resource($this->stream))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$this->id = Random::getString(48);
		$token = Random::getString(64);
		$scope = ['scope' => $settings['scope'], 'filters' => $settings['filters'],
			'selectedCount' => count($settings['selectedIds'])];
		$settings['selectedIds'] = [];
		$settings['scope'] = 'all';
		$settings['filters'] = [];
		$this->metadata = ['id' => $this->id, 'ownerId' => $userId, 'token' => $token, 'format' => self::FORMAT,
			'expiresAt' => time() + self::TTL, 'status' => 'ready', 'count' => $this->count,
			'settings' => $settings, 'normalizedScope' => $scope];
		$this->saveMetadata();
		Application::getInstance()->getLocalSession(self::SESSION)->set($this->id, $this->directory);
		$this->retained = true;

		return ['id' => $this->id, 'token' => $token];
	}

	/** Every record is checked in order; the callback receives at most 300 IDs. */
	public function validate(callable $allows): bool
	{
		$this->checkMembershipSize();
		if (!is_resource($this->stream) || !rewind($this->stream))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$ordinal = 0;
		$ids = [];
		while (($record = $this->record()) !== null)
		{
			if ($record['ordinal'] !== ++$ordinal)
			{
				return false;
			}
			$ids[] = $record['id'];
			if (count($ids) === 300)
			{
				if (!$allows($ids))
				{
					return false;
				}
				$ids = [];
			}
		}

		return $ordinal === $this->count && ($ids === [] || $allows($ids));
	}

	public function readBatch(int $cursor, int $limit): array
	{
		$this->checkMembershipSize();
		if ($cursor < 0 || $cursor > $this->count || $limit < 1 || $limit > 300
			|| fseek($this->stream, $cursor * self::RECORD_BYTES, SEEK_SET) !== 0)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$records = [];
		$length = min($limit, $this->count - $cursor);
		for ($index = 0; $index < $length; $index++)
		{
			$record = $this->record();
			if ($record === null || $record['ordinal'] !== $cursor + $index + 1)
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			$records[] = $record;
		}
		$last = $records === [] ? $this->count : $records[array_key_last($records)]['ordinal'];

		return ['records' => $records, 'count' => $this->count,
			'nextCursor' => $last < $this->count ? $last : null];
	}

	/** The data locator never comes from component or request parameters. */
	public function getAdapterState(bool $initialize = false): array
	{
		$path = $this->directory . '/' . self::DATA;
		if ($initialize && !isset($this->metadata['adapterCursor']))
		{
			$file = $this->openFile(self::DATA, 'x+b');
			if ($file === false)
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			fclose($file);
			$this->metadata['adapterCursor'] = 0;
			$this->metadata['adapterCompleted'] = false;
			$this->saveMetadata();
		}
		$cursor = $this->metadata['adapterCursor'] ?? null;
		$completed = $this->metadata['adapterCompleted'] ?? null;
		if (!is_int($cursor) || $cursor < 0 || $cursor > $this->count || !is_bool($completed)
			|| $completed !== ($cursor === $this->count) || is_link($path) || !is_file($path))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}

		$file = $this->openFile(self::DATA, 'rb');
		fclose($file);

		return $this->getDescription() + ['filePath' => $path, 'cursor' => $cursor, 'completed' => $completed];
	}

	/** Appends one authorized, fully serialized batch while holding the manifest lock. */
	public function appendData(string $bytes, int $cursor): void
	{
		$state = $this->getAdapterState();
		if ($cursor <= $state['cursor'] || $cursor > $this->count || $bytes === '')
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$file = $this->openFile(self::DATA, 'ab');
		if ($file === false)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		try
		{
			if ($state['cursor'] === 0)
			{
				$bytes = "\xEF\xBB\xBF" . $bytes;
			}
			if (fwrite($file, $bytes) !== strlen($bytes) || !fflush($file))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
		}
		finally
		{
			fclose($file);
		}
		$this->metadata['adapterCursor'] = $cursor;
		$this->metadata['adapterCompleted'] = $cursor === $this->count;
		$this->saveMetadata();
	}

	private function saveMetadata(): void
	{
		$json = json_encode($this->metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$path = $this->directory . '/' . self::METADATA;
		$file = $this->openFile(self::METADATA, file_exists($path) ? 'r+b' : 'x+b');
		try
		{
			if (!flock($file, LOCK_EX) || !ftruncate($file, 0)
				|| fwrite($file, $json) !== strlen($json) || !fflush($file))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
		}
		finally
		{
			fclose($file);
		}
	}

	public function delete(): bool
	{
		$this->retained = false;
		if ($this->id !== null)
		{
			unset(Application::getInstance()->getLocalSession(self::SESSION)[$this->id]);
		}
		$removed = true;
		if ($this->directory !== null)
		{
			$root = self::privateRoot();
			if ($root === null || !self::isPrivateDirectory($this->directory, $root))
			{
				return false;
			}
			foreach ([self::MEMBERSHIP, self::METADATA, self::DATA] as $file)
			{
				$path = $this->directory . '/' . $file;
				if (is_link($path) || (file_exists($path)
					&& (!is_file($path) || (DIRECTORY_SEPARATOR === '\\'
						&& !ExportWindowsPrivateStorage::isFile($path, $root)) || !@unlink($path))))
				{
					$removed = false;
				}
			}
			if (is_dir($this->directory) && !@rmdir($this->directory))
			{
				$removed = false;
			}
			if ($removed)
			{
				$this->directory = null;
			}
		}

		return $removed;
	}

	public function close(): void
	{
		if (is_resource($this->stream))
		{
			flock($this->stream, LOCK_UN);
			fclose($this->stream);
		}
		$this->stream = null;
		if (!$this->retained)
		{
			$this->delete();
		}
	}

	private function checkMembershipSize(): void
	{
		$stat = is_resource($this->stream) ? fstat($this->stream) : false;
		if ($stat === false || $stat['size'] !== $this->count * self::RECORD_BYTES)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
	}

	private function record(): ?array
	{
		$line = fgets($this->stream, self::RECORD_BYTES + 1);
		if ($line === false)
		{
			if (!feof($this->stream))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}

			return null;
		}
		if (preg_match('/^([0-9]{10})\t([0-9]{10})\n$/D', $line, $matches) !== 1
			|| (int)$matches[1] <= 0 || (int)$matches[1] > 2147483647
			|| (int)$matches[2] <= 0 || (int)$matches[2] > 2147483647)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}

		return ['ordinal' => (int)$matches[1], 'id' => (int)$matches[2]];
	}

	/** Runtime storage is scoped to the installation and the actual writer. */
	private static function runtimeStorage(): ?array
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			$root = ExportWindowsPrivateStorage::runtimeRoot();

			return $root === null ? null : ['root' => $root, 'uid' => 0];
		}
		if (DIRECTORY_SEPARATOR !== '/')
		{
			return null;
		}
		$temp = realpath(sys_get_temp_dir());
		$documentRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
		$docroot = $documentRoot === '' ? false : realpath($documentRoot);
		if ($temp === false || $docroot === false || $temp === '/' || $docroot === '/'
			|| !is_dir($temp) || !is_dir($docroot) || !is_writable($temp)
			|| $temp === $docroot || str_starts_with($temp, $docroot . '/')
			|| str_starts_with($docroot, $temp . '/'))
		{
			return null;
		}
		$probe = @tmpfile();
		if ($probe === false)
		{
			return null;
		}
		try
		{
			$stat = fstat($probe);
			$uid = $stat['uid'] ?? null;
		}
		finally
		{
			fclose($probe);
		}
		if (!is_int($uid) || $uid < 0)
		{
			return null;
		}

		return ['root' => $temp . '/bitrix-crm-legal-registry-export-' . hash('sha256', $docroot) . '-' . $uid,
			'uid' => $uid];
	}

	private static function ensurePrivateDirectory(string $path, int $uid, ?string $root = null): bool
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			return $root !== null && ExportWindowsPrivateStorage::createDirectory($path, $root);
		}
		clearstatcache(true, $path);
		if (@lstat($path) === false)
		{
			@mkdir($path, 0700);
		}

		return self::isOwnedDirectory($path, $uid);
	}

	private static function isOwnedDirectory(string $path, int $uid, ?string $root = null): bool
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			return $root !== null && ExportWindowsPrivateStorage::isDirectory($path, $root);
		}
		clearstatcache(true, $path);
		$stat = @lstat($path);

		return $stat !== false && ($stat['mode'] & 0170000) === 0040000
			&& ($stat['mode'] & 0777) === 0700 && $stat['uid'] === $uid && realpath($path) === $path;
	}

	private static function createDirectory(string $root): string
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			$storage = defined('BX_TEMPORARY_FILES_DIRECTORY') ? null : self::runtimeStorage();
			if (!defined('BX_TEMPORARY_FILES_DIRECTORY')
				&& ($storage === null || $storage['root'] !== $root))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			if ($storage !== null)
			{
				self::cleanupRuntimeStorage($storage);
				if (!self::$cleanupRegistered)
				{
					register_shutdown_function(static function () use ($storage): void {
						self::cleanupRuntimeStorage($storage);
					});
					self::$cleanupRegistered = true;
				}
			}
			$path = $root;
			if (defined('BX_TEMPORARY_FILES_DIRECTORY'))
			{
				$configured = rtrim(str_replace('\\', '/', \CTempFile::GetAbsoluteRoot()), '/');
				$generated = rtrim(str_replace('\\', '/', \CTempFile::GetDirectoryName(24)), '/');
				if (strncasecmp($generated, $configured . '/', strlen($configured) + 1) !== 0)
				{
					throw new \RuntimeException('STORAGE_ERROR');
				}
				$parts = explode('/', substr($generated, strlen($configured) + 1));
			}
			else
			{
				$expiresAt = time() + self::TTL;
				$parts = ['BXTEMP-' . date('Y-m-d', $expiresAt), date('H', $expiresAt), Random::getString(32)];
			}
			if (count($parts) !== 3 || preg_match('/^BXTEMP-[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $parts[0]) !== 1
				|| preg_match('/^(?:[01][0-9]|2[0-3])$/D', $parts[1]) !== 1
				|| preg_match('/^[a-zA-Z0-9]{32}$/D', $parts[2]) !== 1)
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
			foreach ($parts as $part)
			{
				$path .= '/' . $part;
				if (!ExportWindowsPrivateStorage::createDirectory($path, $root))
				{
					throw new \RuntimeException('STORAGE_ERROR');
				}
			}

			return $path;
		}
		if (defined('BX_TEMPORARY_FILES_DIRECTORY'))
		{
			$configured = rtrim(\CTempFile::GetAbsoluteRoot(), '/');
			$directory = $root . substr(rtrim(\CTempFile::GetDirectoryName(24), '/'), strlen($configured));
			if (!@mkdir($directory, 0700, true) || !self::isPrivateDirectory($directory, $root))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}

			return $directory;
		}
		$storage = self::runtimeStorage();
		if ($storage === null || $storage['root'] !== $root)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		self::cleanupRuntimeStorage($storage);
		if (!self::$cleanupRegistered)
		{
			register_shutdown_function(static function () use ($storage): void {
				self::cleanupRuntimeStorage($storage);
			});
			self::$cleanupRegistered = true;
		}
		$path = $root;
		$expiresAt = time() + self::TTL;
		foreach (['BXTEMP-' . date('Y-m-d', $expiresAt), date('H', $expiresAt)] as $part)
		{
			$path .= '/' . $part;
			if (!self::ensurePrivateDirectory($path, $storage['uid'], $root))
			{
				throw new \RuntimeException('STORAGE_ERROR');
			}
		}
		$path .= '/' . Random::getString(32);
		if (!@mkdir($path, 0700) || !self::isPrivateDirectory($path, $root))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}

		return $path;
	}

	private static function isPrivateDirectory(string $directory, string $root): bool
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			$canonical = ExportWindowsPrivateStorage::canonicalAlias($directory, $root);
			return $canonical !== null && strncasecmp($canonical, $root . '/', strlen($root) + 1) === 0
				&& preg_match('~^BXTEMP-[0-9]{4}-[0-9]{2}-[0-9]{2}/(?:[01][0-9]|2[0-3])/[a-zA-Z0-9]{32}$~D',
					substr($canonical, strlen($root) + 1)) === 1
				&& ExportWindowsPrivateStorage::isDirectory($canonical, $root);
		}
		if (!str_starts_with($directory, $root . '/')
			|| preg_match('~^BXTEMP-[0-9]{4}-[0-9]{2}-[0-9]{2}/(?:[01][0-9]|2[0-3])/[a-zA-Z0-9]{32}$~D',
				substr($directory, strlen($root) + 1)) !== 1)
		{
			return false;
		}
		$storage = defined('BX_TEMPORARY_FILES_DIRECTORY') ? null : self::runtimeStorage();
		if (!defined('BX_TEMPORARY_FILES_DIRECTORY') && ($storage === null || $storage['root'] !== $root))
		{
			return false;
		}
		$path = $root;
		$parts = explode('/', substr($directory, strlen($root) + 1));
		array_unshift($parts, '');
		foreach ($parts as $part)
		{
			$path .= $part === '' ? '' : '/' . $part;
			clearstatcache(true, $path);
			if ($storage !== null ? !self::isOwnedDirectory($path, $storage['uid'], $root)
				: (is_link($path) || !is_dir($path) || realpath($path) !== $path))
			{
				return false;
			}
		}

		return true;
	}

	/** Check the server locator and the opened inode before reading or writing any export bytes. */
	private function openFile(string $name, string $mode): mixed
	{
		$root = self::privateRoot();
		if ($root === null || $this->directory === null || !self::isPrivateDirectory($this->directory, $root))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$path = $this->directory . '/' . $name;
		clearstatcache(true, $path);
		$stat = @lstat($path);
		if ($stat !== false && (($stat['mode'] & 0170000) !== 0100000
			|| (DIRECTORY_SEPARATOR === '\\' ? !ExportWindowsPrivateStorage::isFile($path, $root)
				: realpath($path) !== $path)))
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		$file = @fopen($path, $mode);
		if ($file === false)
		{
			throw new \RuntimeException('STORAGE_ERROR');
		}
		clearstatcache(true, $path);
		$stat = @lstat($path);
		$opened = fstat($file);
		if (!self::isPrivateDirectory($this->directory, $root) || $stat === false || $opened === false
			|| ($stat['mode'] & 0170000) !== 0100000
			|| (DIRECTORY_SEPARATOR === '\\' ? !ExportWindowsPrivateStorage::isFile($path, $root)
				: realpath($path) !== $path)
			|| (DIRECTORY_SEPARATOR === '\\' && (!$stat['ino'] || !$stat['dev'] || !$opened['ino']
				|| !$opened['dev']))
			|| $stat['ino'] !== $opened['ino'] || $stat['dev'] !== $opened['dev'])
		{
			fclose($file);
			throw new \RuntimeException('STORAGE_ERROR');
		}

		return $file;
	}

	/** Finite best-effort GC; unknown entries, live locks and foreign files are left untouched. */
	private static function cleanupRuntimeStorage(array $storage): void
	{
		if (!self::isOwnedDirectory($storage['root'], $storage['uid'], $storage['root']))
		{
			return;
		}
		$entries = self::CLEANUP_ENTRIES;
		$jobs = self::CLEANUP_JOBS;
		self::cleanupBuckets($storage['root'], $storage, 0, $entries, $jobs);
	}

	private static function cleanupBuckets(string $path, array $storage, int $depth, int &$entries, int &$jobs): void
	{
		$handle = @opendir($path);
		if ($handle === false)
		{
			return;
		}
		try
		{
			while ($entries > 0 && $jobs > 0 && ($name = readdir($handle)) !== false)
			{
				$entries--;
				if ($name === '.' || $name === '..')
				{
					continue;
				}
				$pattern = match ($depth) {
					0 => '/^BXTEMP-[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',
					1 => '/^(?:[01][0-9]|2[0-3])$/D',
					default => '/^[a-zA-Z0-9]{32}$/D',
				};
				$child = $path . '/' . $name;
				if (preg_match($pattern, $name) !== 1
					|| !self::isOwnedDirectory($child, $storage['uid'], $storage['root']))
				{
					continue;
				}
				$relative = substr($child, strlen($storage['root']) + strlen('/BXTEMP-'));
				if ($depth === 0 && $relative > date('Y-m-d'))
				{
					continue;
				}
				if ($depth === 1 && $relative >= date('Y-m-d/H'))
				{
					continue;
				}
				if ($depth < 2)
				{
					self::cleanupBuckets($child, $storage, $depth + 1, $entries, $jobs);
					@rmdir($child);
				}
				else
				{
					$jobs--;
					self::cleanupJob($child, $storage);
				}
			}
		}
		finally
		{
			closedir($handle);
		}
	}

	private static function cleanupJob(string $directory, array $storage): void
	{
		if (!self::isPrivateDirectory($directory, $storage['root']))
		{
			return;
		}
		if (@lstat($directory . '/' . self::MEMBERSHIP) === false)
		{
			@rmdir($directory);

			return;
		}
		$manifest = new self();
		$manifest->directory = $directory;
		$manifest->retained = true;
		try
		{
			$manifest->stream = $manifest->openFile(self::MEMBERSHIP, 'rb');
			if (!flock($manifest->stream, LOCK_EX | LOCK_NB))
			{
				return;
			}
			if (file_exists($directory . '/' . self::METADATA))
			{
				$file = $manifest->openFile(self::METADATA, 'rb');
				try
				{
					$metadata = json_decode(stream_get_contents($file, 65537), true);
				}
				finally
				{
					fclose($file);
				}
				if (!is_array($metadata) || !is_int($metadata['expiresAt'] ?? null)
					|| $metadata['expiresAt'] > time())
				{
					return;
				}
			}
			$manifest->delete();
		}
		catch (\Throwable)
		{
			// Cleanup must not prevent a new export when an old job is unreadable.
		}
		finally
		{
			$manifest->retained = true;
			$manifest->close();
		}
	}

	private static function privateRoot(): ?string
	{
		if (DIRECTORY_SEPARATOR === '\\')
		{
			if (!defined('BX_TEMPORARY_FILES_DIRECTORY'))
			{
				return ExportWindowsPrivateStorage::runtimeRoot();
			}
			return trim((string)BX_TEMPORARY_FILES_DIRECTORY) === ''
				? null : ExportWindowsPrivateStorage::configuredRoot(\CTempFile::GetAbsoluteRoot());
		}
		if (!defined('BX_TEMPORARY_FILES_DIRECTORY'))
		{
			$storage = self::runtimeStorage();

			return $storage !== null && self::ensurePrivateDirectory($storage['root'], $storage['uid'])
				? $storage['root'] : null;
		}
		if (trim((string)BX_TEMPORARY_FILES_DIRECTORY) === '')
		{
			return null;
		}
		$root = realpath(\CTempFile::GetAbsoluteRoot());
		$documentRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
		$docroot = $documentRoot === '' ? false : realpath($documentRoot);
		if ($root === false || $docroot === false || $root === '/' || !is_dir($root) || !is_writable($root))
		{
			return null;
		}
		if ($root === $docroot || (str_starts_with($root, $docroot . '/')
			&& $root !== $docroot . '/.bx_temp/default'))
		{
			return null;
		}

		return $root;
	}
}
