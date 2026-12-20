<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker;

use Bitrix\Im\Model\StickerPackTable;
use Bitrix\Im\Model\StickerTable;
use Bitrix\Im\Model\StickerUserPackTable;
use Bitrix\Im\V2\Analytics\StickerAnalytics;
use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Async\Promise\BackgroundJobPromise;
use Bitrix\Im\V2\Chat;
use Bitrix\Im\V2\Common\ContextCustomer;
use Bitrix\Im\V2\Integration\UI\Sticker\PendingFileCollection;
use Bitrix\Im\V2\Message\Sticker\CustomPacks\UserPack;
use Bitrix\Im\V2\Message\Sticker\Recent\RecentCollection;
use Bitrix\Im\V2\Message\Sticker\CustomPacks\PackNameManager;
use Bitrix\Im\V2\Message\Sticker\Validation\StickerFileValidator;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerAdd;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerDelete;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerPackAdd;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerPackDelete;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerPackLink;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerPackRename;
use Bitrix\Im\V2\Pull\Event\Sticker\StickerPackUnlink;
use Bitrix\Im\V2\Result;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\FileTable;
use Bitrix\Main\IO\InvalidPathException;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Http\Method;
use Bitrix\Main\Web\Http\Promise;
use Bitrix\Main\Web\Http\Request;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Uri;

class CustomPacks implements StickerPacks
{
	use ContextCustomer;

	public const MAX_STICKERS = 50;
	protected const MAX_PACKS = 50;

	protected const LOCK_TIMEOUT = 3;

	/**
	 * A head is read to be judged, so it has to hold the head of the heaviest file that may be judged:
	 * a still image is allowed half a megabyte, and the markers a decoder needs are not bound to the
	 * beginning of it - a JPEG carries its dimensions past whatever colour profile the editor left in
	 * front of them. The parser of an animation cuts the head down to what it reads on its own.
	 */
	protected const FILE_HEAD_LENGTH = StickerFileValidator::MAX_IMAGE_FILE_SIZE;

	/** Seconds a file of half a megabyte is worth waiting for, connection and reading apart */
	protected const FILE_HEAD_CONNECT_TIMEOUT = 5;
	protected const FILE_HEAD_STREAM_TIMEOUT = 10;

	/**
	 * Seconds the reading of the files of one request may take as a whole. A request brings up to a hundred
	 * files, and a storage that answers slowly about each of them would hold the worker for the sum of
	 * the waits: past the budget what is left is refused unread, as it is when the storage goes silent.
	 */
	protected const FILE_READ_TIME_BUDGET = 20;

	/**
	 * Files of a request whose heads are asked for at once. A storage over the network answers about them
	 * side by side, so the worker waits for the slowest of a round rather than for the sum of a hundred:
	 * a request of fifty animations is ten rounds of waiting instead of a hundred. The number is held down
	 * because a round is also what is paid for silence - a storage that says nothing is waited out once
	 * per round - and because the sockets of a round are open at the same time.
	 * A round is only worth this much to a transport that opens its connections side by side; a transport
	 * that opens them one after another reads a file at a time instead, see readsInParallel().
	 */
	protected const FILE_HEAD_PARALLEL_READS = 10;

	/** Marks a refusal of a file that was never read: such a file is not judged, and nothing is done to it */
	protected const UNREAD = ['unread' => true];

	protected const HTTP_STATUS_OK = 200;
	protected const HTTP_STATUS_PARTIAL_CONTENT = 206;

	protected const STICKER_RESIZE_WIDTH = 512;
	protected const STICKER_RESIZE_HEIGHT = 512;

	protected const CACHE_ID = 'sticker_pack_';
	protected const CACHE_DIR = '/bx/imc/sticker/pack/v4/';
	protected const CACHE_TTL = 18144000;

	protected static self $instance;
	protected static array $packs = [];
	protected PackNameManager $packNameManager;
	protected StickerAnalytics $analytics;
	protected StickerFileValidator $fileValidator;

	/**
	 * Tells that the file storage has stopped answering within the request being served. Reading the next
	 * file would buy the same silence for the same wait, so the request stops reading at the first one.
	 */
	protected bool $storageIsSilent = false;

	/** Moment the reading of the files of the request being served has to end by */
	protected float $readDeadline = 0.0;

	/**
	 * Rows of the stored files of the request being served, by file id: read in one query for all of them
	 * rather than one query per file.
	 *
	 * @var array<int, array>
	 */
	protected array $storedFiles = [];

	/**
	 * Heads of the stored files of the request being served, by file id: read before a single file is
	 * judged, a round of them at a time. A file that was not read - gone, unreadable, or left past the
	 * budget - is not here at all, and judging it finds nothing to judge.
	 *
	 * @var array<int, array{head: string, size: int}>
	 */
	protected array $fileHeads = [];

	private function __construct()
	{
		$this->packNameManager = new PackNameManager();
		$this->analytics = new StickerAnalytics(Chat::getInstance(null));
		$this->fileValidator = new StickerFileValidator();
	}

	public static function getInstance(): self
	{
		self::$instance ??= new self();

		return self::$instance;
	}

	public function getList(int $limit, ?int $lastId = null, ?PackType $lastType = null): PackCollection
	{
		$packCollection = new PackCollection();

		if ($lastId !== null && $lastType !== $this->getType())
		{
			return $packCollection;
		}

		$packIds = UserPack::getInstance()->getList($limit, $lastId);

		foreach ($packIds as $packId)
		{
			$pack = $this->getPackById($packId);
			$packCollection->append($pack);
		}

		return $packCollection->setHasNextPage(true);
	}

	public function getStickerById(int $stickerId, int $packId): ?StickerItem
	{
		$pack = $this->getPackById($packId);

		return $pack?->stickers?->offsetGet($stickerId);
	}

	public function getPackById(int $packId): ?PackItem
	{
		if (isset(self::$packs[$packId]))
		{
			return self::$packs[$packId];
		}

		$cache = $this->getCache($packId);
		$packData = $cache->getVars();

		if ($packData !== false)
		{
			self::$packs[$packId] = $this->initByArray($packData);

			return self::$packs[$packId];
		}

		$packData = $this->getPackFromDB($packId);
		$cache->startDataCache();
		$cache->endDataCache($packData);

		self::$packs[$packId] = $this->initByArray($packData);

		return self::$packs[$packId];
	}

	public function isPackAdded(int $packId): bool
	{
		return UserPack::getInstance()->isPackAdded($packId);
	}

