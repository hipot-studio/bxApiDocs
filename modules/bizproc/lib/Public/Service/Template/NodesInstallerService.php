<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\Template;

use Bitrix\Bizproc\Internal\Repository\WorkflowTemplate\Query\ReferenceTemplateQuery;
use Bitrix\Bizproc\Internal\Service\Template\NodeMessageResolver;
use Bitrix\Bizproc\Public\Entity\Template\NodesInstaller;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\EventResult;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Web\Json;
use Bitrix\Bizproc\Api\Enum\Template\WorkflowTemplateType;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\IO;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\File;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTable;

class NodesInstallerService
{
	private const ALLOWED_TEMPLATE_FIELDS = [
		'NAME',
		'DESCRIPTION',
		'PARAMETERS',
		'VARIABLES',
		'CONSTANTS',
		'TEMPLATE',
	];

	private const NODES_DIR = 'bitrix/modules/bizproc/nodes';
	private const INSTALLER_FILE_NAME = 'installer.php';
	private const TEMPLATE_FILE_NAME = 'template.json';
	private const TEMPLATE_LOC_FILE_NAME = 'template.json.php';
	private const PROMPT_DIR_NAME = 'prompt';
	private const PROMPT_FILE_NAME_RU = 'ru.json';
	private const PROMPT_FILE_NAME_EN = 'en.json';
	private const SYSTEM_PROMPT_PROPERTY = 'systemPrompt';
	private const PROMPT_PLACEHOLDER_WRAPPER = '@@@';
	private const RU_PROMPT_LANG_IDS = ['ru', 'kz', 'by'];
	private const SHOULD_TRY_CACHE_TAG = 'bizproc_nodes_installer';
	private const SHOULD_TRY_TTL = 86400; // 1 day

	public function makeTemplatePackage(MakeTemplatePackageDto $request): IO\Directory
	{
		$targetDir = $this->getTargetDirPath($request);
		$dir = Directory::createDirectory($targetDir);

		if (!$dir->isExists())
		{
			throw new InvalidOperationException("Cannot create target directory: {$targetDir}. Maybe, you don't have permissions.");
		}

		$data = $this->getTemplateData($request->id);
		$files = $this->makeFilesData($data, $request);

		foreach ($files as $path => $fileContents)
		{
			$fullPath = $targetDir . '/' . $path;
			File::putFileContents($fullPath, $fileContents);
		}

		return $dir;
	}

	public function trySyncSection(string $sectionId, string $langId = LANGUAGE_ID, bool $force = false): void
	{
		if (!$force && $this->wasTriedRecently($sectionId))
		{
			return;
		}

		if (!$this->lockDb($sectionId))
		{
			return;
		}

		try
		{
			$this->syncSection($sectionId, $langId);
			$this->markTried($sectionId);
		}
		finally
		{
			$this->lockDb($sectionId, release: true);
		}
	}

	public function syncSection(string $sectionId, string $langId = LANGUAGE_ID): void
	{
		if (preg_match('/[^a-z0-9_\-]/i', $sectionId))
		{
			throw new ArgumentException('Invalid section name', 'sectionId');
		}

		$sectionDirs = $this->collectSectionDirs($sectionId);

		foreach ($sectionDirs as $sectionDir)
		{
			$this->installFromSectionDir($sectionDir, $langId);
		}
	}

	/**
	 * Locates the package directory of a single node by its system code, looking through every
	 * directory of the section: the one of this module plus the external ones announced by
	 * bizproc::onGetExternalNodesDirs. That is the same traversal {@see syncSection()} installs from,
	 * so a package shipped by another module resolves here exactly as it does on install.
	 *
	 * @return IO\Directory|null null when neither directory of the section holds such a package
	 */
	public function findPackageDir(string $sectionId, string $systemCode): ?IO\Directory
	{
		if (preg_match('/[^a-z0-9_\-]/i', $sectionId) || preg_match('/[^a-z0-9_\-]/i', $systemCode))
		{
			throw new ArgumentException('Invalid section or system code');
		}

		foreach ($this->collectSectionDirs($sectionId) as $sectionDir)
		{
			$packageDir = $this->findChildDir($sectionDir, $systemCode);
			if ($packageDir !== null)
			{
				return $packageDir;
			}
		}

		return null;
	}

