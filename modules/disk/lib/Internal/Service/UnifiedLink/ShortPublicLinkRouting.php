<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\UnifiedLink;

use Bitrix\Main\Application;
use Bitrix\Main\IO\Path;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\SiteTable;
use Bitrix\Main\UrlRewriter;

final class ShortPublicLinkRouting
{
	private const SERVICE_PATH = '/bitrix/services/disk/short_public_link.php';

	public static function invalidateRulesCache(?string $siteId = null): void
	{
		$roots = [];
		foreach ([
			$_SERVER['DOCUMENT_ROOT'] ?? '',
			Application::getDocumentRoot(),
		] as $candidate)
		{
			if (is_string($candidate) && $candidate !== '')
			{
				$roots[] = rtrim(Path::normalize($candidate), '/');
			}
		}
		if ($siteId !== null && $siteId !== '')
		{
			try
			{
				$site = SiteTable::getRow(['filter' => ['=LID' => $siteId], 'cache' => ['ttl' => 3600]]);
				if (is_array($site))
				{
					$roots[] = rtrim(self::getDocumentRoot($site), '/');
				}
			}
			catch (\Throwable)
			{
			}
		}
		foreach (array_unique($roots) as $root)
		{
			if ($root !== '')
			{
				self::invalidatePhpFileCache($root . '/urlrewrite.php');
			}
		}
	}

	public static function installForSite(string $siteId): string
	{
		if (ModuleManager::isModuleInstalled('bitrix24'))
		{
			return 'skipped_cloud';
		}

		$site = self::getSite($siteId);
		$documentRoot = self::getDocumentRoot($site);
		$rulesFile = $documentRoot . '/urlrewrite.php';
		if (!is_file($documentRoot . self::SERVICE_PATH))
		{
			return 'skipped_no_file';
		}

		$directory = '/' . trim((string)$site['DIR'], '/');
		$directory = rtrim($directory, '/') . '/';
		$condition = '#^' . preg_quote($directory . 'docs/pub/s/', '#') . '#';
		self::checkRulesFile($documentRoot, $siteId);
		$expected = [
			'CONDITION' => $condition,
			'RULE' => '',
			'ID' => '',
			'PATH' => self::SERVICE_PATH,
			'SORT' => 100,
		];
		$existing = UrlRewriter::getList($siteId, ['CONDITION' => $condition]);
		foreach ($existing as $rule)
		{
			if (($rule['PATH'] ?? null) !== self::SERVICE_PATH)
			{
				return 'exists';
			}
		}
		if (count($existing) === 1)
		{
			if (self::matchesExpected($existing[0], $expected))
			{
				return 'exists';
			}
			UrlRewriter::update($siteId, ['CONDITION' => $condition], $expected);
			self::invalidatePhpFileCache($rulesFile);
		}
		else
		{
			if ($existing !== [])
			{
				UrlRewriter::delete($siteId, ['CONDITION' => $condition]);
				self::invalidatePhpFileCache($rulesFile);
			}
			UrlRewriter::add($siteId, $expected);
			self::invalidatePhpFileCache($rulesFile);
		}
		self::checkRulesFile($documentRoot, $siteId);
		$written = UrlRewriter::getList($siteId, ['CONDITION' => $condition]);
		if (count($written) === 1 && self::matchesExpected($written[0], $expected))
		{
			return 'added';
		}

		throw new \RuntimeException("Cannot register the short public link rule for site {$siteId}");
	}

