<?php

namespace Bitrix\Im\V2\Controller\Sticker;

use Bitrix\Im\V2\Application\Features;
use Bitrix\Im\V2\Entity\User\User;
use Bitrix\Im\V2\Message\Sticker\StickerFileName;
use Bitrix\Im\V2\Message\Sticker\Validation\StickerFileValidator;
use Bitrix\Im\V2\Message\Sticker\Validation\WebmParser;
use Bitrix\Im\V2\Permission;
use Bitrix\Im\V2\Permission\GlobalAction;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\IO\File;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\UI\FileUploader\CanUploadResult;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\FileOwnershipCollection;
use Bitrix\UI\FileUploader\TempFile;
use Bitrix\UI\FileUploader\UploadRequest;
use Bitrix\UI\FileUploader\UploaderController;
use Bitrix\UI\FileUploader\UploadResult;

Loader::requireModule('ui');

class StickerUploader extends UploaderController
{
	/** The channel lets in the heaviest file a sticker of any kind may be; the kinds are judged apart later */
	private const MAX_FILE_SIZE = StickerFileValidator::MAX_IMAGE_FILE_SIZE;
	private const MAX_IMAGE_WIDTH = StickerFileValidator::MAX_SIDE;
	private const MAX_IMAGE_HEIGHT = StickerFileValidator::MAX_SIDE;

	/** The stored name is the portal's own: nothing of the name the file came with reaches the storage */
	private const STORED_BASENAME = 'sticker';

	/** @var array<int, string> the extension a picture is stored under, by the kind of picture its bytes are */
	private const EXTENSION_BY_IMAGE_TYPE = [
		IMAGETYPE_JPEG => 'jpg',
		IMAGETYPE_PNG => 'png',
		IMAGETYPE_WEBP => 'webp',
	];

	private int $userId;

	public function __construct()
	{
		$this->userId = (int)CurrentUser::get()?->getId();

		parent::__construct([
			'type' => 'stickerUploadedFiles',
			'userId' => $this->userId,
		]);
	}

	public function isAvailable(): bool
	{
		return true;
	}

	/**
	 * The channel is opened to the kind of a file as its content tells it, not only as its name does: the
	 * clients judge an animation by the bytes of its container but hand the upload the name and the type
	 * the file came with, and neither of them tells a WebM from another video. So the gate takes a file
	 * by the kind of media it claims to be, and a file that lies about its kind either way is refused by
	 * the checks of the content behind this gate. The animated kind is the only one that needs the whole
	 * of its family: a gif is a picture by its type and never a sticker, so the pictures are named one
	 * by one. The weight of the heaviest sticker binds the channel itself, so a file over it is turned
	 * down at its first chunk instead of after the whole of it is taken.
	 *
	 * The word of the client says which files the gate reads as pictures, and the picker of a system may
	 * call an animation a picture: read as one, a WebM has no raster to be found in it. Such bytes are not
	 * refused at the gate for that - they are let through with no sides known, for the file to be stored
	 * under the kind its bytes are and for the checks of the content to judge it; a raster that is really
	 * broken is refused by those checks as well, later than the gate would have.
	 *
	 * A file taken by its type may carry any name, so the name it is stored under is not the one it came
	 * with: see onUploadStart().
	 */
	public function getConfiguration(): Configuration
	{
		$acceptedFileTypes = ['.jpg', '.png', '.webp', '.jpeg', 'image/jpeg', 'image/png', 'image/webp'];
		if (Features::isAnimatedStickersAvailable())
		{
			$acceptedFileTypes[] = '.webm';
			$acceptedFileTypes[] = 'video/*';
		}

		return (new Configuration())
			->setAcceptedFileTypes($acceptedFileTypes)
			->setMaxFileSize(self::MAX_FILE_SIZE)
			->setIgnoreUnknownImageTypes(true)
		;
	}