	/**
	 * @return IO\Directory[]
	 */
	private function collectSectionDirs(string $sectionId): array
	{
		$dirs = [];

		$ownDir = new IO\Directory($this->getNodesDir() . '/' . $sectionId);
		if ($ownDir->isExists())
		{
			$dirs[] = $ownDir;
		}

		$event = new Event('bizproc', 'onGetExternalNodesDirs', ['sectionId' => $sectionId]);
		EventManager::getInstance()->send($event);

		foreach ($event->getResults() as $eventResult)
		{
			if ($eventResult->getType() !== EventResult::SUCCESS)
			{
				continue;
			}

			$externalDirs = $eventResult->getParameters()['dirs'] ?? [];
			if (!is_array($externalDirs))
			{
				continue;
			}

			foreach ($externalDirs as $dirPath)
			{
				$externalDir = new IO\Directory($dirPath);
				if ($externalDir->isExists())
				{
					$dirs[] = $externalDir;
				}
			}
		}

		return $dirs;
	}

	/**
	 * Builds the installed template array for a single system node straight from its source files
	 * (template.json + lang + prompt), exactly as {@see syncSection()} would install it, but WITHOUT
	 * touching the database. Useful to obtain the "to-be-installed" template before/without a DB sync.
	 *
	 * @return array|null null when the node dir is absent, does not support the language, or the
	 *                    template file is missing/broken
	 */
	public function buildTemplateFromSource(string $sectionId, string $systemCode, string $langId = LANGUAGE_ID): ?array
	{
		if (preg_match('/[^a-z0-9_\-]/i', $sectionId) || preg_match('/[^a-z0-9_\-]/i', $systemCode))
		{
			throw new ArgumentException('Invalid section or system code');
		}

		$sectionDir = new IO\Directory($this->getNodesDir() . '/' . $sectionId);
		if (!$sectionDir->isExists())
		{
			return null;
		}

		$dir = $this->findChildDir($sectionDir, $systemCode);
		if ($dir === null)
		{
			return null;
		}

		// Same language-support gate as installFromDir(): a template without the requested lang/prompt
		// file is not installed for that language.
		$langDir = new IO\Directory($dir->getPhysicalPath() . '/lang');
		if ($langDir->isExists())
		{
			$langFile = new IO\File($langDir->getPhysicalPath() . "/{$langId}/" . self::TEMPLATE_LOC_FILE_NAME);
			if (!$langFile->isExists())
			{
				return null;
			}
		}

		$promptDir = new IO\Directory($dir->getPhysicalPath() . '/' . self::PROMPT_DIR_NAME);
		if ($promptDir->isExists())
		{
			$promptFile = new IO\File($promptDir->getPhysicalPath() . '/' . $this->getPromptFileName($langId));
			if (!$promptFile->isExists())
			{
				return null;
			}
		}

		$templateFile = null;
		foreach ($dir->getChildren() as $child)
		{
			if ($child->isFile() && $child->getName() === self::TEMPLATE_FILE_NAME)
			{
				/** @var IO\FileEntry $templateFile */
				$templateFile = $child;
				break;
			}
		}

		if ($templateFile === null)
		{
			return null;
		}

		return $this->buildTemplateFromDir($dir, $templateFile, $langId, new NodesInstaller());
	}

	private function getTemplateData(int $id): array
	{
		$data = WorkflowTemplateTable::query()
			->setSelect(self::ALLOWED_TEMPLATE_FIELDS)
			->where('ID', $id)
			->fetch()
		;
		if (!$data)
		{
			throw new ArgumentException("Workflow template with ID {$id} not found.");
		}
		unset($data['ID']);

		return $data;
	}

