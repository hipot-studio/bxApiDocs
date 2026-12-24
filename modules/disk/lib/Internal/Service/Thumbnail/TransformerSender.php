<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Thumbnail;

use Bitrix\Disk\File;
use Bitrix\Disk\Integration\TransformerManager;
use Bitrix\Disk\Internal\Entity\Thumbnail\ThumbnailQueueItem;
use Bitrix\Disk\Internal\Enum\Thumbnail\SendOutcome;
use Bitrix\Disk\Internal\Enum\Thumbnail\ThumbnailKind;
use Bitrix\Disk\Internal\Model\ThumbnailQueueTable;
use Bitrix\Disk\Internal\Repository\Thumbnail\FilePreviewRepository;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Public\Enum\ContentEncryptionState;
use Bitrix\Disk\Version;
use Bitrix\Main\Loader;
use Bitrix\Main\UI\Viewer\Transformation\CallbackHandler;
use Bitrix\Transformer\Command;
use Bitrix\Transformer\FileTransformer;
use Psr\Log\LoggerInterface;

/**
 * Orders the thumbnail of a video or a document from the transformer with the very command the viewer orders
 * ({@see TransformerManager::buildViewTransformation()}): while such a command is in progress, the transformer
 * appends the queue callback to it instead of starting another one, and the mp4/pdf of the command stays
 * for the viewer.
 */
class TransformerSender
{
	private const MODULE_ID = 'disk';

	private const CALLBACKS = [
		TransformerManager::class,
		CallbackHandler::class,
		ThumbnailTransformerCallback::class,
	];

	private readonly \Closure $transformationBuilder;
	private readonly \Closure $pictureTransformationBuilder;
	private readonly FilePreviewRepository $previews;
	private readonly LoggerInterface $logger;

	/**
	 * @param (\Closure(File, ?int, ?string): ?array)|null $transformationBuilder
	 * @param (\Closure(File, ?int): ?array)|null $pictureTransformationBuilder for a document the viewer does not convert
	 */
	public function __construct(
		?\Closure $transformationBuilder = null,
		?FilePreviewRepository $previews = null,
		?LoggerInterface $logger = null,
		?\Closure $pictureTransformationBuilder = null,
	)
	{
		// TransformerManager is a transformer callback and loads only with that module: it is reached after the check.
		$this->transformationBuilder = $transformationBuilder
			?? static fn(File $file, ?int $bFileId, ?string $name): ?array
				=> TransformerManager::buildViewTransformation($file, $bFileId, $name)
		;
		$this->pictureTransformationBuilder = $pictureTransformationBuilder
			?? static fn(File $file, ?int $bFileId): ?array
				=> TransformerManager::buildPictureTransformation($file, $bFileId)
		;
		$this->previews = $previews ?? new FilePreviewRepository();
		$this->logger = $logger ?? LoggerFactory::create(id: 'thumbnail', feature: 'thumbnail');
	}

