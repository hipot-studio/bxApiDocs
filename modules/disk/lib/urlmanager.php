<?php

namespace Bitrix\Disk;

use Bitrix\Disk\Document\DocumentResolveContext;
use Bitrix\Disk\Document\Vibeoffice\Feature as VibeofficeFeature;
use Bitrix\Disk\Document\Vibeoffice\VibeofficeHandler;
use Bitrix\Disk\Internal\Service\SocNet\ForeignUserDiskScope;
use Bitrix\Disk\Internal\Service\UnifiedLink\ExternalLinkContext;
use Bitrix\Disk\Internals\BaseComponent;
use Bitrix\Disk\Internals\Diag;
use Bitrix\Disk\Internals\Error\Error;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Internals\Error\IErrorable;
use Bitrix\Disk\Internals\FileTable;
use Bitrix\Disk\Internals\FolderTable;
use Bitrix\Disk\Internals\ObjectNameKey;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Security\ParameterSigner;
use Bitrix\Disk\Public\Service\UnifiedLink\UrlGenerator;
use Bitrix\Disk\View\Video;
use Bitrix\Extranet;
use Bitrix\Main\Application;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentNullException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\InvalidOperationException;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Web\Uri;
use CBitrix24;

class UrlManager implements IErrorable
{
	public const ERROR_ACCESS_DENIED = 'ACCESS_DENIED';
	public const CARD_DOWNLOAD_PARAMETER = 'downloadMode';
	public const CARD_DOWNLOAD_VALUE = 'card';

	/** The address of the copy carries the signed mark of the link where vibeoffice is on. */
	public const PUBLIC_LINK_CONSUMER_SIGNED_COPY = 'signed-copy';
	/** The address of the copy is the plain one of the object, or the HASH one for the rest. */
	public const PUBLIC_LINK_CONSUMER_UNMARKED_COPY = 'unmarked-copy';
	/** The address a business process hands out; it falls back the way the signed copy does. */
	public const PUBLIC_LINK_CONSUMER_BIZPROC = 'bizproc';

	/** Name of the route of the short public entry; the route belongs to the routing of intranet. */
	public const SHORT_PUBLIC_LINK_ROUTE = 'DiskShortPublicLink';

	/**
	 * Every refusal of resolveFolderPath() reads the same. A storage that does not exist, one the visitor
	 * may not read and a path that is not in it are told apart by nobody who is not allowed in anyway, and
	 * telling them apart is what let a caller walk foreign entity ids and names (mantis 253279).
	 */
	private const RESOLVE_FOLDER_PATH_DENIED = 'Access denied.';

	private const SOCNET_USER_COMPONENT_NAME = 'bitrix:socialnetwork_user';

	/** @var  ErrorCollection */
	protected $errorCollection;
	/** @var  BaseComponent */
	protected $component;
	private UrlGenerator $unifiedUrlGenerator;

	/**
	 * Constructor UrlManager
	 */
	public function __construct()
	{
		$this->errorCollection = new ErrorCollection;

		$this->unifiedUrlGenerator = new UrlGenerator($this->getHostUrl());
	}

	/**
	 * Resolves path in complex component and find target file or folder.
	 * @param \CComponentEngine $engine Component engine.
	 * @param array             $pageCandidates Page candidates.
	 * @param array             &$variables Output variables.
	 * @return int|string
	 */
	public function resolvePathComponentEngine(\CComponentEngine $engine, $pageCandidates, &$variables)
	{
		$component = $engine->getComponent();
		if(!$component)
		{
			$pageId = key($pageCandidates);
			$variables = current($pageCandidates);

			return $pageId;
		}
		/** @var Storage $storage */
		$storage = $component->arParams['STORAGE'];

		foreach ($pageCandidates as $pageId => $variablesTmp)
		{
			if(isset($variablesTmp["PATH"]) && is_string($variablesTmp["PATH"]) && $variablesTmp["PATH"] <> '')
			{
				$variables = array_merge($variablesTmp, $this->resolvePathToFolder($storage, $variablesTmp["PATH"]));
				if(empty($variables['FOLDER_ID']))
				{
					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["FILE_PATH"]) && is_string($variablesTmp["FILE_PATH"]) && $variablesTmp["FILE_PATH"] <> '')
			{
				$variables = array_merge($variablesTmp, $this->resolvePathToFile($storage, $variablesTmp["FILE_PATH"]));
				if(empty($variables['FILE_ID']))
				{
					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["TRASH_PATH"]) && is_string($variablesTmp["TRASH_PATH"]) && $variablesTmp["TRASH_PATH"] <> '')
			{
				$variables = array_merge($variablesTmp, $this->resolvePathToTrashFolder($storage, $variablesTmp["TRASH_PATH"]));
				if(empty($variables['FOLDER_ID']))
				{
					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["TRASH_FILE_PATH"]) && is_string($variablesTmp["TRASH_FILE_PATH"]) && $variablesTmp["TRASH_FILE_PATH"] <> '')
			{
				$variables = array_merge($variablesTmp, $this->resolvePathToTrashFile($storage, $variablesTmp["TRASH_FILE_PATH"]));
				if(empty($variables['FILE_ID']))
				{
					return '';
				}
				return $pageId;
			}
		}

		$pageId = key($pageCandidates);
		$variables = current($pageCandidates);

		return $pageId;
	}

	/**
	 * Resolves path in complex component (socialnetwork) and find target file or folder.
	 * @param \CComponentEngine $engine Component engine.
	 * @param array             $pageCandidates Page candidates.
	 * @param array             &$variables Output variables.
	 * @return int|string
	 */
	public function resolveSocNetPathComponentEngine(\CComponentEngine $engine, $pageCandidates, &$variables)
	{
		$component = $engine->getComponent();
		if(!$component)
		{
			$pageId = key($pageCandidates);
			$variables = current($pageCandidates);

			return $pageId;
		}

		$storage = null;
		foreach ($pageCandidates as $pageId => $variablesTmp)
		{
			if(isset($variablesTmp["PATH"]) && is_string($variablesTmp["PATH"]) && $variablesTmp["PATH"] <> '')
			{
				$storage = $this->getStorageByVariables($variablesTmp);
				if(!$storage)
				{
					return '';
				}
				$variables = array_merge($variablesTmp, $this->resolvePathToFolder($storage, $variablesTmp["PATH"]));
				if(empty($variables['FOLDER_ID']))
				{
					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["FILE_PATH"]) && is_string($variablesTmp["FILE_PATH"]) && $variablesTmp["FILE_PATH"] <> '')
			{
				$storage = $this->getStorageByVariables($variablesTmp);
				if(!$storage)
				{
					return '';
				}
				$variables = array_merge($variablesTmp, $this->resolvePathToFile($storage, $variablesTmp["FILE_PATH"]));
				if(empty($variables['FILE_ID']))
				{
					if ($this->isForeignUserDiskPage($component, $variablesTmp))
					{
						// The file card refuses a page without a file the same way it refuses an unreadable file.
						$variables = array_merge($variablesTmp, [
							'STORAGE' => $storage,
							'FILE_ID' => null,
							'RELATIVE_PATH' => null,
							'RELATIVE_ITEMS' => [],
						]);

						return $pageId;
					}

					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["TRASH_PATH"]) && is_string($variablesTmp["TRASH_PATH"]) && $variablesTmp["TRASH_PATH"] <> '')
			{
				$storage = $this->getStorageByVariables($variablesTmp);
				if(!$storage)
				{
					return '';
				}
				$variables = array_merge($variablesTmp, $this->resolvePathToTrashFolder($storage, $variablesTmp["TRASH_PATH"]));
				if(empty($variables['FOLDER_ID']))
				{
					return '';
				}
				return $pageId;
			}
			elseif(isset($variablesTmp["TRASH_FILE_PATH"]) && is_string($variablesTmp["TRASH_FILE_PATH"]) && $variablesTmp["TRASH_FILE_PATH"] <> '')
			{
				$storage = $this->getStorageByVariables($variablesTmp);
				if(!$storage)
				{
					return '';
				}
				$variables = array_merge($variablesTmp, $this->resolvePathToTrashFile($storage, $variablesTmp["TRASH_FILE_PATH"]));
				if(empty($variables['FILE_ID']))
				{
					return '';
				}
				return $pageId;
			}
		}

		$pageId = key($pageCandidates);
		$variables = current($pageCandidates);

		return $pageId;
	}