	private function makeFilesData(array $template, MakeTemplatePackageDto $request): array
	{
		$files = [];
		$prompts = $request->pullAiPrompts ? $this->pullSystemPrompts($template, $request) : [];
		$messages = $this->pullMessages($template, $request);

		$files[self::TEMPLATE_FILE_NAME] = $this->makeJsonFileContents($template);

		if (!empty($messages))
		{
			$files['lang/ru/' . self::TEMPLATE_LOC_FILE_NAME] = $this->makeLangFileContents($messages);
		}

		if (!empty($prompts))
		{
			$files[self::PROMPT_DIR_NAME . '/' . self::PROMPT_FILE_NAME_RU] =
				$this->makeJsonFileContents($prompts)
			;
		}

		$files[self::INSTALLER_FILE_NAME] = $this->makeInstallerFileContents($request);

		return $files;
	}

	private function makeLangFileContents(array $messages): string
	{
		$langFileContent = ['<?php', ''];
		foreach ($messages as $key => $text)
		{
			$langFileContent[] = sprintf('$MESS["%s"] = "%s";', \EscapePHPString($key), \EscapePHPString($text));
		}
		$langFileContent[] = '';

		return implode(PHP_EOL, $langFileContent);
	}

	private function makeJsonFileContents(array $template): string
	{
		return Json::encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
	}

	private function makeInstallerFileContents(MakeTemplatePackageDto $request): string
	{
		$time = time();
		$oldFile = new File($this->getTargetDirPath($request) . '/' . self::INSTALLER_FILE_NAME);
		if ($oldFile->isExists())
		{
			$contents = $oldFile->getContents();
			$contents = preg_replace(
				'|/\*mtime\*/\d+/\*mtime\*/|',
				"/*mtime*/{$time}/*mtime*/",
				$contents,
				1,
				$count
			);
			if ($count > 0)
			{
				return $contents;
			}
		}

		return <<<PHP
<?php

declare(strict_types=1);

use Bitrix\Bizproc\Public\Entity\Template\NodesInstaller;

return new class extends NodesInstaller
{
	public function getModifiedTime(): int
	{
		return /*mtime*/{$time}/*mtime*/;
	}
};

PHP;
	}

	private function pullMessages(array &$template, MakeTemplatePackageDto $request): array
	{
		$messPrefix = 'BIZPROC_NODES_' . strtoupper($request->code) . '_';

		$oldMessages = \Bitrix\Main\Localization\Loc::loadLanguageFile(
			$this->getTargetDirPath($request) . '/' . self::TEMPLATE_LOC_FILE_NAME, 'ru'
		);

		$messages = [];

		// Closure to generate localization prefix
		$getLocPrefix = function (string $type) use (&$messages, $messPrefix): string
		{
			$type = strtoupper($type);
			$i = 1;

			do
			{
				$prefix = $messPrefix . $type . '_' . $i;
				++$i;
			}
			while (isset($messages[$prefix]));

			return $prefix;
		};

		// Closure to create or reuse message id for a given text
		$createMessage = function(string $text, string $key) use (&$messages, $oldMessages, $getLocPrefix): string
		{
			$code = array_search($text, $oldMessages, true);
			if ($code === false || isset($messages[$code]))
			{
				$code = array_search($text, $messages, true);
			}
			if ($code === false)
			{
				$code = $getLocPrefix($key);
			}
			$messages[$code] = $text;

			return '###' . $code . '###';
		};

		// Walk template data and replace non-ascii strings with message placeholders
		array_walk_recursive($template, static function (&$item, $key) use ($createMessage) {
			if (is_string($item) && preg_match('/[^\x00-\x7F]/', $item))
			{
				$item = $createMessage($item, (string)$key);
			}
		});

		ksort($messages);

		return $messages;
	}

