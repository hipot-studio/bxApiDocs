<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Realtime\Tags\FolderThumbnailTag;
use Bitrix\Disk\Realtime\Tags\FileThumbnailTag;
use Bitrix\Disk\Security\ParameterSigner;
use Bitrix\Main\Engine\UrlManager;
use Bitrix\Main\Loader;
use Psr\Log\LoggerInterface;

/**
 * Tells the open folders that the thumbnail of a file is ready: the folder of the file and every folder holding
 * a link to it get the event `thumbnailReady`, and the page finds its items by `realObjectId`. The kind of the
 * thumbnail goes by the name of the original, as on the page: a link may be named otherwise.
 * Folder events announce only the current version. UF events identify the completed queue content.
 */
final class ThumbnailReadyNotifier
{
	public const COMMAND = 'thumbnailReady';

	private const PREVIEW_SIZE = 400;

	/** @var \Closure(string[], array): void */
	private readonly \Closure $publisher;
	private readonly LoggerInterface $logger;
	private readonly ThumbnailKindResolver $kindResolver;

	/**
	 * @param (\Closure(string[], array): void)|null $publisher Sends the message to the watch tags.
	 */
	public function __construct(?\Closure $publisher = null, ?LoggerInterface $logger = null)
	{
		$this->publisher = $publisher ?? self::publishToPull(...);
		$this->logger = $logger ?? LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail');
		$this->kindResolver = new ThumbnailKindResolver();
	}

	public function notify(int $bFileId, int $objectId = 0): void
	{
		try
		{
			$this->notifyInner($bFileId);
			if ($bFileId > 0 && $objectId > 0)
			{
				// UF readers use their own permission-checked URL, never the signed folder preview URL.
				($this->publisher)([(new FileThumbnailTag($objectId, $bFileId))->getName()], [
					'module_id' => Driver::INTERNAL_MODULE_ID,
					'command' => 'ufThumbnailReady',
					'params' => ['objectId' => $objectId, 'contentId' => $bFileId],
				]);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logger->error('Thumbnail ready event failed: {message}', [
				'message' => $exception->getMessage(),
				'fileId' => $bFileId,
			]);
		}
	}

	private function notifyInner(int $bFileId): void
	{
		if ($bFileId <= 0)
		{
			return;
		}

		$original = ObjectTable::query()
			->setSelect(['ID', 'PARENT_ID', 'NAME'])
			->where('FILE_ID', $bFileId)
			->where('TYPE', ObjectTable::TYPE_FILE)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->whereColumn('REAL_OBJECT_ID', 'ID')
			->setLimit(1)
			->fetch()
		;
		if (!is_array($original))
		{
			return;
		}

		$objectId = (int)$original['ID'];
		$folderIds = [(int)$original['PARENT_ID']];

		$links = ObjectTable::query()
			->setSelect(['PARENT_ID'])
			->where('REAL_OBJECT_ID', $objectId)
			->whereNot('ID', $objectId)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->fetchAll()
		;
		foreach ($links as $link)
		{
			$folderIds[] = (int)$link['PARENT_ID'];
		}

		$tags = [];
		foreach (array_unique(array_filter($folderIds)) as $folderId)
		{
			$tags[] = (new FolderThumbnailTag($folderId))->getName();
		}
		if (empty($tags))
		{
			return;
		}

		$params = [
			'objectId' => $objectId,
			'realObjectId' => $objectId,
			'previewUrl' => $this->buildPreviewUrl($objectId, $bFileId),
		];
		$kind = $this->kindResolver->resolve((string)$original['NAME']);
		if ($kind !== null)
		{
			$params['kind'] = $kind->value;
		}

		($this->publisher)($tags, [
			'module_id' => Driver::INTERNAL_MODULE_ID,
			'command' => self::COMMAND,
			'params' => $params,
		]);
	}

	/**
	 * The url carries the content of the version: the browser keeps a thumbnail for a day, a new version
	 * gets its own url.
	 */
	private function buildPreviewUrl(int $objectId, int $bFileId): string
	{
		return (string)UrlManager::getInstance()->create('disk.api.file.showPreview', [
			'fileId' => $objectId,
			'contentId' => $bFileId,
			'width' => self::PREVIEW_SIZE,
			'height' => self::PREVIEW_SIZE,
			'signature' => ParameterSigner::getImageSignature($objectId, self::PREVIEW_SIZE, self::PREVIEW_SIZE),
		]);
	}

	/**
	 * @param string[] $tags
	 */
	private static function publishToPull(array $tags, array $message): void
	{
		if (Loader::includeModule('pull'))
		{
			\CPullWatch::AddToStack($tags, $message);
		}
	}
}