	private function isForeignUserDiskPage(\CBitrixComponent $component, array $variables): bool
	{
		// getName() answers only for an initialized component, the engine may hold one that is not.
		if ($component->__name !== self::SOCNET_USER_COMPONENT_NAME || empty($variables['user_id']))
		{
			return false;
		}

		return ServiceLocator::getInstance()
			->get(ForeignUserDiskScope::class)
			->appliesTo((int)$variables['user_id'])
		;
	}

	private function getStorageByVariables($variablesTmp)
	{
		$storage = null;
		/** @var Storage $storage */
		if(!empty($variablesTmp['user_id']))
		{
			$storage = Driver::getInstance()->getStorageByUserId((int)$variablesTmp['user_id']);
		}
		elseif(!empty($variablesTmp['group_id']))
		{
			$storage = Driver::getInstance()->getStorageByGroupId((int)$variablesTmp['group_id']);
		}

		return $storage;
	}

	/**
	 * Encodes uri: explodes uri by / and encodes in UTF-8 and rawurlencodes.
	 * @param string $uri Uri.
	 * @return string
	 */
	public function encodeUrn($uri)
	{
		$result = '';
		$parts = preg_split("#(://|:\\d+/|/|\\?|=|&)#", $uri, -1, PREG_SPLIT_DELIM_CAPTURE);

		foreach($parts as $i => $part)
		{
			$result .= ($i % 2)
				? $part
				: rawurlencode($part);
		}

		return $result;
	}

	/**
	 * @param BaseObject|null $object
	 * @param string $hash
	 * @return string
	 * @throws ArgumentNullException
	 * @throws LoaderException
	 */
	public function getPublicExternalLink(?BaseObject $object, string $hash): string
	{
		if ($object instanceof BaseObject && $object->supportsUnifiedLink())
		{
			return $this->getPublicUnifiedLink($object, false);
		}

		// fallback
		return $this->getShortUrlExternalLink([
			'hash' => $hash,
			'action' => 'default',
		], true);
	}

	/**
	 * Returns the address to copy out of a public link. For a file under unified links it carries a signed
	 * mark of the source link, so the opening starts at the access of that link. The mark is issued only
	 * where vibeoffice is on; with it off the address stays the one the portal handed out before.
	 *
	 * @param ExternalLink $externalLink
	 * @return string
	 * @throws ArgumentNullException
	 * @throws LoaderException
	 */
	public function getCopyablePublicExternalLink(ExternalLink $externalLink): string
	{
		$object = $externalLink->getObject();

		if (
			VibeofficeHandler::isEnabled()
			&& $object instanceof File
			&& $externalLink->getScenario() === null
			&& $object->supportsUnifiedLink()
		)
		{
			return $this->getPublicUnifiedLink(
				$object,
				false,
				$this->getSourceMarkOptions($object, $externalLink),
			);
		}

		return $this->getPublicExternalLink($object, (string)$externalLink->getHash());
	}

	/**
	 * Returns the address the given point of issue hands out for a public link. An eligible link gets its short
	 * code on the first issue whatever the switches say, so the code stays the same through a rollback and a
	 * re-enable. The short address is a part of vibeoffice: it goes out only where vibeoffice serves the file,
	 * the named route of the request and a configured origin all allow it; everywhere else, and when the code
	 * cannot be reserved, the point keeps exactly the address it issued before.
	 * The name of the method is the capability a consumer of another module, the mobile application among them,
	 * checks with method_exists() to tell a Disk issuing short addresses from an older one.
	 *
	 * @param ExternalLink $externalLink
	 * @param string $consumer One of the PUBLIC_LINK_CONSUMER_* constants.
	 * @param BaseObject|null $object The object the point of issue addresses, a file link among others; the plain
	 * address it issued before is built from it. The object of the link itself when omitted.
	 * @return string
	 * @throws ArgumentException
	 * @throws ArgumentNullException
	 * @throws LoaderException
	 */
	public function getCopyablePublicExternalLinkForConsumer(
		ExternalLink $externalLink,
		string $consumer,
		?BaseObject $object = null,
	): string
	{
		if (!in_array($consumer, [
			self::PUBLIC_LINK_CONSUMER_SIGNED_COPY,
			self::PUBLIC_LINK_CONSUMER_UNMARKED_COPY,
			self::PUBLIC_LINK_CONSUMER_BIZPROC,
		], true))
		{
			throw new ArgumentException("Unknown consumer of public link: {$consumer}.", 'consumer');
		}

		// The plain profile names the object itself, so the short address of an exact revision is not issued there.
		$issuesShortUrl = $externalLink->canHaveShortCode()
			&& !($consumer === self::PUBLIC_LINK_CONSUMER_UNMARKED_COPY && $externalLink->isSpecificVersion())
		;
		$shortUrl = $issuesShortUrl ? $this->getShortPublicExternalLink($externalLink) : null;
		if ($shortUrl !== null)
		{
			return $shortUrl;
		}

		if ($consumer === self::PUBLIC_LINK_CONSUMER_UNMARKED_COPY)
		{
			return $this->getPublicExternalLink(
				$object ?? $externalLink->getObject(),
				(string)$externalLink->getHash(),
			);
		}

		return $this->getCopyablePublicExternalLink($externalLink);
	}

	/**
	 * Reserves the code before any gate is asked, then builds the short address or returns null where it may
	 * not be issued. A failed reservation is retried by the next issue.
	 *
	 * The gate is the one of vibeoffice for the file: document editing is on, the portal switch allows it,
	 * no ready server of the client takes priority, and the file lies in the projects vibeoffice is limited to.
	 */
	private function getShortPublicExternalLink(ExternalLink $externalLink): ?string
	{
		try
		{
			$code = $externalLink->ensureShortCode();
		}
		catch (SystemException)
		{
			return null;
		}

		$file = $externalLink->getObject();
		if (
			!$file instanceof File
			|| !VibeofficeFeature::servesPortalEditing()
			|| !VibeofficeFeature::isEnabledForContext(DocumentResolveContext::forLoadedFile($file))
		)
		{
			return null;
		}

		$path = $this->getShortPublicLinkPath($code);
		$hostUrl = $this->getConfiguredHostUrl();
		if ($path === null || $hostUrl === null)
		{
			return null;
		}

		if (Loader::includeModule('bitrix24') && !CBitrix24::isCustomDomain())
		{
			$host = parse_url($hostUrl, PHP_URL_HOST);

			return "https://bitrix24public.com/{$host}{$path}";
		}

		return $hostUrl . $path;
	}

	/**
	 * Returns the path of the short public address of the code, or null where the site has no short entry.
	 *
	 * The path comes from the router of the current request, so it carries the directory of the site: the issue
	 * and the canonical address of an opening build it here alike. A site without the named route (a box on url
	 * rewrite only, a site of another wizard, an intranet older than the route) keeps the legacy address.
	 */
	public function getShortPublicLinkPath(string $code): ?string
	{
		try
		{
			$path = Application::getInstance()->getRouter()->route(
				self::SHORT_PUBLIC_LINK_ROUTE,
				['any' => $code],
			);
		}
		catch (SystemException)
		{
			return null;
		}

		if (!is_string($path) || $path === '')
		{
			return null;
		}

		return '/' . trim($path, '/') . '/';
	}

