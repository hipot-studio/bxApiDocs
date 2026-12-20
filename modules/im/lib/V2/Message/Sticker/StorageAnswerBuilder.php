<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Message\Sticker;

use Bitrix\Main\Web\Http\Response;
use Bitrix\Main\Web\Http\ResponseBuilder;

/**
 * Answer of the storage about one file. An answer begins with its headers, so the headers tell an answer
 * that never came from a reading the client itself broke off - the files of a round are asked about
 * together, and each of them is answered on its own. The body is put behind the deadline of the request:
 * the body the core builds is wrapped rather than replaced, so whatever the answer was encoded with - a
 * chunked transfer, a gzip - is still unpacked by the core on the way through.
 */
final class StorageAnswerBuilder extends ResponseBuilder
{
	/** Whether anything at all was heard about the file: the headers of the storage came */
	public bool $answered = false;

	/** @param \Closure $isOverDeadline tells whether the budget of the request is already spent */
	public function __construct(private readonly \Closure $isOverDeadline)
	{
	}

	public function createFromString(string $response): Response
	{
		$this->answered = true;

		$built = parent::createFromString($response);
		$body = new StorageReadStream($built->getBody());
		$body->setDeadline($this->isOverDeadline);

		return $built->withBody($body);
	}
}