	/**
	 * Sends the command of the row. The error code of a refusal is put into the item.
	 */
	public function send(ThumbnailQueueItem $item): SendOutcome
	{
		$item->setErrorCode(null);

		if (!Loader::includeModule('transformer'))
		{
			return SendOutcome::Disabled;
		}

		$fileId = (int)$item->getFileId();
		$file = File::getById((int)$item->getObjectId());
		if (!$file instanceof File)
		{
			return SendOutcome::Fail;
		}

		$isCurrentVersion = (int)$file->getFileId() === $fileId;
		if (
			!$isCurrentVersion
			&& $item->getKind() === ThumbnailKind::Video
			&& $item->getPriority() === ThumbnailQueueTable::PRIORITY_UPLOAD
		)
		{
			return SendOutcome::Dropped;
		}

		// The transformer cannot open a document encrypted with a password: nothing is ordered for it, and
		// the row leaves the active queue as finally refused (Dropped retires only obsolete video uploads).
		if ($this->isPasswordProtectedContent($file, $isCurrentVersion, $fileId))
		{
			return SendOutcome::Fail;
		}

		$name = $isCurrentVersion ? null : $this->findVersionName($file, $fileId);
		if (!$isCurrentVersion && $name === null)
		{
			return SendOutcome::Fail;
		}

		$bFileId = $isCurrentVersion ? null : $fileId;
		$transformation = ($this->transformationBuilder)($file, $bFileId, $name);
		if (!is_array($transformation) && $item->getKind() === ThumbnailKind::Document)
		{
			// Disk shows html, xml, epub, office templates and others without a view: only the picture is ordered.
			$transformation = ($this->pictureTransformationBuilder)($file, $bFileId);
		}
		if (!is_array($transformation))
		{
			return SendOutcome::Fail;
		}

		$formats = $this->hasViewWithoutImage($fileId)
			? [FileTransformer::IMAGE]
			: $transformation['formats']
		;

		$result = $transformation['transformer']->transform(
			$fileId,
			$formats,
			self::MODULE_ID,
			self::CALLBACKS,
			$transformation['params'],
		);

		if ($result->isSuccess())
		{
			return SendOutcome::Sent;
		}

		$errorCode = 0;
		foreach ($result->getErrors() as $error)
		{
			$errorCode = (int)$error->getCode();
			if ($errorCode > 0)
			{
				break;
			}
		}

		$item->setErrorCode($errorCode);
		$outcome = self::classifyErrorCode($errorCode);
		if ($outcome === SendOutcome::Disabled)
		{
			ThumbnailSettings::markControllerMissing();
		}

		$this->logger->warning('Thumbnail command refused: {code}', [
			'code' => $errorCode,
			'fileId' => $fileId,
			'objectId' => $item->getObjectId(),
			'outcome' => $outcome->name,
		]);

		return $outcome;
	}

	/**
	 * How the queue treats an error code of the transformer, of a send or of a finished command.
	 */
	public static function classifyErrorCode(int $errorCode): SendOutcome
	{
		if ($errorCode === Command::ERROR_EMPTY_CONTROLLER_URL)
		{
			return SendOutcome::Disabled;
		}

		if (in_array($errorCode, self::getRetryCodes(), true))
		{
			return SendOutcome::Retry;
		}

		return SendOutcome::Fail;
	}

	/**
	 * Temporary refusals: the limit of the controller, the connection and the deadline of a command.
	 * Not a constant: constants are evaluated when the class is first used, and the dispatcher makes the sender
	 * on every tick, the transformer module may be not included then.
	 *
	 * @return int[]
	 */
	private static function getRetryCodes(): array
	{
		return [
			Command::ERROR_CONTROLLER_LIMIT_EXCEED,
			Command::ERROR_CONNECTION,
			Command::ERROR_CONNECTION_COUNT,
			Command::ERROR_CONNECTION_RESPONSE,
			Command::ERROR_DEADLINE_EXCEEDED,
		];
	}

	/**
	 * The viewer has already got its mp4/pdf: only the picture is missing.
	 */
	private function hasViewWithoutImage(int $fileId): bool
	{
		return $this->previews->hasView($fileId) && !$this->previews->hasPreviewImage($fileId);
	}

	/**
	 * Only a checked state refuses the row: it fails for good, and a cloud compound file left unchecked may be a
	 * renamed .doc. The viewer, whose refusal lasts a request, goes by the guess too (refusesConversion()).
	 */
	private function isPasswordProtectedContent(File $file, bool $isCurrentVersion, int $fileId): bool
	{
		$resolver = File::getContentEncryptionResolver();
		if ($isCurrentVersion)
		{
			return $resolver->resolve($file) === ContentEncryptionState::Encrypted;
		}

		$version = Version::load(['=OBJECT_ID' => $file->getId(), '=FILE_ID' => $fileId]);

		return $version instanceof Version && $resolver->resolveVersion($version) === ContentEncryptionState::Encrypted;
	}

	private function findVersionName(File $file, int $fileId): ?string
	{
		$version = Version::load(['=OBJECT_ID' => $file->getId(), '=FILE_ID' => $fileId]);
		$name = $version instanceof Version ? (string)$version->getName() : '';

		return $name === '' ? null : $name;
	}
}