	/**
	 * Unlike {@see UrlManager::getHostUrl()} it never falls back to the host of the request: a public address
	 * names the origin the portal is configured with or is not issued.
	 */
	private function getConfiguredHostUrl(): ?string
	{
		$host = defined('SITE_SERVER_NAME') && SITE_SERVER_NAME
			? SITE_SERVER_NAME
			: Option::get('main', 'server_name')
		;
		if (!is_string($host) || $host === '')
		{
			return null;
		}

		$protocol = \CMain::isHTTPS() ? 'https' : 'http';

		return $protocol . '://' . $this->applyServerPort($host, $protocol);
	}

	/**
	 * The mark is signed for the file and revision the address names, so an opening where they stop
	 * agreeing is refused.
	 */
	private function getSourceMarkOptions(File $file, ExternalLink $externalLink): array
	{
		$versionId = $externalLink->isSpecificVersion() ? (int)$externalLink->getVersionId() : null;

		return [
			'versionId' => $versionId,
			'additionalQueryParams' => [
				ExternalLinkContext::getParameterName() => ExternalLinkContext::create(
					$externalLink,
					$file,
					versionId: $versionId,
				),
			],
		];
	}

	/**
	 * Gets url for external link by parameters.
	 *
	 * Tries to find rewrite condition for disk.external.link.
	 *
	 * @param array $paramsUri Parameters for uri.
	 * @param bool  $absolute Prepend host url.
	 * @return string
	 */
	public function getUrlExternalLink(array $paramsUri, $absolute = false)
	{
		static $rewriteCondition = null;
		if($rewriteCondition === null)
		{

			$extLinksAccessPoints = \CUrlRewriter::getList(array('ID' => 'bitrix:disk.external.link'));
			if(empty($extLinksAccessPoints))
			{
				$rewriteCondition = "#^/docs/pub/(?<hash>[0-9a-f]{32})/(?<action>.*)\$#";
			}
			else
			{
				$rewrite = reset($extLinksAccessPoints);
				$rewriteCondition = $rewrite['CONDITION'];
			}
		}

		$url = $this->buildUrl($rewriteCondition, $paramsUri);
		if ($absolute && Loader::includeModule('bitrix24') && !CBitrix24::isCustomDomain())
		{
			$host = parse_url($this->getHostUrl(), PHP_URL_HOST);

			return "https://bitrix24public.com/{$host}{$url}";
		}

		return ($absolute? $this->getHostUrl() : '') . $url;
	}

	/**
	 * Gets short url on external link by \CBXShortUri.
	 * @param array $paramsUri  Parameters for uri.
	 * @param bool  $absolute Prepend host url.
	 * @return string
	 * @deprecated use getPublicExternalLink
	 */
	public function getShortUrlExternalLink(array $paramsUri, $absolute = false)
	{
		return ($absolute? $this->getHostUrl() : '') . \CBXShortUri::getShortUri($this->getUrlExternalLink($paramsUri, $absolute));
	}

	/**
	 * Gets host url with port and scheme.
	 * @return string
	 * @throws ArgumentNullException
	 */
	public function getHostUrl()
	{
		$protocol = (\CMain::isHTTPS() ? 'https' : 'http');
		if (defined("SITE_SERVER_NAME") && SITE_SERVER_NAME)
		{
			$host = SITE_SERVER_NAME;
		}
		else
		{
			$host =
				Option::get('main', 'server_name', Context::getCurrent()->getServer()->getHttpHost())?:
					Context::getCurrent()->getServer()->getHttpHost()
			;
		}

		return $protocol . '://' . $this->applyServerPort((string)$host, $protocol);
	}

	/**
	 * Adds the non-standard port of the request to a host without one, and drops the standard port of the scheme.
	 */
	private function applyServerPort(string $host, string $protocol): string
	{
		$port = Context::getCurrent()->getServer()->getServerPort();
		if($port <> 80 && $port <> 443 && $port > 0 && mb_strpos($host, ':') === false)
		{
			$host .= ':'.$port;
		}
		elseif($protocol == 'http' && $port == 80)
		{
			$host = str_replace(':80', '', $host);
		}
		elseif($protocol == 'https' && $port == 443)
		{
			$host = str_replace(':443', '', $host);
		}

		return $host;
	}

	/**
	 * Gets path to list where file or folder.
	 * @param BaseObject $object Target file or folder.
	 * @return string
	 */
	public function getPathInListing(BaseObject $object)
	{
		if($object->getStorage()->getRootObjectId() == $object->getId())
		{
			return $object
				->getStorage()
				->getProxyType()
				->getBaseUrlFolderList()
			;
		}

		$crumbs = implode('/', CrumbStorage::getInstance()->getByObject($object));
		if($crumbs)
		{
			$crumbs .= '/';
		}

		return $object
			->getStorage()
			->getProxyType()
			->getBaseUrlFolderList() . $crumbs
		;
	}

	/**
	 * Returns path to list where file or folder is in trashcan.
	 *
	 * @param BaseObject $object Folder or File.
	 * @return string
	 */
	public function getPathInTrashcanListing(BaseObject $object)
	{
		if (!$object->isDeleted())
		{
			return $this->getPathInListing($object);
		}

		$root = $this->getTrashcan($object->getStorage());
		$crumbs = $this->buildPathToDeletedObject($object)?: '';

		return $root . $crumbs;
	}

	/**
	 * Returns path to root of trashcan.
	 *
	 * @param Storage $storage Storage.
	 * @return string
	 */
	public function getTrashcan(Storage $storage)
	{
		return $storage->getProxyType()->getBaseUrlTashcanList();
	}

	/**
	 * Returns path to list folder.
	 * @param Folder $folder Target folder.
	 * @return string
	 */
	public function getPathFolderList(Folder $folder)
	{
		if($folder->getStorage()->getRootObjectId() == $folder->getId())
		{
			return $folder
				->getStorage()
				->getProxyType()
				->getBaseUrlFolderList()
			;
		}

		$crumbs = implode('/', CrumbStorage::getInstance()->getByObject($folder));
		if($crumbs)
		{
			$crumbs .= '/';
		}
		$crumbs .= $folder->getName();

		return $folder
			->getStorage()
			->getProxyType()
			->getBaseUrlFolderList() . $crumbs
		;
	}

	/**
	 * Gets path to detail page of file.
	 * @param File $file Target file.
	 * @return string
	 */
	public function getPathFileDetail(File $file)
	{
		$crumbs = CrumbStorage::getInstance()->getByObject($file, true);

		return $file
			->getStorage()
			->getProxyType()
			->getBaseUrlFileDetail() . implode('/', $crumbs);
	}

	public function getPathFileHistory(File $file): ?string
	{
		$storage = $file->getStorage();
		if (!$storage)
		{
			return null;
		}

		return $storage->getProxyType()->getBaseUrlFileHistory() . $file->getId();
	}

	/**
	 * Gets path to detail page of file in trashcan.
	 * @param File $file Target file.
	 * @return string
	 */
	public function getPathTrashcanFileDetail(File $file)
	{
		if (!$file->isDeleted())
		{
			return $this->getPathFileDetail($file);
		}

		$baseUrlTrashcanFileDetail = $file->getStorage()->getProxyType()->getBaseUrlTrashcanFileDetail();
		$crumbs = $this->buildPathToDeletedObject($file)?: '';

		return $baseUrlTrashcanFileDetail . $crumbs . $file->getOriginalName();
	}

	/**
	 * Gets url for start create file by cloud services.
	 * @param string $typeFile Type of file (docx, pptx, xlsx). See in \Bitrix\Disk\Document\BlankFileData (docx, pptx, xslx).
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @param array $params Array for new optional parameters. Now it's used to provide $targetFolderId from \Bitrix\Disk\Controller\DocumentService
	 * @return string
	 */
	public static function getUrlForStartCreateFile($typeFile, $service, array $params = [])
	{
		return static::getUrlDocumentController('', array_merge([
			'document_action' => 'start',
			'primaryAction' => 'publishBlank',
			'type' => $typeFile,
			'service' => $service,
		], $params));
	}