	private function pullSystemPrompts(array &$template, MakeTemplatePackageDto $request): array
	{
		$promptPrefix = 'SYSTEMPROMPT_';
		$prompts = [];

		$getPromptCode = function () use (&$prompts, $promptPrefix): string
		{
			$i = 1;

			do
			{
				$code = $promptPrefix . $i;
				++$i;
			}
			while (isset($prompts[$code]));

			return $code;
		};

		$createPrompt = static function (string $text) use (&$prompts, $getPromptCode): string
		{
			$code = array_search($text, $prompts, true);
			if ($code === false)
			{
				$code = $getPromptCode();
			}
			$prompts[$code] = $text;

			return self::PROMPT_PLACEHOLDER_WRAPPER . $code . self::PROMPT_PLACEHOLDER_WRAPPER;
		};

		$pull = static function (array &$item) use (&$pull, $createPrompt): void
		{
			$properties = $item['Properties'] ?? null;
			$systemPrompt = is_array($properties) ? ($properties[self::SYSTEM_PROMPT_PROPERTY] ?? null) : null;

			if (is_string($systemPrompt))
			{
				$item['Properties'][self::SYSTEM_PROMPT_PROPERTY] = $createPrompt($systemPrompt);
			}

			foreach ($item as &$child)
			{
				if (is_array($child))
				{
					$pull($child);
				}
			}
			unset($child);
		};

		$pull($template);
		ksort($prompts);

		return $prompts;
	}

	private function wasTriedRecently(string $sectionId): bool
	{
		$cache = Application::getInstance()->getManagedCache();

		return (bool)$cache->read(self::SHOULD_TRY_TTL, self::SHOULD_TRY_CACHE_TAG . $sectionId);
	}

	private function markTried(string $sectionId): void
	{
		Application::getInstance()->getManagedCache()->set(self::SHOULD_TRY_CACHE_TAG . $sectionId, 1);
	}

	private function lockDb(string $sectionId, bool $release = false): bool
	{
		$name = 'bizproc_nodes_installer_' . $sectionId;
		$connection = Application::getInstance()->getConnection();

		if ($release)
		{
			return $connection->unlock($name);
		}

		return $connection->lock($name);
	}

	private function findChildDir(IO\Directory $sectionDir, string $name): ?IO\Directory
	{
		foreach ($sectionDir->getChildren() as $child)
		{
			if ($child->isDirectory() && $child->getName() === $name)
			{
				/** @var IO\Directory $child */
				return $child;
			}
		}

		return null;
	}

	private function installFromSectionDir(IO\Directory $sectionDir, string $langId): void
	{
		foreach ($sectionDir->getChildren() as $child)
		{
			if ($child->isDirectory())
			{
				/** @var IO\DirectoryEntry $child */
				$this->installFromDir($child, $langId);
			}
		}
	}