	public static function uninstallForSite(string $siteId): void
	{
		$documentRoot = self::getDocumentRoot(self::getSite($siteId));
		$rulesFile = $documentRoot . '/urlrewrite.php';
		self::checkRulesFile($documentRoot, $siteId);
		$groups = [];
		$ownedConditions = [];
		foreach (UrlRewriter::getList($siteId) as $rule)
		{
			$groups[$rule['CONDITION']][] = $rule;
			if (($rule['PATH'] ?? null) === self::SERVICE_PATH)
			{
				$ownedConditions[$rule['CONDITION']] = true;
			}
		}
		if ($ownedConditions === [])
		{
			return;
		}

		foreach ($ownedConditions as $condition => $_)
		{
			$foreignRules = [];
			$allHavePath = true;
			foreach ($groups[$condition] as $rule)
			{
				$allHavePath = $allHavePath && array_key_exists('PATH', $rule);
				if (($rule['PATH'] ?? null) !== self::SERVICE_PATH)
				{
					$foreignRules[] = $rule;
				}
			}
			$filter = ['CONDITION' => $condition];
			if ($foreignRules !== [] && $allHavePath)
			{
				$filter['PATH'] = self::SERVICE_PATH;
			}
			UrlRewriter::delete($siteId, $filter);
			self::invalidatePhpFileCache($rulesFile);
			if (!$allHavePath)
			{
				// UrlRewriter's PATH filter reads missing keys, so rebuild this mixed group by condition.
				foreach ($foreignRules as $index => $foreign)
				{
					$restoreCondition = $index === 0
						? $condition
						: '#(?!)disk-short-link-' . bin2hex(random_bytes(16)) . '#'
					;
					UrlRewriter::add($siteId, [
						'CONDITION' => $restoreCondition,
						'RULE' => $foreign['RULE'] ?? '',
						'ID' => $foreign['ID'] ?? null,
						'PATH' => $foreign['PATH'] ?? null,
						'SORT' => $foreign['SORT'] ?? 100,
					]);
					self::invalidatePhpFileCache($rulesFile);
					if ($restoreCondition !== $condition)
					{
						// add() deduplicates by condition; update() can restore a hand-edited duplicate.
						UrlRewriter::update($siteId, ['CONDITION' => $restoreCondition], ['CONDITION' => $condition]);
						self::invalidatePhpFileCache($rulesFile);
					}
				}
			}
		}
		self::checkRulesFile($documentRoot, $siteId);
		foreach (UrlRewriter::getList($siteId) as $rule)
		{
			if (($rule['PATH'] ?? null) === self::SERVICE_PATH)
			{
				throw new \RuntimeException("Cannot remove the short public link rule for site {$siteId}");
			}
		}
	}

	private static function invalidatePhpFileCache(string $file): void
	{
		$targets = [$file];
		$real = realpath($file);
		if ($real !== false && $real !== $file)
		{
			$targets[] = $real;
		}
		foreach ($targets as $target)
		{
			clearstatcache(true, $target);
			if (function_exists('opcache_invalidate'))
			{
				@opcache_invalidate($target, true);
			}
		}
	}

	private static function matchesExpected(array $rule, array $expected): bool
	{
		foreach ($expected as $key => $value)
		{
			if (!array_key_exists($key, $rule) || $rule[$key] !== $value)
			{
				return false;
			}
		}

		return true;
	}

	private static function getSite(string $siteId): array
	{
		$site = SiteTable::getRow(['filter' => ['=LID' => $siteId], 'cache' => ['ttl' => 3600]]);
		if (!$site)
		{
			throw new \RuntimeException("Site {$siteId} does not exist");
		}

		return $site;
	}

	private static function getDocumentRoot(array $site): string
	{
		return empty($site['DOC_ROOT'])
			? Application::getDocumentRoot()
			: Path::normalize($site['DOC_ROOT']);
	}

	private static function checkRulesFile(string $documentRoot, string $siteId): void
	{
		$file = $documentRoot . '/urlrewrite.php';
		self::invalidatePhpFileCache($file);
		if (!file_exists($file))
		{
			return;
		}

		if (!is_file($file) || !is_readable($file))
		{
			throw new \RuntimeException("Cannot read URL rewrite rules for site {$siteId}");
		}

		$rules = (static function (string $file): mixed {
			$arUrlRewrite = null;
			include $file;

			return $arUrlRewrite;
		})($file);
		if (!is_array($rules))
		{
			throw new \RuntimeException("Invalid URL rewrite rules for site {$siteId}");
		}

		foreach ($rules as $rule)
		{
			if (
				!is_array($rule)
				|| !is_string($rule['CONDITION'] ?? null)
				|| $rule['CONDITION'] === ''
				|| (isset($rule['PATH']) && !is_string($rule['PATH']))
			)
			{
				throw new \RuntimeException("Invalid URL rewrite rule for site {$siteId}");
			}
		}
	}
}