	/**
	 * Gets url for start edit file by cloud services.
	 * @param mixed $fileId File id.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @return string
	 */
	public static function getUrlForStartEditFile($fileId, $service)
	{
		return static::getUrlDocumentController('', array(
			'document_action' => 'start',
			'primaryAction' => 'publish',
			'objectId' => $fileId,
			'service' => $service,
		));
	}

	/**
	 * Gets url for start edit version of file by cloud services.
	 * @param int $fileId File id.
	 * @param int $versionId Version id.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @return string
	 */
	public static function getUrlForStartEditVersion($fileId, $versionId, $service)
	{
		return static::getUrlDocumentController('', array(
			'document_action' => 'start',
			'primaryAction' => 'publish',
			'objectId' => (int)$fileId,
			'versionId' => (int)$versionId,
			'service' => $service,
		));
	}

	/**
	 * Gets url for show file in cloud service.
	 *
	 * @param int $fileId File id.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @param array $params
	 *
	 * @return string
	 */
	public static function getUrlToShowFileByService($fileId, $service, array $params = array())
	{
		return static::getUrlDocumentController('', array_merge(array(
			'document_action' => 'show',
			'primaryAction' => 'show',
			'objectId' => (int)$fileId,
			'service' => $service,
		), $params));
	}

	/**
	 * Gets url for show version of file in cloud service.
	 * @param int $fileId Id of file.
	 * @param int $versionId Id of version of file.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @return string
	 */
	public static function getUrlToShowVersionByService($fileId, $versionId, $service)
	{
		return static::getUrlDocumentController('', array(
			'document_action' => 'show',
			'primaryAction' => 'show',
			'objectId' => (int)$fileId,
			'versionId' => (int)$versionId,
			'service' => $service,
		));
	}

	/**
	 * Gets url for show file in cloud service (userfield context).
	 * @param int $attachedId Id of attached object.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @return string
	 */
	public static function getUrlToShowAttachedFileByService($attachedId, $service)
	{
		return static::getUrlUfController('', array(
			'document_action' => 'show',
			'primaryAction' => 'show',
			'attachedId' => (int)$attachedId,
			'service' => $service,
		));
	}

	/**
	 * Gets url for start creating file in cloud service (userfield context).
	 * @param string $typeFile Type of file (docx, pptx, xlsx). See in \Bitrix\Disk\Document\BlankFileData (docx, pptx, xslx).
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @param array $params Array for new optional parameters. Now it's used to provide $targetFolderId from \Bitrix\Disk\Controller\DocumentService
	 * @return string
	 */
	public static function getUrlToStartCreateUfFileByService($typeFile, $service, array $params = [])
	{
		return static::getUrlUfController('', array_merge([
			'document_action' => 'start',
			'primaryAction' => 'publishBlank',
			'type' => $typeFile,
			'service' => $service,
		], $params));
	}

	/**
	 * Gets url for start editing file in cloud service (userfield context).
	 * @param int $attachedId Id of attach object.
	 * @param string $service Service which will use to create file. See in subclasses \Bitrix\Disk\Document\DocumentHandler::getCodeName, and event subscribers 'onDocumentHandlerBuildList'.
	 * @return string
	 */
	public static function getUrlToStartEditUfFileByService($attachedId, $service)
	{
		return static::getUrlUfController('', array(
			'document_action' => 'start',
			'primaryAction' => 'publish',
			'attachedId' => $attachedId,
			'service' => $service,
		));
	}

	/**
	 * Gets url to show attached object.
	 * @param int $attachedId Id of attached object.
	 * @param array $params Parameters to add in query.
	 * @return string
	 */
	public static function getUrlToActionShowUfFile($attachedId, array $params = array())
	{
		if(isset($params['width'], $params['height']))
		{
			$params['signature'] = ParameterSigner::getImageSignature($attachedId, $params['width'], $params['height']);
		}
		return static::getUrlUfController('show', array_merge($params, array('attachedId' => $attachedId)));
	}

	/**
	 * Gets url to upload file in userfield context.
	 * @return string
	 */
	public static function getUrlToUploadUfFile()
	{
		return static::getUrlUfController('uploadFile');
	}

	/**
	 * Gets url of userfield controller to run different actions.
	 * @param string $action Action.
	 * @param array  $params Parameters to add in query.
	 * @return string
	 */
	public static function getUrlUfController($action, array $params = array())
	{
		$params['action'] = $action;
		$params['ncc'] = 1;
		return '/bitrix/tools/disk/uf.php?' . http_build_query($params);
	}

	/**
	 * Gets url of focus controller to run different actions.
	 *
	 * @param string $action Action.
	 * @param array $params Parameters to add in query.
	 * @param bool $absolute Generate absolute url with host url.
	 *
	 * @return string
	 */
	public static function getUrlFocusController($action, array $params = array(), $absolute = false)
	{
		$prefix = '';
		if ($absolute)
		{
			$prefix = Driver::getInstance()->getUrlManager()->getHostUrl();
		}

		$params['action'] = $action;
		$params['ncc'] = 1;

		return $prefix . '/bitrix/tools/disk/focus.php?' . http_build_query($params);
	}

	/**
	 * Gets url of document controller to run action with documents.
	 * @param string $action Action.
	 * @param array  $params Parameters to add in query.
	 * @return string
	 */
	public static function getUrlDocumentController($action, array $params = array())
	{
		$params['action'] = $action;
		return '/bitrix/tools/disk/document.php?' . http_build_query($params);
	}

	public static function getUrlForBoardsList(int $userId, array $getParams = [])
	{
		$get = '';
		if ($getParams)
		{
			$get = '?' . http_build_query($getParams);
		}
		return '/company/personal/user/'.$userId.'/disk/boards/' . $get;
	}

	public function getUrlForViewBoard(File $file, $absolute = false, $c_element = null): string
	{
		if ($file->supportsUnifiedLink())
		{
			return $this->getUnifiedLink($file, [
				'absolute' => $absolute,
				'additionalQueryParams' => $c_element ? ['c_element' => $c_element] : [],
			]);
		}

		return ($absolute ? $this->getHostUrl() : '') . '/disk/boards/' . $file->getId() . '/open' . ($c_element ? '?c_element=' . $c_element : '');
	}