	private function installFromDir(IO\DirectoryEntry $dir, string $langId): void
	{
		$templateFile = null;
		$installerFile = null;

		$langDir = new IO\Directory($dir->getPhysicalPath() . '/lang');
		if ($langDir->isExists())
		{
			$langFile = new IO\File($langDir->getPhysicalPath() . "/{$langId}/" . self::TEMPLATE_LOC_FILE_NAME);
			if (!$langFile->isExists())
			{
				return; // template does not support this language
			}
		}

		$promptDir = new IO\Directory($dir->getPhysicalPath() . '/' . self::PROMPT_DIR_NAME);
		if ($promptDir->isExists())
		{
			$promptFile = new IO\File($promptDir->getPhysicalPath() . '/' . $this->getPromptFileName($langId));
			if (!$promptFile->isExists())
			{
				return; // template does not support this language
			}
		}

		foreach ($dir->getChildren() as $child)
		{
			if ($child->isFile())
			{
				if ($child->getName() === self::TEMPLATE_FILE_NAME)
				{
					/** @var IO\FileEntry $templateFile */
					$templateFile = $child;
				}
				elseif ($child->getName() === self::INSTALLER_FILE_NAME)
				{
					/** @var IO\FileEntry $installerFile */
					$installerFile = $child;
				}
			}
		}

		if (!$templateFile)
		{
			return;
		}

		$installerInstance = $this->createInstallerInstance($installerFile);
		if ($installerInstance === null || !$installerInstance->shouldInstall())
		{
			return;
		}

		$systemCode = $dir->getName();

		$query = WorkflowTemplateTable::query()
			->setSelect(['ID', 'MODIFIED', 'IS_MODIFIED'])
			->setLimit(1)
		;
		$tpl = ReferenceTemplateQuery::applyTo($query, $systemCode)->fetchObject();

		if ($tpl?->getIsModified())
		{
			return; // system template modified by user, do not overwrite
		}

		$modifiedTime = $installerInstance->getModifiedTime();
		if (
			$modifiedTime
			&& $tpl
			&& $modifiedTime <= $tpl->getModified()->getTimestamp()
		)
		{
			return; // no changes
		}

		$template = $this->buildTemplateFromDir($dir, $templateFile, $langId, $installerInstance);
		if ($template === null)
		{
			return; // broken template file or references unknown activities
		}

		$template['MODIFIED'] = DateTime::createFromTimestamp($modifiedTime ?: time());
		$template['IS_MODIFIED'] = 'N';
		$template['ACTIVE'] = 'N';

		$isNewInstall = $tpl === null;
		$templateId = $this->upsertTpl($tpl?->getId() ?? 0, $template);

		if ($templateId === null)
		{
			return; // upsert failed, do not fire lifecycle hook
		}

		$this->invokeLifecycleHook(
			$installerInstance,
			$isNewInstall ? 'onInstall' : 'onUpdate',
			$templateId,
		);
	}

