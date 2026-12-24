<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

/**
 * Split of the callback `outbound_files` into what the answer itself shows and what the file tail
 * delivers.
 *
 * Every list holds disk file ids in the order they came in `outbound_files`, the lists never overlap
 * and never repeat. No file may go missing between the split and the delivery:
 * `count($fileBlockFileIds) + count($galleryFileIds) + count($tailFileIds)` plus the undelivered
 * ones equals the number of files the answer named. The undelivered ones are the images of
 * `$undeliveredImageCount` and the files of the FolderRejected and FileMissing reasons.
 */
class OutboundFileClassificationDto
{
	/**
	 * @param int[] $galleryFileIds files of the chat disk folder shown by the gallery block
	 * @param int $undeliveredImageCount images of the answer nobody will see: cut by the limit, rejected as
	 *     foreign to the chat folder, or missing in disk
	 * @param int[] $tailFileIds non-gallery files of the chat disk folder, content version not raised
	 * @param int[] $fileBlockFileIds files of the chat disk folder shown by the one file block of the answer
	 * @param array<string, int> $fallbackReasons OutboundFileFallbackReason value => number of files it
	 *     took out of the file block. A reason tells why a file is not shown by the block, not that it
	 *     is lost: only FolderRejected and FileMissing name files nobody will get.
	 */
	public function __construct(
		public readonly array $galleryFileIds,
		public readonly int $undeliveredImageCount,
		public readonly array $tailFileIds,
		public readonly array $fileBlockFileIds = [],
		public readonly array $fallbackReasons = [],
	)
	{
	}
}