	public function addPack(PendingFileCollection $pendingFileCollection, ?string $packName): Result
	{
		if ($pendingFileCollection->namesMoreUploadsThanAPackHolds())
		{
			return (new Result())->addError(new StickerError(StickerError::MAX_STICKERS_ERROR));
		}

		$result = $this->checkUserPackLimit();
		if (!$result->isSuccess())
		{
			return $result;
		}

		$dateCreate = new DateTime();

		$packData = [
			'NAME' => $this->packNameManager->getName($packName),
			'AUTHOR_ID' => $this->getContext()->getUserId(),
			'TYPE' => $this->getType()->value,
			'DATE_CREATE' => $dateCreate,
		];

		$addResult = StickerPackTable::add($packData);
		if (!$addResult->isSuccess())
		{
			return $result->addErrors($addResult->getErrors());
		}

		// a pack the base gave no identifier to is nothing to fill, nothing to give to its author and
		// nothing to tell clients about, so the call ends on the word about the pack itself
		$packId = $addResult->getId();
		if (!is_int($packId) || $packId <= 0)
		{
			return $result->addError(new StickerError(StickerError::PACK_CREATION_ERROR));
		}

		// the fill is asked for even when nothing of the input reached an upload: the files of such a call
		// are refused one by one, and their refusals are the answer the client gets. Its uploads stay
		// temporary until the pack reaches its author: a pack taken back on the way there would spend them
		// on nothing, and the same files could not be sent again
		$result = $this->addStickers($pendingFileCollection, $packId, false, false);

		// a pack no file of the call reached is taken back: kept, it would hold a place of its author among
		// the packs with nothing in it. The call answers with no pack at all, so the refusals of its files
		// reach the client instead of an empty pack
		if ($this->countPackStickers($packId) === 0)
		{
			$this->dropUnfilledPack($packId);

			return $result;
		}

		// the pack reaches its author only once it holds a sticker. The fill reads every file of the call
		// from the storage and lasts as long as that reading, so a pack tied to its author beforehand is a
		// pack a parallel reading of his own answers with - empty, and then taken away without a word, which
		// leaves that client holding a pack no longer there
		$publishResult = $this->publishPack($packId, $dateCreate);
		if (!$publishResult->isSuccess())
		{
			// the teardown waits for the key of the places of the author to be given back: two keys held
			// at once are two ways for the calls of one author to meet. The uploads are left where they
			// are: no file of them was judged, and the same call may come again
			$this->dropUnfilledPack($packId, false);

			return $result->addErrors($publishResult->getErrors());
		}

		// the pack has an author now, so the uploads behind its rows become permanent: from here on the
		// pack is read by those rows, and the temporary storage must not take their files away
		$pendingFileCollection->makePersistent($this->readPackStickerRows($packId));

		$pack = $this->getPackById($packId);
		if ($pack !== null)
		{
			(new StickerPackAdd($pack, $pendingFileCollection->getFileMap()))->send();
			$this->analytics->addAddPack($this->getType());
		}

		return $result->setResult($pack);
	}