	public function onUploadStart(UploadResult $uploadResult): void
	{
		$tempFile = $uploadResult->getTempFile();

		// a video chunk carries no sides yet: for it this is a weight-only early cut-off
		if (
			$tempFile->getSize() > self::MAX_FILE_SIZE
			|| $tempFile->getWidth() > self::MAX_IMAGE_WIDTH
			|| $tempFile->getHeight() > self::MAX_IMAGE_HEIGHT
		)
		{
			$uploadResult->addError(new Error('File is too large'));

			return;
		}

		$saveResult = $this->storeUnderItsKind($tempFile);
		if (!$saveResult->isSuccess())
		{
			$uploadResult->addErrors($saveResult->getErrors());
		}
	}

	/**
	 * A stored file is served by the name it is stored under, and the gate takes a file by its type, so
	 * the name it came with may end in anything: stored as it came, a file named as a page would reach
	 * the browser as a page of the portal, whatever media its content began with. So the file is stored
	 * under a name of the portal's own, and the name says the kind of the file - the kind its bytes are,
	 * because the name and the type it came with are the word of the client, and a client names a file by
	 * whatever the picker of its system said of it; a picture by the kind of picture, an animation the
	 * animated kind. Bytes of no kind a sticker may be, and bytes out of reach at the gate, leave the file
	 * under the kind the upload declared: the checks of the content behind the gate hold the file to the
	 * kind of its name, so a stored file is never served as a kind it is not.
	 */
	protected function storeUnderItsKind(TempFile $tempFile): Result
	{
		$extension = $this->extensionOfTheContent($tempFile)
			?? StickerFileName::extensionOfTheKind($tempFile->getFilename(), $tempFile->getMimetype())
		;

		$tempFile->setFilename(self::STORED_BASENAME . '.' . $extension);
		$tempFile->setMimetype(StickerFileName::mimeTypeOfExtension($extension));

		// every chunk after the first and the commit read the temporary file back from the base
		return $tempFile->save();
	}

	/**
	 * The extension of the kind the bytes of the file are: the animated kind for a WebM container, the kind
	 * of picture for a picture. Null for bytes of no kind a sticker may be - a gif, a page - and for bytes
	 * out of reach: the first chunk of an upload is a file of the temporary directory of the portal until
	 * it is taken to the cloud, and a sticker is light enough to come whole in the first chunk.
	 */
	protected function extensionOfTheContent(TempFile $tempFile): ?string
	{
		$head = $this->readHead($tempFile);
		if ($head === null)
		{
			return null;
		}

		if ((new WebmParser())->isWebmContainer($head))
		{
			return StickerFileName::ANIMATED_EXTENSION;
		}

		// diagnostics of a damaged or empty raster are the answer itself: such bytes are of no kind
		$imageInfo = @getimagesizefromstring($head);

		return $imageInfo === false ? null : (self::EXTENSION_BY_IMAGE_TYPE[$imageInfo[2]] ?? null);
	}

	/**
	 * @return string|null the bytes taken so far, null when they are not a file of the temporary directory
	 */
	private function readHead(TempFile $tempFile): ?string
	{
		if ($tempFile->isCloud())
		{
			return null;
		}

		$file = new File(\CTempFile::getAbsoluteRoot() . $tempFile->getPath());
		if (!$file->isExists() || !$file->isReadable())
		{
			return null;
		}

		// the channel is bound by the weight of a sticker, so the whole of the file is a small read
		$head = $file->getContents();

		return $head === false ? null : $head;
	}

	public function canUpload(?UploadRequest $uploadRequest = null): CanUploadResult|bool
	{
		if (
			Permission::canDoGlobalAction($this->userId, GlobalAction::CreateStickerPack, null)
			&& User::getInstance($this->userId)->isInternalType()
		)
		{
			return true;
		}

		return false;
	}

	public function canView(): bool
	{
		return true;
	}

	public function verifyFileOwner(FileOwnershipCollection $files): void
	{}

	public function canRemove(): bool
	{
		return false;
	}
}