	private function invokeLifecycleHook(NodesInstaller $installer, string $method, int $templateId): void
	{
		try
		{
			$installer->$method($templateId);
		}
		catch (\Throwable $e)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($e);
		}
	}

	private function createInstallerInstance(?IO\FileEntry $installerFile): ?NodesInstaller
	{
		if ($installerFile)
		{
			$installerInstance = include $installerFile->getPhysicalPath();
			if ($installerInstance instanceof NodesInstaller)
			{
				return $installerInstance;
			}
		}

		return null;
	}

	/**
	 * Pure file→template transformation shared by installFromDir() and buildTemplateFromSource():
	 * unpack the allowed fields from template.json, resolve localized messages and system prompts, and
	 * attach the workflow document type. Returns null on a broken file or unknown activities. The
	 * install-specific fields (MODIFIED / IS_MODIFIED / ACTIVE) are added by the caller.
	 *
	 * @return array|null
	 */
	private function buildTemplateFromDir(IO\DirectoryEntry $dir, IO\FileEntry $templateFile, string $langId, NodesInstaller $installer): ?array
	{
		$template = $this->unpackJsonToTemplate($templateFile->getContents());
		if (empty($template['TEMPLATE']))
		{
			return null; // broken template file
		}

		$template = $this->replaceMessages($dir, $template, $langId, $installer);
		$template = $this->replaceSystemPrompts($dir, $template, $langId);

		if (!$template)
		{
			return null;
		}

		if (!\CBPWorkflowTemplateLoader::checkTemplateActivities($template['TEMPLATE']))
		{
			return null; // template contains unknown activities, probably from newer modules
		}

		[$module, $entity, $docType] = \Bitrix\Bizproc\Public\Entity\Document\Workflow::getComplexType();
		$template['MODULE_ID'] = $module;
		$template['ENTITY'] = $entity;
		$template['DOCUMENT_TYPE'] = $docType;
		$template['AUTO_EXECUTE'] = \CBPDocumentEventType::None;
		$template['SYSTEM_CODE'] = $dir->getName();
		$template['TYPE'] = WorkflowTemplateType::Nodes->value;

		return $template;
	}

	private function unpackJsonToTemplate(string $json): ?array
	{
		try
		{
			$allFields = \Bitrix\Main\Web\Json::decode($json);
		}
		catch (ArgumentException $e)
		{
			return null;
		}

		return array_intersect_key(
			$allFields,
			array_fill_keys(self::ALLOWED_TEMPLATE_FIELDS, true)
		);
	}

	private function replaceMessages(
		IO\DirectoryEntry $dir,
		array $template,
		string $langId,
		NodesInstaller $installer
	): array
	{
		$messages = \Bitrix\Main\Localization\Loc::loadLanguageFile(
			$dir->getPath() . '/' . self::TEMPLATE_LOC_FILE_NAME, $langId
		);

		return (new NodeMessageResolver())->resolve($template, $messages, $installer);
	}

	private function replaceSystemPrompts(IO\DirectoryEntry $dir, array $template, string $langId): array
	{
		$promptFileName = $this->getPromptFileName($langId);
		$prompts = $this->loadSystemPromptFile(
			$dir->getPath() . '/' . self::PROMPT_DIR_NAME . '/' . $promptFileName
		);

		if (empty($prompts))
		{
			return $template;
		}

		$replace = static function (array &$item) use (&$replace, $prompts): void
		{
			$properties = $item['Properties'] ?? null;
			$systemPrompt = is_array($properties) ? ($properties[self::SYSTEM_PROMPT_PROPERTY] ?? null) : null;

			if (
				is_string($systemPrompt)
				&& str_starts_with(
					$systemPrompt,
					self::PROMPT_PLACEHOLDER_WRAPPER
				)
				&& str_ends_with(
					$systemPrompt,
					self::PROMPT_PLACEHOLDER_WRAPPER
				)
			)
			{
				$wrapperLength = strlen(self::PROMPT_PLACEHOLDER_WRAPPER);
				$code = substr(
					$systemPrompt,
					$wrapperLength,
					-$wrapperLength
				);
				if (isset($prompts[$code]))
				{
					$item['Properties'][self::SYSTEM_PROMPT_PROPERTY] = $prompts[$code];
				}
			}

			foreach ($item as &$child)
			{
				if (is_array($child))
				{
					$replace($child);
				}
			}
			unset($child);
		};

		$replace($template);

		return $template;
	}

	private function loadSystemPromptFile(string $path): array
	{
		$file = new File($path);
		if (!$file->isExists())
		{
			return [];
		}

		try
		{
			$prompts = Json::decode($file->getContents());
		}
		catch (ArgumentException $e)
		{
			return [];
		}

		return is_array($prompts) ? $prompts : [];
	}

	private function upsertTpl(int $id, array $data): ?int
	{
		if ($id > 0)
		{
			$result = WorkflowTemplateTable::update($id, $data);

			return $result->isSuccess() ? $id : null;
		}

		$result = WorkflowTemplateTable::add($data);

		return $result->isSuccess() ? (int)$result->getId() : null;
	}

	private function getNodesDir(): string
	{
		$documentRoot = (string)\Bitrix\Main\Application::getInstance()->getContext()->getServer()->getDocumentRoot();

		return $documentRoot . '/' . self::NODES_DIR;
	}

	private function getTargetDirPath(MakeTemplatePackageDto $request): string
	{
		$nodesDir = $request->outputDir ?? $this->getNodesDir();

		return "{$nodesDir}/{$request->section}/{$request->code}";
	}

	/**
	 * @param string $langId
	 * @return string
	 */
	private function getPromptFileName(string $langId): string
	{
		return in_array(strtolower($langId), self::RU_PROMPT_LANG_IDS, true)
			? self::PROMPT_FILE_NAME_RU
			: self::PROMPT_FILE_NAME_EN
		;
	}
}
