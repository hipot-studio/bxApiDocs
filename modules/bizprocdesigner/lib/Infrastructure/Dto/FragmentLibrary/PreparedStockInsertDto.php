<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Infrastructure\Dto\FragmentLibrary;

use Bitrix\Bizproc\Api\Response\TemplateFragmentService\PrepareStockInsertResponse;
use JsonSerializable;

/**
 * A stock fragment prepared for the canvas of the recipient (DTO-12): the prepared fragment of the library
 * (DTO-02), shaped by the very same rule, plus what only a stock fragment brings - the declarations of the
 * fields of its wizards and the places to review that depend on the scheme it lands on.
 *
 * A place to review may carry the code of a hint and never a phrase: the phrases belong to the editor. The
 * declarations travel as an object keyed by the field even when there are none, since the editor merges them
 * into the constants of the template, which are an object as well.
 */
final class PreparedStockInsertDto implements JsonSerializable
{
	/**
	 * @param array<string, array> $constants the declarations of the fields, by the key of a field
	 * @param list<array{nodeName: string, title: string, nodeType: string, hint: string}> $reviewIfMissing
	 */
	public function __construct(
		public readonly PreparedInsertDto $fragment,
		public readonly array $constants,
		public readonly array $reviewIfMissing,
	)
	{}

	public static function fromResponse(PrepareStockInsertResponse $response): self
	{
		return new self(
			fragment: PreparedInsertDto::fromResponse($response),
			constants: $response->getConstants(),
			reviewIfMissing: array_values($response->getReviewIfMissing()),
		);
	}

	public function jsonSerialize(): array
	{
		return $this->fragment->jsonSerialize() + [
			'constants' => $this->constants === [] ? new \stdClass() : $this->constants,
			'reviewIfMissing' => $this->reviewIfMissing,
		];
	}
}
