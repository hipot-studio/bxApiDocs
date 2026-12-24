<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

/**
 * Why an outbound file of an answer is not shown by the file block of that answer. BlockUnavailable
 * is the only silent one: such a file still reaches the reader, by the gallery block or by the tail
 * message, so there is nothing to tell about.
 */
enum OutboundFileFallbackReason: string
{
	case BlockUnavailable = 'blockUnavailable';
	case BlockLimit = 'blockLimit';
	case BuildRejected = 'buildRejected';
	case FolderRejected = 'folderRejected';

	/**
	 * The service named a file the disk does not resolve any more. Its type is unknowable - there is
	 * nothing left to ask - so it is told about as a file, and only a set of pictures alone keeps
	 * counting such a loss as a picture.
	 */
	case FileMissing = 'fileMissing';
}