	/**
	 * Gives a filled pack to its author. The place among his packs is taken under a key of his own: the limit
	 * was met before the files of the call were read, and that reading lasts long enough for another call of
	 * the same author to take the last free place in the meantime. The count is read from the rows that tie
	 * the packs to him, for a place taken by such a call reaches the base long before any cache.
	 */
	protected function publishPack(int $packId, DateTime $dateCreate): Result
	{
		$result = new Result();

		$connection = Application::getConnection();
		$lockName = $this->getUserPacksLockName();

		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new StickerError(StickerError::PACK_IS_BUSY));
		}

		try
		{
			if ($this->countUserPacks() >= self::MAX_PACKS)
			{
				return $result->addError(new StickerError(StickerError::MAX_PACKS_ERROR));
			}

			UserPack::getInstance()->add($packId, $this->getContext()->getUserId(), $dateCreate);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		return $result;
	}

	/**
	 * Takes back a pack that never became one: no client has been told of it, and nothing about it is worth
	 * an entry in the analytics, so it leaves quietly rather than through the deletion of a pack of its author.
	 * A pack the call did fill and could not give away leaves the same way, the rows of that fill with it:
	 * they belong to a pack nobody can reach any more.
	 *
	 * @param bool $dropFiles files leave with the rows only when the uploads behind them were spent: an
	 *   upload still held by the temporary storage owns its file, and the sweep of that storage takes both
	 */
	protected function dropUnfilledPack(int $packId, bool $dropFiles = true): void
	{
		$fileIds = $dropFiles ? $this->readPackFileIds($packId) : [];

		StickerTable::deleteBatch(['=PACK_ID' => $packId]);
		StickerPackTable::delete($packId);

		$this->cleanCache($packId);

		$this->deleteFilesInBackground($fileIds);
	}

	public function linkPack(int $packId): Result
	{
		$result = $this->checkUserPackLimit();
		if (!$result->isSuccess())
		{
			return $result;
		}

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}

		$linkResult = $this->takePackPlace($pack);
		if (!$linkResult->isSuccess())
		{
			return $result->addErrors($linkResult->getErrors());
		}

		if ($linkResult->getResult() === true)
		{
			(new StickerPackLink($pack))->send();
		}

		return $result->setResult($pack);
	}

	/**
	 * Takes a place among the packs of the user for a pack of another author. The tie of that pack and the
	 * count of the places it takes belong together, so both happen under the key of the places of that user,
	 * and both are read from the rows: through the cache a place a parallel call took is still free, and a
	 * pack it linked is still unlinked.
	 *
	 * @return Result result of a taken place tells whether the tie itself was written
	 */
	protected function takePackPlace(PackItem $pack): Result
	{
		$result = new Result();

		$connection = Application::getConnection();
		$lockName = $this->getUserPacksLockName();

		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new StickerError(StickerError::PACK_IS_BUSY));
		}

		try
		{
			// a pack is being filled for as long as its files are read, and its id is known to anyone all
			// that time. Until it reaches its author it is nobody's pack: a fill no file reached takes it
			// back, and a tie written to it meanwhile would point at nothing and still hold a place
			if (!$this->isHeldByItsAuthor($pack))
			{
				return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
			}

			if ($this->hasPackLink($pack->id))
			{
				return $result->addError(new StickerError(StickerError::LINK_EXISTS));
			}

			if ($this->countUserPacks() >= self::MAX_PACKS)
			{
				return $result->addError(new StickerError(StickerError::MAX_PACKS_ERROR));
			}

			$addResult = UserPack::getInstance()->add(
				$pack->id,
				$this->getContext()->getUserId(),
				new DateTime()
			);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		return $result->setResult($addResult->isSuccess());
	}

	/**
	 * A pack is given to its author once its fill is over, and from then on it is one of his until it is
	 * deleted. The tie is read from the rows: it is written under the key of the places of the author, and
	 * the cache of his packs learns of it last of all.
	 */
	protected function isHeldByItsAuthor(PackItem $pack): bool
	{
		return StickerUserPackTable::getCount([
			'=PACK_ID' => $pack->id,
			'=USER_ID' => $pack->authorId,
		]) > 0;
	}

	public function addStickers(
		PendingFileCollection $pendingFileCollection,
		int $packId,
		bool $sendPush = true,
		bool $commitUploads = true
	): Result
	{
		$result = new Result();

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}
		if ($pack->authorId !== $this->getContext()->getUserId())
		{
			return $result->addError(new StickerError(StickerError::ACCESS_DENIED));
		}

		// a request naming more files than any pack would take is answered by its size alone: read to the
		// limit and cut, it would leave the files past the cut without a word about them
		if ($pendingFileCollection->namesMoreUploadsThanAPackHolds())
		{
			return $result->addError(new StickerError(StickerError::MAX_STICKERS_ERROR));
		}

		// a token that reached no upload leaves the request with its own refusal: the form of the upload
		// shows a reason at the tile of that file rather than losing it without a word
		foreach ($pendingFileCollection->getUnresolvedUuids() as $uuid)
		{
			$result->addError(new StickerError(StickerError::BROKEN_FILE, ['uuid' => $uuid]));
		}

		// a request is refused before a single file of it is read only when the pack has no room for a
		// file at all: how many files of the request are accepted is known after the checks, and the
		// limit is held by the count under the lock
		if ($this->exceedsStickerLimit($this->countPackStickers($packId), 1))
		{
			return $result->addError(new StickerError(StickerError::MAX_STICKERS_ERROR));
		}

		$items = $pendingFileCollection->getItems();
		$fileMap = $pendingFileCollection->getFileMap();
		$checkedItems = [];
		// the silence of the storage and the budget of the reading are facts of a single request
		$this->storageIsSilent = false;
		$this->readDeadline = $this->now() + self::FILE_READ_TIME_BUDGET;
		$fileIds = $this->collectFileIds($items);
		$this->storedFiles = $this->loadStoredFiles($fileIds);
		$this->prefetchFileHeads($fileIds);

		// reading a file may go to the file storage over the network, so it happens before the lock is taken
		foreach ($items as $item)
		{
			$checkResult = $this->checkStickerFile($item);
			if (!$checkResult->isSuccess())
			{
				$result->addErrors($this->nameRejectedFile($checkResult->getErrors(), $item['fileId'], $fileMap));

				continue;
			}

			$item['type'] = $checkResult->getResult();

			$checkedItems[] = $item;
		}

		$this->storedFiles = [];
		$this->fileHeads = [];

		// Rejected uploads stay temporary for the storage sweep. Deleting one here takes CFile's own
		// named lock and can release this fill lock on MySQL 5.6, exposing another fill to stale deletions.
		if (empty($checkedItems))
		{
			return $result;
		}

		$connection = Application::getConnection();
		$lockName = $this->getFillLockName();

		// two parallel fills would read the size of a pack before either of them writes and could take it
		// past the sticker limit, and they would resolve one upload token twice, giving one stored file to
		// two stickers of different packs. The lock is held over the author rather than over a pack: a pack
		// takes stickers from its author alone, so the fills of one author are the only ones that can meet,
		// and they meet over their files as much as over one of their packs
		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new StickerError(StickerError::PACK_IS_BUSY));
		}

		try
		{
			// the uploads were resolved before the files were read, and the reading lasts long enough for
			// another call of the author to take some of them into a sticker: what is written under the lock
			// goes by the uploads that are still there
			$pendingFileCollection->reload();
			$fillResult = $this->fillPack($checkedItems, $pendingFileCollection, $packId, $commitUploads);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		$result->addErrors($fillResult->getErrors());

		$newStickers = $fillResult->getResult();
		if (empty($newStickers))
		{
			return $result;
		}

		$this->cleanCache($packId);

		if ($sendPush)
		{
			$pack = $this->getPackById($packId);
			if ($pack !== null)
			{
				(new StickerAdd($pack))->send();
			}

			$result->setResult($pack);
			$this->analytics->addAddSticker($this->getType(), count($newStickers));
		}

		return $result;
	}

	/**
	 * Writes the accepted uploads into the pack. Runs under the fill lock: the state it reads is the state
	 * it changes, so it is read past the cache, from the base itself.
	 *
	 * @param array<int, array{fileId: int, previewFileId: int|null, type: StickerType}> $checkedItems
	 * @return Result result of a fill holds the written rows
	 */
	protected function fillPack(
		array $checkedItems,
		PendingFileCollection $pendingFileCollection,
		int $packId,
		bool $commitUploads = true
	): Result
	{
		$result = new Result();

		// the pack was there when the files of the call began to be read, and that reading lasts long enough
		// for a parallel deletion to take it away. Rows written into a pack no longer there are rows nothing
		// reaches, and the files behind them would stay in the storage forever
		if (!$this->packExists($packId))
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}

		$fileMap = $pendingFileCollection->getFileMap();
		$presentItems = $this->takePresentItems($checkedItems, $pendingFileCollection, $fileMap, $result);
		$freeItems = $this->takeUnclaimedItems($presentItems, $fileMap, $result);
		if (empty($freeItems))
		{
			return $result;
		}

		if ($this->exceedsStickerLimit($this->countPackStickers($packId), count($freeItems)))
		{
			return $result->addError(new StickerError(StickerError::MAX_STICKERS_ERROR));
		}

		$newStickers = [];

		foreach ($freeItems as $item)
		{
			$newStickers[] = [
				'PACK_ID' => $packId,
				'FILE_ID' => $item['fileId'],
				'TYPE' => $item['type']->value,
				// a still frame belongs to the animation only: kept for a static sticker it would never be used
				'PREVIEW_FILE_ID' => $item['type'] === StickerType::Webm ? $item['previewFileId'] : null,
			];
		}

		$this->saveStickers($newStickers, $pendingFileCollection, $commitUploads);

		return $result->setResult($newStickers);
	}

	/**
	 * Keeps the items whose uploads are still in the temporary storage. A file was judged by the upload
	 * resolved before the lock, and another operation may have dropped that upload in the meantime:
	 * a row written over it would point at a file no longer there. Such an item is refused as a
	 * token that reached no upload, for that is what it has become.
	 *
	 * @param array<int, array{fileId: int, previewFileId: int|null, type: StickerType}> $checkedItems
	 * @param array<int, string> $fileMap
	 * @return array<int, array{fileId: int, previewFileId: int|null, type: StickerType}>
	 */
	protected function takePresentItems(
		array $checkedItems,
		PendingFileCollection $pendingFileCollection,
		array $fileMap,
		Result $result
	): array
	{
		$presentItems = [];

		foreach ($checkedItems as $item)
		{
			$previewFileId = $item['type'] === StickerType::Webm ? $item['previewFileId'] : null;
			$isPresent = $pendingFileCollection->hasUpload($item['fileId'])
				&& ($previewFileId === null || $pendingFileCollection->hasUpload($previewFileId))
			;

			if (!$isPresent)
			{
				$result->addErrors(
					$this->nameRejectedFile([new StickerError(StickerError::BROKEN_FILE)], $item['fileId'], $fileMap)
				);

				continue;
			}

			$presentItems[] = $item;
		}

		return $presentItems;
	}

	/**
	 * Keeps the items whose files no sticker holds yet. An upload token is spent when its row is written,
	 * so two requests that resolved it before either of them wrote would both bring the same stored file:
	 * the second of them is refused here, under the lock that made the pair meet. A file lost this way is
	 * left where it is - the sticker that won it owns it now, and deleting it would take its image away.
	 *
	 * @param array<int, array{fileId: int, previewFileId: int|null, type: StickerType}> $checkedItems
	 * @param array<int, string> $fileMap
	 * @return array<int, array{fileId: int, previewFileId: int|null, type: StickerType}>
	 */
	protected function takeUnclaimedItems(array $checkedItems, array $fileMap, Result $result): array
	{
		$claimedFileIds = $this->readClaimedFileIds($this->collectFileIds($checkedItems));
		if (empty($claimedFileIds))
		{
			return $checkedItems;
		}

		$freeItems = [];

		foreach ($checkedItems as $item)
		{
			$previewFileId = $item['type'] === StickerType::Webm ? $item['previewFileId'] : null;
			$isClaimed = isset($claimedFileIds[$item['fileId']])
				|| ($previewFileId !== null && isset($claimedFileIds[$previewFileId]))
			;

			if ($isClaimed)
			{
				$result->addErrors(
					$this->nameRejectedFile([new StickerError(StickerError::BROKEN_FILE)], $item['fileId'], $fileMap)
				);

				continue;
			}

			$freeItems[] = $item;
		}

		return $freeItems;
	}

	/**
	 * Files already held by a sticker, as its own file or as its still frame. The two columns are read by
	 * separate queries so that each of them is answered by the index of its own column.
	 *
	 * @param int[] $fileIds
	 * @return array<int, true>
	 */
	protected function readClaimedFileIds(array $fileIds): array
	{
		if (empty($fileIds))
		{
			return [];
		}

		$claimed = [];

		foreach (['FILE_ID', 'PREVIEW_FILE_ID'] as $column)
		{
			$rows = StickerTable::query()
				->setSelect([$column])
				->whereIn($column, $fileIds)
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$claimed[(int)$row[$column]] = true;
			}
		}

		return $claimed;
	}

	/**
	 * @param int $stickerCount rows of the pack in the base, never the size of its collection: both
	 *   checks of the limit count the pack the same way
	 */
	protected function exceedsStickerLimit(int $stickerCount, int $addedCount): bool
	{
		return $stickerCount + $addedCount > self::MAX_STICKERS;
	}

	/**
	 * Counts the rows of the pack rather than its collection: the collection drops rows clients cannot use,
	 * and a pack made of such rows would look empty and free to take stickers past the limit.
	 */
	protected function countPackStickers(int $packId): int
	{
		return StickerTable::getCount(['=PACK_ID' => $packId]);
	}

	/**
	 * Asks the base about the pack rather than the cache or the packs this request has already built: a pack
	 * a parallel deletion has taken away is gone from the rows of the base and from nowhere else yet.
	 */
	protected function packExists(int $packId): bool
	{
		return StickerPackTable::getCount(['=ID' => $packId]) > 0;
	}

	/**
	 * Counts the packs of the user by the rows that tie them to him rather than by the collection of them:
	 * the collection comes from the cache, which a place taken by a parallel call reaches last of all.
	 */
	protected function countUserPacks(): int
	{
		return StickerUserPackTable::getCount(['=USER_ID' => $this->getContext()->getUserId()]);
	}

	protected function hasPackLink(int $packId): bool
	{
		return StickerUserPackTable::getCount([
			'=USER_ID' => $this->getContext()->getUserId(),
			'=PACK_ID' => $packId,
		]) > 0;
	}

	/**
	 * @param int|null $userId author of the pack, when the caller has read it already: a deletion meets the
	 *   fills of the author of that pack rather than the fills of whoever runs the deletion
	 */
	protected function getFillLockName(?int $userId = null): string
	{
		return 'im_sticker_fill_user_' . ($userId ?? $this->getContext()->getUserId());
	}

	protected function getUserPacksLockName(): string
	{
		return 'im_sticker_user_packs_' . $this->getContext()->getUserId();
	}

	/**
	 * Rebuilds rejections of a single upload as errors that name their file: an upload form with several
	 * files shows every reason next to the file it belongs to.
	 *
	 * @param \Bitrix\Main\Error[] $errors
	 * @return StickerError[]
	 */
	protected function nameRejectedFile(array $errors, int $fileId, array $fileMap): array
	{
		$named = [];

		foreach ($errors as $error)
		{
			$named[] = $this->fileError($error, $fileId, $fileMap);
		}

		return $named;
	}

	/**
	 * The refusal keeps the words the check refused with: they may name the limits of the very kind of file
	 * that was refused, and the code alone would bring back words of no kind at all.
	 */
	protected function fileError(\Bitrix\Main\Error $error, int $fileId, array $fileMap): StickerError
	{
		$customData = isset($fileMap[$fileId]) ? ['uuid' => $fileMap[$fileId]] : [];

		return new StickerError((string)$error->getCode(), $error->getMessage(), $customData);
	}

	/**
	 * Decides whether a single upload may become a sticker at all, judging by the file content.
	 *
	 * @param array{fileId: int, previewFileId: int|null} $item
	 * @return Result result of an accepted upload holds its StickerType
	 */
	protected function checkStickerFile(array $item): Result
	{
		$result = new Result();

		$validationResult = $this->validateFile($item['fileId']);
		if (!$validationResult->isSuccess())
		{
			return $this->refuseAs($result, $validationResult);
		}

		$stickerType = $validationResult->getResult()['type'];

		// an upload is stored under the kind its bytes told at the gate - or the kind it declared, when the
		// bytes were out of reach there - and the storage serves the file by that name: a picture served as
		// a video, or a video served as a picture, is a sticker a browser may refuse to show
		if (!$this->isStoredAsKind($item['fileId'], $stickerType))
		{
			return $result->addError(new StickerError(StickerError::WRONG_FILE_FORMAT));
		}

		if ($stickerType === StickerType::Webm)
		{
			// the name and the mime of an upload are the word of the client, so the kinds the portal takes
			// are met by the content of the file
			if (!Features::isAnimatedStickersAvailable())
			{
				return $result->addError(new StickerError(StickerError::WRONG_FILE_FORMAT));
			}

			$frameResult = $this->checkPreviewFrame($item['previewFileId']);
			if (!$frameResult->isSuccess())
			{
				return $this->refuseAs($result, $frameResult);
			}
		}

		return $result->setResult($stickerType);
	}

	protected function validateFile(int $fileId): Result
	{
		$file = $this->readStoredFile($fileId);
		if ($file === null)
		{
			return $this->refuseUnread(new Result());
		}

		return $this->fileValidator->validate($file['head'], $file['size']);
	}

	/**
	 * A refusal of a file nobody read: the file is refused with the word of an unreadable one, but it is
	 * not judged, and a request that comes with it again may still find it read.
	 */
	protected function refuseUnread(Result $result): Result
	{
		$result->addError(new StickerError(StickerError::BROKEN_FILE));
		$result->setData(self::UNREAD);

		return $result;
	}

	/**
	 * Carries a refusal over into the result of the whole check, the word about an unread file with it.
	 */
	protected function refuseAs(Result $result, Result $refusal): Result
	{
		$result->addErrors($refusal->getErrors());
		if ($this->isUnread($refusal))
		{
			$result->setData(self::UNREAD);
		}

		return $result;
	}

	protected function isUnread(Result $result): bool
	{
		return ($result->getData()['unread'] ?? false) === true;
	}

	protected function isReadTimeOver(): bool
	{
		return $this->now() > $this->readDeadline;
	}

	protected function now(): float
	{
		return microtime(true);
	}

	/**
	 * @param array<int, array{fileId: int, previewFileId: int|null}> $items
	 * @return int[]
	 */
	protected function collectFileIds(array $items): array
	{
		$fileIds = [];

		foreach ($items as $item)
		{
			$fileIds[] = (int)$item['fileId'];

			$previewFileId = (int)($item['previewFileId'] ?? 0);
			if ($previewFileId > 0)
			{
				$fileIds[] = $previewFileId;
			}
		}

		return array_values(array_unique(array_filter($fileIds, static fn (int $fileId) => $fileId > 0)));
	}

	/**
	 * Reads the rows of the stored files in one query: a request brings up to a hundred files, and a query
	 * per file would cost as many round trips to the base before a single file is read.
	 *
	 * @param int[] $fileIds
	 * @return array<int, array> rows by file id, in the shape \CFile::GetFileArray gives them
	 */
	protected function loadStoredFiles(array $fileIds): array
	{
		if (empty($fileIds))
		{
			return [];
		}

		$rows = FileTable::query()
			->setSelect(['*'])
			->whereIn('ID', $fileIds)
			->fetchAll()
		;

		$files = [];
		foreach ($rows as $row)
		{
			$row['SRC'] = \CFile::GetFileSRC($row);
			$files[(int)$row['ID']] = $row;
		}

		return $files;
	}

	/**
	 * The still frame stands in for the animation everywhere it cannot play, so it has to be a raster
	 * of an accepted type within the side limit. Transparency belongs to the sticker itself and is
	 * required of the sticker file, so a frame of an opaque sticker is accepted as it is.
	 * The weight of a sticker does not apply to the frame, it is held by the upload channel alone.
	 *
	 * @return Result a frame that was sent but could not be read is refused as any other unread file,
	 *   and not as a frame the sender failed to bring
	 */
	protected function checkPreviewFrame(?int $fileId): Result
	{
		$result = new Result();

		if ($fileId === null)
		{
			return $result->addError(new StickerError(StickerError::PREVIEW_REQUIRED));
		}

		$file = $this->readStoredFile($fileId);
		if ($file === null)
		{
			return $this->refuseUnread($result);
		}

		// a frame stored under the animated name would be served as a video everywhere it stands in for one
		if (
			!$this->fileValidator->validatePreviewFrame($file['head'], $file['size'])->isSuccess()
			|| !$this->isStoredAsKind($fileId, StickerType::Image)
		)
		{
			return $result->addError(new StickerError(StickerError::PREVIEW_REQUIRED));
		}

		return $result;
	}

	/**
	 * Whether the stored file is named as a file of the kind its content turned out to be. The file was
	 * read already, so its row is at hand.
	 */
	protected function isStoredAsKind(int $fileId, StickerType $type): bool
	{
		$name = (string)($this->storedFiles[$fileId]['FILE_NAME'] ?? '');

		return StickerFileName::isNamedAsKind($name, $type);
	}

	/**
	 * @return array{head: string, size: int}|null null when the file is gone, unreadable or not handed over
	 *   whole: such a file is not judged at all
	 */
	protected function readStoredFile(int $fileId): ?array
	{
		return $this->fileHeads[$fileId] ?? null;
	}

	/**
	 * Reads the heads of the files of the request before any of them is judged. A copy the portal keeps on
	 * its own disk is read where it lies; the files of a storage over the network are asked for in rounds,
	 * so their waits run side by side instead of one after another. The gates of the reading stand before
	 * every round rather than before every file: what a round is not reached in time to ask about stays
	 * unread, as it does when the storage goes silent.
	 *
	 * @param int[] $fileIds
	 */
	protected function prefetchFileHeads(array $fileIds): void
	{
		$this->fileHeads = [];

		$addresses = [];
		foreach ($fileIds as $fileId)
		{
			$file = $this->storedFiles[$fileId] ?? null;
			if ($file === null)
			{
				continue;
			}

			$localPath = $this->getLocalFilePath($file);
			if ($localPath === null)
			{
				$addresses[$fileId] = (string)($file['SRC'] ?? '');

				continue;
			}

			$head = file_get_contents($localPath, false, null, 0, self::FILE_HEAD_LENGTH);
			$this->keepFileHead($fileId, $head === false ? null : $head);
		}

		foreach (array_chunk($addresses, $this->getRoundSize(), true) as $round)
		{
			// the storage of this portal has already gone silent, or the request has spent its time on
			// reading: what is left stays unread, and asking about it would buy the very same silence
			if ($this->storageIsSilent || $this->isReadTimeOver())
			{
				return;
			}

			foreach ($this->downloadFileHeads($round) as $fileId => $answer)
			{
				if ($answer['silent'])
				{
					$this->storageIsSilent = true;
				}

				$this->keepFileHead($fileId, $answer['head']);
			}
		}
	}

	/**
	 * Keeps the head of a file that was handed over whole, and only such a head. A head shorter than the
	 * file - or than the reading, for a file longer than it - is a file the storage did not hand over
	 * whole: a copy cut short on the disk, an answer that broke off. Judged by what came, a cut file would
	 * pass for a whole one: a raster is decoded only when the head holds all of it, and a container of
	 * unknown size ends where the bytes end.
	 */
	protected function keepFileHead(int $fileId, ?string $head): void
	{
		$fileSize = (int)($this->storedFiles[$fileId]['FILE_SIZE'] ?? 0);

		if ($head === null || strlen($head) < min($fileSize, self::FILE_HEAD_LENGTH))
		{
			return;
		}

		$this->fileHeads[$fileId] = ['head' => $head, 'size' => $fileSize];
	}

	/**
	 * A file of the portal lies in the upload directory and nowhere else, so the path is read as a whole
	 * before it is opened: no part of it may lead out of that directory.
	 */
	protected function getLocalFilePath(array $file): ?string
	{
		if (!empty($file['HANDLER_ID']))
		{
			return null;
		}

		$documentRoot = Application::getDocumentRoot();
		$uploadRoot = $this->normalizePath($documentRoot . '/' . Option::get('main', 'upload_dir', 'upload'));
		$path = $this->normalizePath($documentRoot . \CFile::GetFileSRC($file, false, false));

		if ($uploadRoot === null || $path === null || !str_starts_with($path, $uploadRoot . '/'))
		{
			return null;
		}

		return is_file($path) ? $path : null;
	}

	protected function normalizePath(string $path): ?string
	{
		try
		{
			return Path::normalize($path);
		}
		catch (InvalidPathException)
		{
			return null;
		}
	}

	/**
	 * Asks the storage about a round of files at once. The addresses are built from the settings of the
	 * storage, but the answers are still strangers: one address each without a chase after it, no waiting
	 * without an end and no body heavier than the heaviest file the upload channel lets in, even when the
	 * storage ignores the range. The requests of a round are handed to the transport together and waited
	 * for afterwards, so the round costs the wait of its slowest file rather than the sum of all of them.
	 * Only curl carries a round like that, so a client without it reads the file of such a round on its
	 * own instead - a round of one file, by getRoundSize().
	 *
	 * @param array<int, string> $addresses addresses of the files of the round, by file id
	 * @return array<int, array{head: string|null, silent: bool}> answers by file id. Silence is an answer
	 *   that never came: the wait for it was paid in full, and the next round would pay the very same wait
	 */
	protected function downloadFileHeads(array $addresses): array
	{
		if (!$this->readsInParallel())
		{
			$answers = [];
			foreach ($addresses as $fileId => $src)
			{
				$answers[$fileId] = $this->downloadFileHead($src);
			}

			return $answers;
		}

		$answers = [];
		$builders = [];
		$promises = [];

		$httpClient = $this->createFileHeadHttpClient();
		$headers = $httpClient->getRequestHeaders()->getHeaders();

		foreach ($addresses as $fileId => $src)
		{
			if (!preg_match('#^https?://#i', $src))
			{
				$answers[$fileId] = ['head' => null, 'silent' => false];

				continue;
			}

			// every file of the round is answered by a builder of its own: the answer of one file tells
			// nothing about the others, and the body of each is put behind the deadline on its own
			$builders[$fileId] = $this->createStorageAnswerBuilder();
			$httpClient->setResponseBuilder($builders[$fileId]);

			try
			{
				$promises[$fileId] = $httpClient->sendAsyncRequest(
					new Request(Method::GET, new Uri($src), $headers)
				);
			}
			catch (\Throwable)
			{
				// a request that never left the client is judged the way a reading broken off is: whether
				// anything at all was heard about the file is the word of its builder either way
				$answers[$fileId] = ['head' => null, 'silent' => !$builders[$fileId]->answered];
			}
		}

		foreach ($promises as $fileId => $promise)
		{
			$answers[$fileId] = $this->readStorageAnswer($promise, $builders[$fileId]);
		}

		return $answers;
	}

	/**
	 * Asks the storage about a single file and waits for the answer where the asking is: without curl the
	 * client has no reading that carries files side by side, and an asynchronous socket keeps neither of
	 * the two waits of the client through the TLS handshake. A reading of its own does keep them.
	 *
	 * @return array{head: string|null, silent: bool} silence is an answer that never came: the wait for it
	 *   was paid in full, and the next file of the request would pay the very same wait
	 */
	protected function downloadFileHead(string $src): array
	{
		if (!preg_match('#^https?://#i', $src))
		{
			return ['head' => null, 'silent' => false];
		}

		$builder = $this->createStorageAnswerBuilder();

		$httpClient = $this->createFileHeadHttpClient();
		$httpClient->setResponseBuilder($builder);

		$head = $httpClient->get($src);
		if ($head === false)
		{
			// a body longer than the client reads, or one that ran past the deadline, is an answer about
			// this one file: the storage did speak, and the files after it are read as they were before
			return ['head' => null, 'silent' => !$builder->answered];
		}

		// a storage that answered about one file is alive, however unhelpful the answer about it was
		$status = $httpClient->getStatus();
		if ($status !== self::HTTP_STATUS_OK && $status !== self::HTTP_STATUS_PARTIAL_CONTENT)
		{
			return ['head' => null, 'silent' => false];
		}

		return [
			'head' => $head === '' ? null : substr($head, 0, self::FILE_HEAD_LENGTH),
			'silent' => false,
		];
	}

	protected function createStorageAnswerBuilder(): StorageAnswerBuilder
	{
		return new StorageAnswerBuilder($this->isReadTimeOver(...));
	}

	/**
	 * @return array{head: string|null, silent: bool}
	 */
	protected function readStorageAnswer(Promise $promise, StorageAnswerBuilder $builder): array
	{
		try
		{
			$response = $promise->wait();
		}
		catch (\Throwable)
		{
			// a body longer than the client reads, or one that ran past the deadline, is an answer about
			// this one file: the storage did speak, and the files after it are read as they were before
			return ['head' => null, 'silent' => !$builder->answered];
		}

		// a storage that answered about one file is alive, however unhelpful the answer about it was
		$status = $response->getStatusCode();
		if ($status !== self::HTTP_STATUS_OK && $status !== self::HTTP_STATUS_PARTIAL_CONTENT)
		{
			return ['head' => null, 'silent' => false];
		}

		$head = (string)$response->getBody();

		return [
			'head' => $head === '' ? null : substr($head, 0, self::FILE_HEAD_LENGTH),
			'silent' => false,
		];
	}

	/**
	 * Files of one round of readings. A round is a promise that the worker waits for the slowest file of
	 * it rather than for the sum of them all, and only a transport that carries the files of it side by
	 * side can keep that promise. Without curl there is no such transport here, so there is no round
	 * either: the files are read one after another, and the deadline of the request is read before each
	 * of them.
	 */
	protected function getRoundSize(): int
	{
		return $this->readsInParallel() ? static::FILE_HEAD_PARALLEL_READS : 1;
	}

	/**
	 * Tells whether the files of a round are carried side by side. Rounds are curl_multi and nothing
	 * else: HttpClient asks for curl and falls back to sockets without it, silently and by this very
	 * test, and the socket transport has no asynchronous reading to offer this one - it makes the TLS
	 * handshake of every https file blocking, so the files of a round would wait one after another with
	 * neither of the two waits of the client holding them.
	 */
	protected function readsInParallel(): bool
	{
		return function_exists('curl_init');
	}

	/**
	 * The client of a round, and its two waits share what is left of the budget of the request instead of
	 * taking it each: the connection goes first, and the stream is given what the connection has not
	 * spent, so a round begun near the end of the budget cannot hold the worker for twice what is left.
	 * The files of a round wait side by side, so these are the waits of the round as a whole rather than
	 * of a file of it. Each wait keeps a floor of one second, as a zero timeout means a rule of its own to
	 * the transport rather than no waiting at all, and the two waits together may pass what is left by
	 * that one second.
	 * These two waits answer for a storage that says nothing. A storage that hands the body over drop by
	 * drop is answered elsewhere: neither wait limits the reading as a whole - curl is given
	 * CURLOPT_CONNECTTIMEOUT with CURLOPT_LOW_SPEED_TIME - so the deadline of the request is held by the
	 * body of the answer itself, in StorageReadStream.
	 * The client is asked for curl by name, and the waits above are the waits of a round only because of
	 * it: curl carries the whole round through curl_multi, TLS handshakes and all. The socket transport
	 * the client falls back to without curl makes the handshake of every https file blocking, so the
	 * files of a round would wait one after another with neither of these two waits holding them - such
	 * a client is given a file at a time instead, see getRoundSize().
	 */
	protected function createFileHeadHttpClient(): HttpClient
	{
		$timeLeft = max(1, (int)ceil($this->readDeadline - $this->now()));
		$connectWait = min(self::FILE_HEAD_CONNECT_TIMEOUT, $timeLeft);
		$streamWait = min(self::FILE_HEAD_STREAM_TIMEOUT, max(1, $timeLeft - $connectWait));

		$httpClient = new HttpClient([
			'socketTimeout' => $connectWait,
			'streamTimeout' => $streamWait,
			'useCurl' => true,
		]);

		// private addresses are not refused: the address is built from the settings of the storage of
		// the portal rather than from the request, so no one can point this reading anywhere of their
		// own, and a boxed portal often keeps its storage inside a private network
		$httpClient->setRedirect(false);
		$httpClient->setBodyLengthMax(self::FILE_HEAD_LENGTH);
		$httpClient->setHeader('Range', 'bytes=0-' . (self::FILE_HEAD_LENGTH - 1));

		return $httpClient;
	}

	/**
	 * Writes the accepted stickers as a whole: a sticker never reaches the pack without its preview frame,
	 * and no upload becomes permanent unless its row is committed.
	 *
	 * @param bool $commitUploads uploads of a pack that has no author yet are committed by the call that
	 *   gives it one: a pack taken back on the way there leaves them whole, and the same files may be sent
	 *   again
	 */
	protected function saveStickers(
		array $newStickers,
		PendingFileCollection $pendingFileCollection,
		bool $commitUploads = true
	): void
	{
		$connection = Application::getConnection();
		$connection->startTransaction();

		try
		{
			StickerTable::multiplyInsertWithoutDuplicate($newStickers);

			if ($commitUploads)
			{
				$pendingFileCollection->makePersistent($newStickers);
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}
	}

	public function deleteStickers(array $stickerIds, int $packId): Result
	{
		$result = new Result();

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}
		if ($pack->authorId !== $this->getContext()->getUserId())
		{
			return $result->addError(new StickerError(StickerError::ACCESS_DENIED));
		}

		$packStickerIds = $this->readPackStickerIds($packId);
		$stickerIds = $this->takeStickerIds(array_map('intval', $stickerIds), $packStickerIds);

		if ($this->shouldDeletePack($packStickerIds, $stickerIds))
		{
			return $this->deletePack($packId);
		}

		$deletedFileIds = [];
		$deletedStickerIds = [];
		foreach ($this->readStickerRows($stickerIds, $packId) as $row)
		{
			$deletedStickerIds[] = (int)$row['ID'];
			$deletedFileIds[] = (int)$row['FILE_ID'];

			$previewFileId = (int)($row['PREVIEW_FILE_ID'] ?? 0);
			if ($previewFileId > 0)
			{
				$deletedFileIds[] = $previewFileId;
			}
		}

		// a request naming no row of this pack has nothing to change: what it asks to delete is already
		// out of the pack, and a deletion that changes nothing is neither a failure nor news for clients
		if (empty($deletedStickerIds))
		{
			return $result;
		}

		StickerTable::deleteBatch(['=ID' => $deletedStickerIds]);

		$this->cleanCache($packId);
		(new StickerDelete($packId, $pack->type, $this->getUsersWithPack($packId), $deletedStickerIds))->send();

		$this->deleteFilesInBackground($deletedFileIds);

		return $result;
	}

	/**
	 * A pack leaves whole only when the request names every row it holds. The rows are read from the base
	 * for the same reason as the count of them: through the collection a pack of rows clients never receive
	 * looks empty, and an empty pack would turn any deletion into a deletion of the whole pack.
	 *
	 * @param int[] $packStickerIds ids of every row of the pack
	 * @param int[] $deletedStickerIds ids the request named, already brought to the rows of the pack
	 */
	protected function shouldDeletePack(array $packStickerIds, array $deletedStickerIds): bool
	{
		if (empty($packStickerIds))
		{
			return false;
		}

		return empty(array_diff($packStickerIds, $deletedStickerIds));
	}

	/**
	 * @return int[] ids of every row of the pack
	 */
	protected function readPackStickerIds(int $packId): array
	{
		$stickers = StickerTable::query()
			->setSelect(['ID'])
			->where('PACK_ID', $packId)
			->fetchAll()
		;

		return array_map(static fn (array $sticker) => (int)$sticker['ID'], $stickers);
	}

	public function deletePack(int $packId): Result
	{
		$result = new Result();

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}
		if ($pack->authorId !== $this->getContext()->getUserId())
		{
			return $result->addError(new StickerError(StickerError::ACCESS_DENIED));
		}

		$connection = Application::getConnection();
		// a fill reads the files of its call before it takes the lock, and that reading lasts long enough for
		// the pack to be deleted in the meantime. The deletion is held by the key of the fills of the author:
		// a pack is filled and deleted by its author alone, so the two meet over the very same key
		$lockName = $this->getFillLockName($pack->authorId);

		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			return $result->addError(new StickerError(StickerError::PACK_IS_BUSY));
		}

		try
		{
			$userIds = $this->getUsersWithPack($packId);
			$deletedFileIds = $this->readPackFileIds($packId);

			UserPack::getInstance()->deleteByFilter(['=PACK_ID' => $packId], $userIds);
			StickerPackTable::delete($packId);
			StickerTable::deleteBatch(['=PACK_ID' => $packId]);
		}
		finally
		{
			$connection->unlock($lockName);
		}

		$this->cleanCache($packId);

		(new StickerPackDelete($packId, $pack->type, $userIds))->send();
		$this->analytics->addDeletePack($this->getType());

		$this->deleteFilesInBackground($deletedFileIds);

		return $result;
	}

	/**
	 * Read from the base for the same reason as the files of a pack: a row the collection drops is
	 * still a row to delete, and its files are still files to delete.
	 *
	 * @param int[] $stickerIds ids the request named, already brought to the rows of the pack
	 * @return array<int, array{ID: string, FILE_ID: string, PREVIEW_FILE_ID: string|null}>
	 */
	protected function readStickerRows(array $stickerIds, int $packId): array
	{
		if (empty($stickerIds))
		{
			return [];
		}

		return StickerTable::query()
			->setSelect(['ID', 'FILE_ID', 'PREVIEW_FILE_ID'])
			->whereIn('ID', $stickerIds)
			->where('PACK_ID', $packId)
			->fetchAll()
		;
	}

	/**
	 * A list of stickers comes from the request and reaches the base as it is, so it is brought to the rows
	 * it may name: a repeated id names the same row twice, and an id this pack does not hold names nothing
	 * to delete in it.
	 *
	 * @param int[] $stickerIds
	 * @param int[] $packStickerIds ids of every row of the pack
	 * @return int[]
	 */
	protected function takeStickerIds(array $stickerIds, array $packStickerIds): array
	{
		return array_values(array_unique(array_intersect($stickerIds, $packStickerIds)));
	}

	/**
	 * Files of the pack are read from the base rather than from its collection: the collection drops rows
	 * clients cannot use, and files of such rows would stay in the storage forever.
	 *
	 * @return int[]
	 */
	protected function readPackFileIds(int $packId): array
	{
		$fileIds = [];
		foreach ($this->readPackStickerRows($packId) as $sticker)
		{
			$fileIds[] = (int)$sticker['FILE_ID'];

			$previewFileId = (int)($sticker['PREVIEW_FILE_ID'] ?? 0);
			if ($previewFileId > 0)
			{
				$fileIds[] = $previewFileId;
			}
		}

		return $fileIds;
	}

	/**
	 * Rows of the pack in the form the uploads behind them are named by.
	 *
	 * @return array<int, array{FILE_ID: string, PREVIEW_FILE_ID: string|null}>
	 */
	protected function readPackStickerRows(int $packId): array
	{
		return StickerTable::query()
			->setSelect(['FILE_ID', 'PREVIEW_FILE_ID'])
			->where('PACK_ID', $packId)
			->fetchAll()
		;
	}

	public function unlinkPack(int $packId): Result
	{
		$result = new Result();

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}
		if ($pack->authorId === $this->getContext()->getUserId())
		{
			return $result->addError(new StickerError(StickerError::ACCESS_DENIED));
		}

		$filter = ['=USER_ID' => $this->getContext()->getUserId(), '=PACK_ID' => $packId];
		UserPack::getInstance()->deleteByFilter($filter, [$this->getContext()->getUserId()]);

		(new StickerPackUnlink($packId, $pack->type))->send();
		$this->analytics->addUnlinkPack($this->getType());

		return $result;
	}

	public function renamePack(int $packId, string $name): Result
	{
		$result = new Result();

		$pack = $this->getPackById($packId);
		if ($pack === null)
		{
			return $result->addError(new StickerError(StickerError::PACK_NOT_FOUND));
		}
		if ($pack->authorId !== $this->getContext()->getUserId())
		{
			return $result->addError(new StickerError(StickerError::ACCESS_DENIED));
		}
		if (empty($name))
		{
			return $result->addError(new StickerError(StickerError::EMPTY_PACK_NAME));
		}

		StickerPackTable::update($packId, ['NAME' => $this->packNameManager->getName($name)]);

		$this->cleanCache($packId);
		(new StickerPackRename($packId, $pack->type, $name))->send();

		return $result;
	}

	public function getStickersByRecent(RecentCollection $recentCollection): StickerCollection
	{
		$stickerCollection = new StickerCollection();

		foreach ($recentCollection as $recentItem)
		{
			if ($recentItem->packType === $this->getType())
			{
				$pack = $this->getPackById($recentItem->packId);
				$sticker = $pack?->stickers?->offsetGet($recentItem->id);
				if (isset($sticker))
				{
					$stickerCollection->append($sticker);
				}
			}
		}

		return $stickerCollection;
	}

	protected function getUsersWithPack($packId): array
	{
		return UserPack::getInstance()->getUsersWithPack($packId);
	}

	public function getType(): PackType
	{
		return PackType::Custom;
	}

	protected function initByArray(?array $packData): ?PackItem
	{
		if (empty($packData))
		{
			return null;
		}

		if (PackType::tryFrom((string)$packData['TYPE']) === null)
		{
			return null;
		}

		$stickerCollection = new StickerCollection();

		$stickersData = $this->fillFileData($packData['STICKERS'] ?? []);
		foreach ($stickersData as $stickerData)
		{
			$stickerType = StickerType::tryFrom((string)$stickerData['TYPE']) ?? StickerType::Image;
			if (!$this->isDeliverable($stickerType, $stickerData))
			{
				continue;
			}

			$sticker = new StickerItem(
				(int)$stickerData['ID'],
				$stickerData['URI'] ?? null,
				$stickerType,
				$stickerData['WIDTH'] ?? 0,
				$stickerData['HEIGHT'] ?? 0,
				(int)$packData['ID'],
				PackType::tryFrom((string)$packData['TYPE']),
				(int)$stickerData['FILE_ID'],
				$stickerData['PREVIEW_URI'] ?? null,
			);

			$stickerCollection->offsetSet($sticker->id, $sticker);
		}

		return new PackItem(
			(int)$packData['ID'],
			$this->packNameManager->decodeName((string)$packData['NAME']),
			PackType::tryFrom((string)$packData['TYPE']),
			$stickerCollection,
			(int)$packData['AUTHOR_ID'],
		);
	}

	/**
	 * An animated sticker without a still frame has no static representation, so clients never receive it.
	 */
	protected function isDeliverable(StickerType $stickerType, array $stickerData): bool
	{
		return $stickerType !== StickerType::Webm || ($stickerData['PREVIEW_URI'] ?? null) !== null;
	}

	protected function getPackFromDB(int $packId): ?array
	{
		$pack = StickerPackTable::query()
			->setSelect(['*'])
			->where('ID', $packId)
			->fetch()
		;

		if (!$pack)
		{
			return null;
		}

		$stickers = StickerTable::query()
			->setSelect(['ID', 'FILE_ID', 'TYPE', 'PREVIEW_FILE_ID'])
			->where('PACK_ID', $packId)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$pack['STICKERS'] = $stickers;

		return $pack;
	}

	protected function fillFileData(array $stickersData): array
	{
		foreach ($stickersData as $key => $sticker)
		{
			$fileId = (int)$sticker['FILE_ID'];
			$isAnimated = StickerType::tryFrom((string)$sticker['TYPE']) === StickerType::Webm;
			// a video file has no raster metadata: an animated sticker takes preview and sides from the still frame
			$resized = $this->getResizedFile($isAnimated ? (int)($sticker['PREVIEW_FILE_ID'] ?? 0) : $fileId);

			$stickersData[$key]['URI'] = $isAnimated ? \CFile::GetPath($fileId) : ($resized['src'] ?? null);
			$stickersData[$key]['PREVIEW_URI'] = $resized['src'] ?? null;
			$stickersData[$key]['WIDTH'] = $resized['width'] ?? 0;
			$stickersData[$key]['HEIGHT'] = $resized['height'] ?? 0;
		}

		return $stickersData;
	}

	protected function getResizedFile(int $fileId): array
	{
		if ($fileId <= 0)
		{
			return [];
		}

		$file = \CFile::ResizeImageGet(
			$fileId,
			['width' => self::STICKER_RESIZE_WIDTH, 'height' => self::STICKER_RESIZE_HEIGHT],
			BX_RESIZE_IMAGE_PROPORTIONAL,
			true,
			false,
			true
		);

		return $file ?: [];
	}

	protected function checkUserPackLimit(): Result
	{
		$result = new Result();
		$userPackCollection = UserPack::getInstance()->getUserPacks();

		if ($userPackCollection->count() >= self::MAX_PACKS)
		{
			$result->addError(new StickerError(StickerError::MAX_PACKS_ERROR));
		}

		return $result;
	}

	protected function getCache(int $packId): Cache
	{
		$cache = Application::getInstance()->getCache();

		$cacheTTL = self::CACHE_TTL;
		$cacheId = self::CACHE_ID . $packId;
		$cacheDir = $this->getCacheDir($packId);

		$cache->initCache($cacheTTL, $cacheId, $cacheDir);

		return $cache;
	}

	public function cleanCache(int $packId): void
	{
		Application::getInstance()->getCache()->cleanDir($this->getCacheDir($packId));
		unset(self::$packs[$packId]);
	}

	protected function getCacheDir(int $packId): string
	{
		$cacheSubDir = $packId % 100;

		return self::CACHE_DIR . "{$cacheSubDir}/{$packId}";
	}

	/**
	 * Files leave after the answer: the clients have already been told the stickers are gone, and the
	 * removal of every file takes the file lock of the whole portal and, in cloud storage, waits for a
	 * call over the network.
	 */
	protected function deleteFilesInBackground(array $fileIds): void
	{
		if (empty($fileIds))
		{
			return;
		}

		BackgroundJobPromise::deferJob(fn () => $this->deleteFiles($fileIds));
	}

	protected function deleteFiles(array $fileIds): void
	{
		foreach ($fileIds as $fileId)
		{
			\CFile::Delete($fileId);
		}
	}
}