	/**
	 * Gets url to open a board on one of its elements.
	 * @param File $file Board file.
	 * @param string $elementId Identifier of the element the board scrolls to.
	 * @param bool $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlForViewBoardElement(File $file, string $elementId, bool $absolute = true): string
	{
		if ($file->supportsUnifiedLink())
		{
			return $this->getUnifiedLink($file, [
				'absolute' => $absolute,
				'additionalQueryParams' => ['elementId' => $elementId],
			]);
		}

		return
			($absolute ? $this->getHostUrl() : '')
			. '/disk/boards/' . $file->getId() . '/open?'
			. http_build_query(['elementId' => $elementId])
		;
	}

	/**
	 * Gets url to open a board on one of its comment threads.
	 * @param File $file Board file.
	 * @param string $commentId Identifier of the comment thread the board opens.
	 * @param bool $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlForViewBoardComment(File $file, string $commentId, bool $absolute = true): string
	{
		$uri = new Uri($this->getUrlForViewBoard($file, $absolute));
		$uri->addParams(['commentId' => $commentId]);

		return $uri->getUri();
	}

	public function getUrlForViewBoardVersion(File $file, int $versionId, $absolute = false): string
	{
		if ($file->supportsUnifiedLink())
		{
			return $this->getUnifiedLink($file, [
				'absolute' => $absolute,
				'versionId' => $versionId,
			]);
		}

		return ($absolute ? $this->getHostUrl() : '') . '/disk/boards/' . $file->getId() . '/open?versionId=' . $versionId;
	}

	public function getUrlForViewAttachedBoard(File $file, int $attachedFileId, $absolute = false, $c_element = null): string
	{
		if ($file->supportsUnifiedLink())
		{
			return $this->getUnifiedLink($file, [
				'absolute' => $absolute,
				'attachedId' => $attachedFileId,
				'additionalQueryParams' => $c_element ? ['c_element' => $c_element] : [],
			]);
		}

		return ($absolute ? $this->getHostUrl() : '') . '/disk/boards/' . $attachedFileId . '/openAttached' . ($c_element ? '?c_element=' . $c_element : '');
	}

	/**
	 * Gets url to download file.
	 * @param File $file Target file.
	 * @param bool $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlForDownloadFile(File $file, $absolute = false)
	{
		return $this->getUrlDownloadController('downloadFile', array('fileId' => $file->getId(), 'filename' => $file->getName()), $absolute);
	}

	public function getUrlForCardDownload(string $downloadUrl, File $file): string
	{
		if ($file->isDeleted() || !VibeofficeHandler::isEditable($file->getExtension()))
		{
			return $downloadUrl;
		}

		return (new Uri($downloadUrl))->addParams([self::CARD_DOWNLOAD_PARAMETER => self::CARD_DOWNLOAD_VALUE])->getUri();
	}

	/**
	 * Gets url to show file.
	 * @param File  $file Target file.
	 * @param array $params Parameters to add in query.
	 * @param bool  $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlForShowFile(File $file, array $params = array(), $absolute = false)
	{
		if(isset($params['width']) && isset($params['height']))
		{
			$params['signature'] = ParameterSigner::getImageSignature($file->getId(), $params['width'], $params['height']);
		}
		$params['ts'] = $file->getUpdateTime()->getTimestamp();
		return $this->getUrlDownloadController('showFile', array_merge($params, array('fileId' => $file->getId(), 'filename' => $file->getName())), $absolute);
	}

	/**
	 * Gets url to show rendered markdown of the file.
	 * Direct read access is assumed (the regular grid). When the file is opened by a unified link,
	 * the caller appends the `_uls` signature itself, the same way it does for the download url.
	 * @param File $file Target file.
	 * @return string
	 */
	public function getUrlForShowMarkdown(File $file): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.file.showMarkdown',
			['fileId' => $file->getId()]
		);
	}

	/**
	 * Gets url to show rendered markdown of the concrete version.
	 * Access is enforced by the version endpoint, so no signature is needed.
	 * @param int $versionId Target version id.
	 * @return string
	 */
	public function getUrlForShowMarkdownVersion(int $versionId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.version.showMarkdown',
			['versionId' => $versionId]
		);
	}

	/**
	 * Gets url to show rendered markdown of the attached object (revision is intrinsic to it).
	 * Access is granted by the attachment, so no signature is needed.
	 * @param int $attachedObjectId Target attached object id.
	 * @return string
	 */
	public function getUrlForShowMarkdownAttached(int $attachedObjectId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.attachedObject.showMarkdown',
			['attachedObjectId' => $attachedObjectId]
		);
	}

	/**
	 * Gets url to show the html file as an isolated document (the source of the viewer page iframe).
	 * A reader who holds unified link access only has no direct rights, so the caller appends the
	 * `_uls` signature itself, as for the download url.
	 * @param int $fileId Target file id.
	 * @return string
	 */
	public function getUrlForShowHtml(int $fileId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.file.showHtml',
			['fileId' => $fileId]
		);
	}

	/**
	 * Gets an absolute portal address of the HTML editor shell.
	 *
	 * The generic unified-link generator intentionally opens HTML files in view mode without an edit
	 * suffix. The editor transition is explicit, so it appends the suffix to the already selected local
	 * HTML route and keeps all binding query parameters.
	 */
	public function getUrlForHtmlEditor(File $file, ?int $attachedObjectId = null): string
	{
		$uri = new Uri($this->getUnifiedLink($file, [
			'absolute' => true,
			'attachedId' => $attachedObjectId,
		]));
		$uri->setPath(rtrim($uri->getPath(), '/') . '/edit');

		return (string)$uri;
	}

	/**
	 * Gets url to prepare or show the TIFF preview of the file.
	 * @param File $file Target file.
	 * @return string
	 */
	public function getUrlForShowTiffPreview(File $file): string
	{
		return $this->getUrlForShowTiffPreviewByFileId((int)$file->getId());
	}

	/**
	 * Gets url to prepare or show the TIFF preview by disk file id.
	 * @param int $fileId Target disk file id.
	 * @return string
	 */
	public function getUrlForShowTiffPreviewByFileId(int $fileId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.file.showTiffPreview',
			['fileId' => $fileId],
		);
	}

	/**
	 * Gets url to show the html of the concrete version as an isolated document.
	 * A reader who holds unified link access only has no direct rights on the file the version belongs
	 * to, so the caller appends the `_uls` signature of that pair itself, as for the download url.
	 * @param int $versionId Target version id.
	 * @return string
	 */
	public function getUrlForShowHtmlVersion(int $versionId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.version.showHtml',
			['versionId' => $versionId]
		);
	}

	/**
	 * Gets url to prepare or show the TIFF preview of the concrete version.
	 * @param int $versionId Target version id.
	 * @return string
	 */
	public function getUrlForShowTiffPreviewVersion(int $versionId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.version.showTiffPreview',
			['versionId' => $versionId],
		);
	}

	/**
	 * Gets url to show the html of the attached object (revision is intrinsic to it).
	 * Access is granted by the attachment, so no signature is needed.
	 * @param int $attachedObjectId Target attached object id.
	 * @return string
	 */
	public function getUrlForShowHtmlAttached(int $attachedObjectId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.attachedObject.showHtml',
			['attachedObjectId' => $attachedObjectId]
		);
	}

	/**
	 * Gets url to prepare or show the TIFF preview of the attached object.
	 * @param int $attachedObjectId Target attached object id.
	 * @return string
	 */
	public function getUrlForShowTiffPreviewAttached(int $attachedObjectId): string
	{
		return (string)\Bitrix\Main\Engine\UrlManager::getInstance()->create(
			'disk.attachedObject.showTiffPreview',
			['attachedObjectId' => $attachedObjectId],
		);
	}

	/**
	 * Get url to show preview of the file.
	 * @param File $file
	 * @param array $params
	 * @param bool $absolute
	 * @return string
	 */
	public function getUrlForShowPreview(File $file, array $params = array(), $absolute = false)
	{
		if(isset($params['width']) && isset($params['height']))
		{
			$params['signature'] = ParameterSigner::getImageSignature($file->getId(), $params['width'], $params['height']);
		}
		$params['ts'] = $file->getUpdateTime()->getTimestamp();
		$filename = $file->getView()->getPreviewName();
		if(mb_strlen($filename) > 80)
		{
			$filename = mb_substr($filename, 0, 37).'...'.mb_substr($filename, -37);
		}
		return $this->getUrlDownloadController('showPreview', array_merge($params, array('fileId' => $file->getId(), 'filename' => $filename)), $absolute);
	}

	/**
	 * Get url to show viewable version of the file.
	 * @param File $file
	 * @param array $params
	 * @param bool $absolute
	 * @return string
	 */
	public function getUrlForShowView(File $file, array $params = array(), $absolute = false)
	{
		$params['ts'] = $file->getUpdateTime()->getTimestamp();
		return $this->getUrlDownloadController('showView', array_merge($params, array('fileId' => $file->getId())), $absolute);
	}

	/**
	 * Get url to html-code to show viewable version of the file.
	 * @param File $file
	 * @param array $params
	 * @param bool $absolute
	 * @return string
	 */
	public function getUrlForShowViewHtml(File $file, array $params = array(), $absolute = false)
	{
		$params['filename'] = $file->getView()->getName();
		if(mb_strlen($params['filename']) > 80)
		{
			$params['filename'] = mb_substr($params['filename'], 0, 37).'...'.mb_substr($params['filename'], -37);
		}
		$preview = $this->getUrlForShowPreview($file);
		if($file->getView() instanceof Video)
		{
			$pathToView = [
				$this->getUrlForShowView($file, $params),
				$this->getUrlForShowFile($file, $params),
			];
		}
		else
		{
			$pathToView = $this->getUrlForShowView($file, $params);
			$printUrl = $this->getUrlDownloadController('showViewHtml', array_merge($params, array('fileId' => $file->getId(), 'pathToView' => $pathToView, 'preview' => $preview, 'print' => 'Y', 'mode' => 'iframe')), $absolute);
		}
		return $this->getUrlDownloadController('showViewHtml', array_merge($params, array('fileId' => $file->getId(), 'pathToView' => $pathToView, 'preview' => $preview, 'printUrl' => $printUrl)), $absolute);
	}

	/**
	 * Get url to html-code to show viewable version of the attached file.
	 *
	 * @param int $attachedId
	 * @param array $params
	 * @param int $updateTime
	 * @return string
	 */
	public function getUrlForShowAttachedFileViewHtml($attachedId, array $params = array(), $updateTime = 0)
	{
		$pathToView = array(
			$this->getUrlUfController('showView', array('attachedId' => $attachedId, 'tc' => ($updateTime > 0? $updateTime: null))),
			$this->getUrlUfController('show', array('attachedId' => $attachedId, 'tc' => ($updateTime > 0? $updateTime: null))),
		);
		$preview = $this->getUrlUfController('showPreview', array('attachedId' => $attachedId, 'tc' => ($updateTime > 0? $updateTime: null)));
		$printUrl = $this->getUrlUfController('showViewHtml', array_merge($params, array('attachedId' => $attachedId, 'pathToView' => $pathToView, 'preview' => $preview, 'print' => 'Y', 'mode' => 'iframe', 'tc' => ($updateTime > 0? $updateTime: null))));
		return $this->getUrlUfController('showViewHtml', array_merge($params, array('attachedId' => $attachedId, 'pathToView' => $pathToView, 'preview' => $preview, 'printUrl' => $printUrl)));
	}

	/**
	 * Get url to html-code to show viewable version of the attached version.
	 *
	 * @param int $attachedId
	 * @param array $params
	 * @return string
	 */
	public function getUrlForShowAttachedVersionViewHtml($attachedId, array $params = array())
	{
		$pathToView = $this->getUrlUfController('showVersionView', array('attachedId' => $attachedId));
		return $this->getUrlUfController('showViewHtml', array_merge($params, array('attachedId' => $attachedId, 'pathToView' => $pathToView)));
	}

	/**
	 * Get url to show view of the version.
	 * @param Version $version
	 * @param array $params
	 * @param bool $absolute
	 * @return string
	 */
	public function getUrlForShowVersionView(Version $version, array $params = array(), $absolute = false)
	{
		return $this->getUrlDownloadController('showVersionView', array_merge($params, array('fileId' => $version->getObjectId(), 'versionId' => $version->getId())), $absolute);
	}

	/**
	 * Get url to html-code to show view of the version.
	 * @param Version $version
	 * @param array $params
	 * @param bool $absolute
	 * @return string
	 */
	public function getUrlForShowVersionViewHtml(Version $version, array $params = array(), $absolute = false)
	{
		$params['filename'] = $version->getView()->getName();
		$pathToView = $this->getUrlForShowVersionView($version, $params);
		return $this->getUrlDownloadController('showViewHtml', array_merge($params, array('fileId' => $version->getObjectId(), 'versionId' => $version->getId(), 'pathToView' => $pathToView)), $absolute);
	}

	/**
	 * Get url to send file on transformation.
	 * @param File $file
	 * @return string
	 */
	public function getUrlForTransformOnOpen(File $file)
	{
		return $this->getUrlDownloadController('transformOnOpen', array('fileId' => $file->getId()));
	}

	/**
	 * Get url to show transformation.dummy
	 * @param File $file
	 * @param array $params
	 * @return string
	 */
	public function getUrlForShowTransformInfo(File $file, $params = array())
	{
		return $this->getUrlDownloadController('showTransformationInfo', array('fileId' => $file->getId()) + $params);
	}

	/**
	 * Gets url to download version of file.
	 * @param Version $version Version of file.
	 * @param bool $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlForDownloadVersion(Version $version, $absolute = false)
	{
		return $this->getUrlDownloadController('downloadVersion', array(
			'fileId' => $version->getObjectId(),
			'versionId' => $version->getId(),
		), $absolute);
	}

	/**
	 * Gets url of download controller.
	 * @param string $action Action.
	 * @param array  $params Parameters to add in query.
	 * @param bool   $absolute Generate absolute url with host url.
	 * @return string
	 */
	public function getUrlDownloadController($action, array $params = array(), $absolute = false)
	{
		static $rewriteCondition = null;
		if($rewriteCondition === null)
		{

			$accessPoints = \CUrlRewriter::getList(array('ID' => 'bitrix:disk.services'));
			if(empty($accessPoints))
			{
				$rewriteCondition = "#^/disk/(?<action>[0-9a-zA-Z]+)/(?<fileId>[0-9]+)/\?#";
			}
			else
			{
				$rewrite = reset($accessPoints);
				$rewriteCondition = $rewrite['CONDITION'];
			}
		}

		return ($absolute? $this->getHostUrl() : '') .
			$this->buildUrl($rewriteCondition, array('action' => $action, 'ncc' => 1) + $params);
	}

	public function getUrlToDownloadByExternalLink($externalLinkHash, array $params = array(), $absolute = false)
	{
		$params['externalLink'] = $externalLinkHash;
		$params['fileId'] = 0;

		return $this->getUrlDownloadController('downloadByExternalLink', $params, $absolute);
	}

	public function getUrlToGetLastVersionUriByFile($fileId)
	{
		return static::getUrlDocumentController('', array(
			'document_action' => 'getLastVersionUri',
			'service' => 'bitrix',
			'objectId' => $fileId,
		));
	}

	public function getUrlToGetLastVersionUriByAttachedFile($attachedObjectId)
	{
		return $this->getUrlUfController('getLastVersionUri', array(
			'document_action' => 'getLastVersionUri',
			'service' => 'bitrix',
			'attachedId' => $attachedObjectId,
		));
	}


	/**
	 * Generates url for view object in Google.Viewer.
	 * @param string $downloadLink Link to download object.
	 * @return string
	 */
	public function generateUrlForGoogleViewer($downloadLink)
	{
		return 'https://drive.google.com/viewerng/viewer?embedded=true&url=' . urlencode($downloadLink);
	}

	/**
	 * Resolves from path folder id. Search start from root folder of storage.
	 * @param Storage $storage Storage where we run search.
	 * @param string  $path Path to folder.
	 * @return mixed
	 */
	public function resolveFolderIdFromPath(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, $storage->getRootObjectId());
		return $data['OBJECT_ID'];
	}

	/**
	 * Resolves from path file id. Search start from root folder of storage.
	 * @param Storage $storage Storage where we run search.
	 * @param string  $path Path to file.
	 * @return mixed
	 */
	public function resolveFileIdFromPath(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, $storage->getRootObjectId(), ObjectTable::TYPE_FILE);
		return $data['OBJECT_ID'] ?? null;
	}

	/**
	 * Resolves from path file or folder id. Search start from root folder of storage.
	 * @param Storage $storage Storage where we run search.
	 * @param string  $path Path to file or folder.
	 * @return mixed
	 */
	public function resolveObjectIdFromPath(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, $storage->getRootObjectId(), null);
		return $data['OBJECT_ID'];
	}

	/**
	 * Resolves from path file or folder id. Search start from root folder.
	 *
	 * @param BaseObject $rootObject Root object.
	 * @param string     $path Path to file or folder.
	 * @return int
	 * @internal
	 */
	public function resolveObjectIdFromPathUnderRootObject(BaseObject $rootObject, $path)
	{
		$data = $this->resolvePathUnderRootObject($rootObject, $path);

		return $data['OBJECT_ID'];
	}

	/**
	 * Resolves data from path. Search start from root folder.
	 *
	 * @param BaseObject $rootObject Root object.
	 * @param string     $path Path to file or folder.
	 * @return array|null Null when no object of the path is under the root object.
	 * @internal
	 */
	public function resolvePathUnderRootObject(BaseObject $rootObject, $path)
	{
		$data = $this->resolvePath($rootObject->getStorage(), $path, $rootObject->getId(), null);
		if ($data === null)
		{
			return null;
		}

		if($data['RELATIVE_PATH'] === '/' && $data['OBJECT_ID'] == $rootObject->getStorage()->getId())
		{
			return array(
				'STORAGE' => $rootObject->getStorage(),
				'OBJECT_ID' => $rootObject->getId(),
				'RELATIVE_PATH' => '/',
				'RELATIVE_ITEMS' => array(),
			);
		}

		return $data;
	}

	/**
	 * @param BaseObject $baseObject
	 * @param array{
	 *     absolute?: bool,
	 *     attachedId?: ?int,
	 *     versionId?: ?int,
	 *     noRedirect?: bool,
	 *     exactMode?: bool,
	 *     additionalQueryParams?: array
	 * } $options
	 * @return string
	 */
	public function getUnifiedLink(BaseObject $baseObject, array $options = []): string
	{
		return $this->buildUnifiedLink($baseObject, false, $options);
	}

	/**
	 * @param BaseObject $baseObject
	 * @param array{
	 *     absolute?: bool,
	 *     attachedId?: ?int,
	 *     versionId?: ?int,
	 *     noRedirect?: bool,
	 *     additionalQueryParams?: array
	 * } $options
	 * @return string
	 */
	public function getUnifiedEditLink(BaseObject $baseObject, array $options = []): string
	{
		return $this->buildUnifiedLink($baseObject, true, $options);
	}

	/**
	 * @param BaseObject $baseObject
	 * @param bool $isEdit
	 * @param array{
	 *     absolute?: bool,
	 *     attachedId?: ?int,
	 *     versionId?: ?int,
	 *     noRedirect?: bool,
	 *     additionalQueryParams?: array
	 * } $options
	 * @return string
	 * @throws ArgumentNullException
	 * @throws LoaderException
	 */
	public function getPublicUnifiedLink(BaseObject $baseObject, bool $isEdit, array $options = []): string
	{
		static $shouldBeExternal = null;
		static $host = null;

		if (!is_bool($shouldBeExternal))
		{
			$shouldBeExternal = Loader::includeModule('bitrix24') && !CBitrix24::isCustomDomain();
		}

		$options['absolute'] = !$shouldBeExternal;

		$url = $isEdit
			? $this->getUnifiedEditLink($baseObject, $options)
			: $this->getUnifiedLink($baseObject, $options)
		;

		if ($shouldBeExternal)
		{
			if (!is_string($host))
			{
				$host = parse_url($this->getHostUrl(), PHP_URL_HOST);
			}

			$url = "https://bitrix24public.com/$host$url";
		}

		return $url;
	}

	/**
	 * @param BaseObject $baseObject
	 * @param bool $editMode
	 * @param array{
	 *     absolute?: bool,
	 *     attachedId?: ?int,
	 *     versionId?: ?int,
	 *     noRedirect?: bool,
	 *     additionalQueryParams?: array
	 * } $options
	 * @return string
	 */
	private function buildUnifiedLink(BaseObject $baseObject, bool $editMode, array $options): string
	{
		$absolute = $options['absolute'] ?? false;
		$attachedId = $options['attachedId'] ?? null;
		$versionId = $options['versionId'] ?? null;
		$noRedirect = $options['noRedirect'] ?? false;
		$exactMode = $options['exactMode'] ?? false;
		$additionalQueryParams = is_array($options['additionalQueryParams'] ?? null) ? $options['additionalQueryParams'] : [];

		return $this->unifiedUrlGenerator
			->forEditing($editMode)
			->asAbsolute($absolute)
			->withoutRedirect($noRedirect)
			->withExactMode($exactMode)
			->setAdditionalQueryParams($additionalQueryParams)
			->build($baseObject, $attachedId, $versionId)
		;
	}

	/**
	 * Getting array of errors.
	 * @return Error[]
	 */
	public function getErrors()
	{
		return $this->errorCollection->toArray();
	}

	/**
	 * Getting array of errors with the necessary code.
	 * @param string $code Code of error.
	 * @return Error[]
	 */
	public function getErrorsByCode($code)
	{
		return $this->errorCollection->getErrorsByCode($code);
	}

	/**
	 * Getting once error with the necessary code.
	 * @param string $code Code of error.
	 * @return Error[]
	 */
	public function getErrorByCode($code)
	{
		return $this->errorCollection->getErrorByCode($code);
	}

	/**
	 * Sets component, which may use in url manager.
	 * @param BaseComponent $component Component.
	 * @return $this
	 * @internal
	 */
	public function setComponent(BaseComponent $component)
	{
		$this->component = $component;

		return $this;
	}

	/**
	 * Generate uri from url rewrite condition.
	 * Example: $rewriteCondition "#^/pub/(?<hash>[0-9a-f]{32})/(?<action>.*)\$#"
	 * $paramsUri = array('hash' => '9339b4c32205f397e1d0506c7da2a7dd', 'action' => 'download', 'time' => time())
	 *
	 * And buildUrl return: /pub/9339b4c32205f397e1d0506c7da2a7dd/default?time=1397813404
	 * @param string $rewriteCondition  Rewrite condition.
	 * @param array $paramsUri Parameters to add in query.
	 * @return string
	 */
	protected function buildUrl($rewriteCondition, array $paramsUri)
	{
		$replaceNamedPattern = array();
		if(preg_match_all('#(\(\?\<([a-zA-Z]+)\>(?:.*)\))#U', $rewriteCondition, $matches, PREG_SET_ORDER))
		{
			foreach ($matches as $namedPattern)
			{
				//name of subpattern
				if(isset($paramsUri[$namedPattern[2]]))
				{
					$replaceNamedPattern[$namedPattern[1]] = $paramsUri[$namedPattern[2]];
					unset($paramsUri[$namedPattern[2]]);
				}
			}
			unset($namedPattern);

			$replaceNamedPattern['(.*)'] = '';

			$uri = strtr($rewriteCondition, $replaceNamedPattern);

			$patternDelimiter = $uri[0];
			$uri = trim(mb_substr($uri, 1, mb_strrpos($uri, $patternDelimiter) - 1), '^$');
			$uri = strtr($uri, ['\?' => '?']);
			$queryParamSeparator = !str_contains($uri, '?') ? '?' : '&';

			return $uri . $queryParamSeparator . http_build_query($paramsUri);
		}

		return '/';
	}

	private function resolvePath(Storage $storage, $path, $lookUpFromFolderId, $lastPart = FolderTable::TYPE_FOLDER)
	{
		Diag::getInstance()->collectDebugInfo('urlmanager');

		if (!is_string($path))
		{
			return null;
		}

		$path = trim($path, '/');
		$relativeItems = array();
		if ($path === '' && $lastPart == FileTable::TYPE)
		{
			return null;
		}
		elseif ($path === '' && $lastPart === null)
		{
			return array(
				'STORAGE' => $storage,
				'OBJECT_ID' => $lookUpFromFolderId?: $storage->getRootObjectId(),
				'RELATIVE_PATH' => '/',
				'RELATIVE_ITEMS' => $relativeItems,
			);
		}

		if ( ($path === '' || $path === 'index.php') && $lastPart == FolderTable::TYPE)
		{
			//by default we show root folder.
			return array(
				'STORAGE' => $storage,
				'OBJECT_ID' => $storage->getRootObjectId(),
				'RELATIVE_PATH' => '/',
				'RELATIVE_ITEMS' => $relativeItems,
			);
		}

		$filter = array(
			'TYPE' => FolderTable::TYPE_FOLDER,
			'STORAGE_ID' => $storage->getId(),
		);

		if($lookUpFromFolderId !== null)
		{
			$filter['PARENT_ID'] = $lookUpFromFolderId;
		}

		$partsOfPath = explode('/', $path);
		if(end($partsOfPath) == 'index.php' && $lastPart !== FileTable::TYPE)
		{
			array_pop($partsOfPath);
		}
		foreach ($partsOfPath as $i => $pieceOfPath)
		{
			if($i === (count($partsOfPath) - 1))
			{
				if($lastPart !== null)
				{
					$filter['TYPE'] = $lastPart;
				}
				else
				{
					unset($filter['TYPE']);
				}
			}

			$folder = ObjectNameKey::findSameName(
				[
					'filter' => $filter,
					'select' => ['ID', 'NAME', 'REAL_OBJECT_ID', 'STORAGE_ID', 'PARENT_ID'],
				],
				$pieceOfPath,
			);

			if(!$folder)
			{
				return null;
			}
			if($folder['REAL_OBJECT_ID'])
			{
				$filter['PARENT_ID'] = $folder['REAL_OBJECT_ID'];
				unset($filter['STORAGE_ID']);
			}
			else
			{
				$filter['PARENT_ID'] = $folder['ID'];
				$filter['STORAGE_ID'] = $folder['STORAGE_ID'];
			}
			$lookUpFromFolderId = $folder['ID'];

			$relativeItems[] = array(
				'ID' => $folder['ID'],
				'NAME' => $pieceOfPath,
			);
		}
		unset($pieceOfPath);

		Diag::getInstance()->logDebugInfo('urlmanager');

		return array(
			'STORAGE' => $storage,
			'OBJECT_ID' => $lookUpFromFolderId,
			'RELATIVE_PATH' => implode('/', $partsOfPath),
			'RELATIVE_ITEMS' => $relativeItems,
		);
	}

	private function resolvePathToFolder(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, $storage->getRootObjectId());
		$data['FOLDER_ID'] = $data['OBJECT_ID'];
		unset($data['OBJECT_ID']);

		return $data;
	}

	private function resolvePathToFile(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, $storage->getRootObjectId(), FileTable::TYPE_FILE);
		$data['FILE_ID'] = $data['OBJECT_ID'];
		unset($data['OBJECT_ID']);

		return $data;
	}

	private function resolvePathToTrashFolder(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, null);
		$data['FOLDER_ID'] = $data['OBJECT_ID'];
		unset($data['OBJECT_ID']);

		return $data;
	}

	private function resolvePathToTrashFile(Storage $storage, $path)
	{
		$data = $this->resolvePath($storage, $path, null, FileTable::TYPE_FILE);
		$data['FILE_ID'] = $data['OBJECT_ID'];
		unset($data['OBJECT_ID']);

		return $data;
	}

	private function buildPathToDeletedObject(BaseObject $object)
	{
		if (!$object->isDeleted())
		{
			throw new InvalidOperationException('Object is not deleted');
		}

		if ($object->getDeletedType() == ObjectTable::DELETED_TYPE_ROOT)
		{
			return '';
		}

		$parentRows = ObjectTable::getParents($object->getId(), array(
			'select' => array(
				'ID', 'NAME', 'DELETED_TYPE',
			),
			'filter' => array(
				'!==DELETED_TYPE' => ObjectTable::DELETED_TYPE_NONE,
			),
		));

		$pathItems = array();
		foreach ($parentRows as $parentRow)
		{
			$pathItems[] = $parentRow['NAME'];
		}

		return implode('/', $pathItems) . '/';
	}

	/**
	 * @param string $entityType
	 * @param string $entityId
	 * @param string $path
	 * @param ?CurrentUser $currentUser
	 * @return Result
	 */
	public function resolveFolderPath(string $entityType, string $entityId, string $path, ?CurrentUser $currentUser = null)
	{
		$result = new Result();
		$currentUser ??= CurrentUser::get();

		$storage = $this->getStorageByType($entityType, $entityId);
		$rootObject = $storage && !$this->isCompanyFolderPathDenied($storage, $currentUser)
			? $storage->getRootObject()
			: null;
		if (!$rootObject)
		{
			$result->addError(new Error(self::RESOLVE_FOLDER_PATH_DENIED, self::ERROR_ACCESS_DENIED));

			return $result;
		}

		$securityContext = $storage->getSecurityContext($currentUser);

		if ($path === '/')
		{
			if (!$rootObject->canRead($securityContext))
			{
				$result->addError(new Error(self::RESOLVE_FOLDER_PATH_DENIED, self::ERROR_ACCESS_DENIED));

				return $result;
			}

			$result->setData([
				'targetFolder' => $rootObject,
				'breadcrumbs' => [],
			]);

			return $result;
		}

		$resolvedData = $this->resolvePathUnderRootObject($rootObject, $path);
		if (empty($resolvedData['RELATIVE_ITEMS']))
		{
			$result->addError(new Error(self::RESOLVE_FOLDER_PATH_DENIED, self::ERROR_ACCESS_DENIED));

			return $result;
		}

		[
			'RELATIVE_ITEMS' => $breadcrumbs,
			'OBJECT_ID' => $currentFolderId,
		] = $resolvedData;

		$folder = Folder::loadById($currentFolderId);
		if (!$folder || !$folder->canRead($securityContext))
		{
			$result->addError(new Error(self::RESOLVE_FOLDER_PATH_DENIED, self::ERROR_ACCESS_DENIED));

			return $result;
		}

		$reformattedBreadcrumbs = [];
		foreach ($breadcrumbs as $crumb)
		{
			$reformattedBreadcrumbs[] = [
				'id' => (int)$crumb['ID'],
				'name' => $crumb['NAME'],
			];
		}

		$result->setData([
			'targetFolder' => $folder,
			'breadcrumbs' => $reformattedBreadcrumbs,
		]);

		return $result;
	}

	private function isCompanyFolderPathDenied(Storage $storage, CurrentUser $currentUser): bool
	{
		$siteId = (string)$storage->getSiteId();
		$userId = (int)$currentUser->getId();
		if (
			$storage->getEntityType() !== ProxyType\Common::class
			|| $siteId === ''
			|| $storage->getEntityId() !== 'shared_files_' . $siteId
			|| $userId <= 0
			|| !Loader::includeModule('extranet')
			|| User::loadById($userId)?->isIntranetUser()
		)
		{
			return false;
		}

		$role = Extranet\Service\ServiceContainer::getInstance()
			->getExtranetUserRepository()
			->getByUserId($userId)
			?->getRole()
		;

		return $role === null
			? (new Extranet\User($userId))->isExtranet()
			: $role === Extranet\Enum\User\ExtranetRole::Extranet;
	}

	private function getStorageByType(string $entityType, $entityId): ?Storage
	{
		return match($entityType)
		{
			'user' => Driver::getInstance()->getStorageByUserId((int)$entityId),
			'group' => Driver::getInstance()->getStorageByGroupId((int)$entityId),
			'common' => Driver::getInstance()->getStorageByCommonId($entityId),
			default => null,
		};
	}

	public function getUrlForUserDisk(mixed $userId): Uri
	{
		return new Uri("/company/personal/user/$userId/disk/path/");
	}
}
