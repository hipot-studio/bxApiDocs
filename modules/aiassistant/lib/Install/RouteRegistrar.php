<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Install;

use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;

/**
 * Registration of the module route file in the router configuration.
 *
 * The router reads its file list from the global `/bitrix/routes/.settings.php` only
 * ({@see \Bitrix\Main\Application::initializeRouter()}); a `routing` section inside a module's own
 * `.settings.php` is never looked at. So the file has to be copied into `/bitrix/routes/` *and*
 * its name added to that global list - otherwise `POST /mcp/server/` resolves to nothing.
 *
 * Both operations are idempotent: install, every update of an already installed portal and a
 * repeated run all end with exactly one entry.
 */
final class RouteRegistrar
{
	public const ROUTE_FILE = 'web_aiassistant.php';

	public static function register(?string $configPath = null): bool
	{
		$path = $configPath ?? self::getDefaultConfigPath();
		if (!self::hasPathConfiguration())
		{
			return self::reportUnusableConfiguration($path);
		}

		$config = self::getConfiguration($path);
		$files = self::readFiles($config);

		if (in_array(self::ROUTE_FILE, $files, true))
		{
			return true;
		}

		if (!self::isWritable($path))
		{
			return self::reportUnusableConfiguration($path);
		}

		$files[] = self::ROUTE_FILE;
		$config->add('routing', ['config' => array_values($files)]);
		$config->saveConfiguration();

		// A save that silently kept the old section leaves the endpoint unreachable.
		return self::isRegistered($path);
	}

	public static function unregister(?string $configPath = null): bool
	{
		$path = $configPath ?? self::getDefaultConfigPath();
		if (!self::hasPathConfiguration())
		{
			return self::reportUnusableConfiguration($path);
		}

		$config = self::getConfiguration($path);
		$files = self::readFiles($config);

		if (!in_array(self::ROUTE_FILE, $files, true))
		{
			return true;
		}

		if (!self::isWritable($path))
		{
			return self::reportUnusableConfiguration($path);
		}

		$files = array_values(array_filter($files, static fn($file): bool => $file !== self::ROUTE_FILE));
		$config->add('routing', ['config' => $files]);
		$config->saveConfiguration();

		return true;
	}

	public static function isRegistered(?string $configPath = null): bool
	{
		return in_array(self::ROUTE_FILE, self::readFiles(self::getConfiguration($configPath)), true);
	}

	public static function getDefaultConfigPath(): string
	{
		return Loader::getDocumentRoot() . '/bitrix/routes/.settings.php';
	}

	/**
	 * @return string[]
	 */
	private static function readFiles(Configuration $config): array
	{
		$routing = $config->get('routing');

		return is_array($routing['config'] ?? null) ? array_values($routing['config']) : [];
	}

	private static function getConfiguration(?string $configPath): Configuration
	{
		return Configuration::getInstanceByPath($configPath ?? self::getDefaultConfigPath());
	}

	private static function hasPathConfiguration(): bool
	{
		// Old kernels have no per-path configuration; there the file list cannot be edited safely.
		return method_exists(Configuration::class, 'getInstanceByPath');
	}

	/**
	 * saveConfiguration() rewrites the whole file, so the file itself has to be writable - or, when
	 * it does not exist yet, the directory it would be created in.
	 */
	private static function isWritable(string $configPath): bool
	{
		return file_exists($configPath)
			? is_writable($configPath)
			: is_writable(dirname($configPath));
	}

	private static function reportUnusableConfiguration(string $configPath): bool
	{
		AddMessage2Log('aiassistant: the MCP route file list cannot be written: ' . $configPath);

		return false;
	}
}
